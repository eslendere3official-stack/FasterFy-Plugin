<?php
/**
 * Proveedor de IA compatible con la API de OpenAI (Chat Completions con
 * visión). Las credenciales viven en el servidor y se transmiten por
 * cabecera Bearer. Soporta endpoints autoalojados o de FasterFy Cloud
 * cambiando la URL base.
 *
 * @package FasterFy
 */

declare( strict_types=1 );

namespace FasterFy\AI;

use FasterFy\AI\Contracts\AIProvider;
use FasterFy\Processors\ImageEngine;
use FasterFy\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Cliente multimodal OpenAI-compatible.
 */
final class OpenAIProvider implements AIProvider {

	/**
	 * Ajustes.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Ajustes.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'openai';
	}

	/**
	 * {@inheritDoc}
	 */
	public function health(): array {
		if ( ! $this->settings->has_api_key() ) {
			return [
				'ok'      => false,
				'message' => __( 'No API key has been set.', 'fasterfy' ),
			];
		}

		// Se prueba el modelo elegido: listar los modelos funciona aunque la
		// cuenta no tenga acceso a ese modelo.
		$response = $this->chat(
			[
				'model'      => $this->model(),
				'max_tokens' => 500,
				'messages'   => [
					[
						'role'    => 'user',
						'content' => 'Reply only with: OK',
					],
				],
			],
			20
		);

		if ( is_wp_error( $response ) ) {
			return [ 'ok' => false, 'message' => $response->get_error_message() ];
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			return [ 'ok' => true, 'message' => __( 'Connected to the AI provider.', 'fasterfy' ) ];
		}

		$message = sprintf(
			/* translators: %d: HTTP status code */
			__( 'The provider answered with HTTP code %d.', 'fasterfy' ),
			$code
		);
		return [ 'ok' => false, 'message' => trim( $message . ' ' . self::error_message( $response ) ) ];
	}

	/**
	 * {@inheritDoc}
	 */
	public function analyze( string $image_path, array $context = [] ): VisionResult {
		if ( ! $this->settings->has_api_key() ) {
			return VisionResult::fail( __( 'No API key has been set for the AI analysis.', 'fasterfy' ) );
		}
		if ( ! is_readable( $image_path ) ) {
			return VisionResult::fail( __( 'The image cannot be read for analysis.', 'fasterfy' ) );
		}

		// Los modelos de visión no soportan AVIF (y limitan el tamaño): preparamos
		// una copia JPEG redimensionada solo para el análisis.
		$prepared = $this->prepare_for_vision( $image_path );
		$data_uri = $this->to_data_uri( $prepared['path'], $prepared['mime'] );
		if ( $prepared['temp'] && file_exists( $prepared['path'] ) ) {
			@unlink( $prepared['path'] ); // phpcs:ignore
		}
		if ( '' === $data_uri ) {
			return VisionResult::fail( __( 'The image could not be prepared for analysis.', 'fasterfy' ) );
		}

		$language    = (string) ( $context['language'] ?? $this->settings->get( 'ai.language', 'en' ) );
		$max_length  = (int) ( $context['alt_max_length'] ?? $this->settings->get( 'ai.alt_max_length', 125 ) );
		$temperature = (float) $this->settings->get( 'ai.temperature', 0.1 );
		$model       = $this->model();

		$system = $this->system_prompt( $language, $max_length );
		$user   = $this->user_prompt( $language, $context );

		$body = [
			'model'       => $model,
			'temperature' => $temperature,
			// Presupuesto amplio: los modelos "thinking" (p. ej. Gemini 2.5)
			// consumen tokens razonando ANTES de responder; un límite bajo
			// truncaba el JSON o lo dejaba vacío.
			'max_tokens'  => 4000,
			'messages'    => [
				[
					'role'    => 'system',
					'content' => $system,
				],
				[
					'role'    => 'user',
					'content' => [
						[
							'type' => 'text',
							'text' => $user,
						],
						[
							'type'      => 'image_url',
							'image_url' => [ 'url' => $data_uri ],
						],
					],
				],
			],
			// Fuerza salida JSON estructurada cuando el modelo lo soporta.
			'response_format' => [ 'type' => 'json_object' ],
		];

		$response = $this->chat( $body, 45 );

		if ( is_wp_error( $response ) ) {
			// Error de red/timeout: transitorio, conviene reintentar.
			return VisionResult::fail( $response->get_error_message(), true, 10 );
		}

		$code = wp_remote_retrieve_response_code( $response );
		$raw  = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code < 200 || $code >= 300 ) {
			$msg = self::error_message( $response ) ?: sprintf( 'HTTP %d', $code );

			// 429 (rate limit) y 5xx (fallo del proveedor) son transitorios:
			// NO deben contar como error permanente ni agotar reintentos.
			if ( 429 === $code ) {
				$retry_after = (int) wp_remote_retrieve_header( $response, 'retry-after' );
				if ( $retry_after <= 0 ) {
					$retry_after = 30; // Espera prudente por defecto ante rate limit.
				}
				return VisionResult::fail(
					sprintf(
						/* translators: %s: provider message */
						__( 'Provider request limit reached (429). Retrying automatically. %s', 'fasterfy' ),
						(string) $msg
					),
					true,
					$retry_after
				);
			}
			if ( $code >= 500 ) {
				return VisionResult::fail( (string) $msg, true, 10 );
			}

			// Otros 4xx (400/401/403/404): error permanente de configuración.
			return VisionResult::fail( (string) $msg, false, 0 );
		}

		$content       = $raw['choices'][0]['message']['content'] ?? '';
		$finish_reason = $raw['choices'][0]['finish_reason'] ?? '';
		$parsed        = $this->parse_content( (string) $content );

		if ( '' === $parsed['alt'] ) {
			// Incluye pistas útiles: motivo de finalización (p. ej. "length" =
			// truncado por tokens) y un fragmento de la respuesta cruda.
			$hint = '';
			if ( 'length' === $finish_reason ) {
				$hint = ' ' . __( '(answer cut short by the token limit)', 'fasterfy' );
			}
			$snippet = trim( mb_substr( (string) $content, 0, 120 ) );
			return VisionResult::fail(
				sprintf(
					/* translators: 1: hint, 2: part of the answer */
					__( 'The model did not return a usable description.%1$s Answer: %2$s', 'fasterfy' ),
					$hint,
					'' !== $snippet ? $snippet : __( '(empty)', 'fasterfy' )
				)
			);
		}

		return VisionResult::ok(
			[
				'alt'         => $this->truncate( $parsed['alt'], $max_length ),
				'title'       => $parsed['title'],
				'description' => $parsed['description'],
				'keywords'    => $parsed['keywords'],
				'raw'         => [ 'model' => $model, 'usage' => $raw['usage'] ?? null ],
			]
		);
	}

	/* ----------------------------------------------------------------
	 * Prompts (gobierno de IA / anti-alucinación)
	 * ---------------------------------------------------------------- */

	/**
	 * Prompt de sistema: descripción denotativa, fáctica, sin invención.
	 *
	 * @param string $language   Idioma.
	 * @param int    $max_length Longitud máxima del alt.
	 * @return string
	 */
	private function system_prompt( string $language, int $max_length ): string {
		return sprintf(
			'You are a computer vision system for SEO and web accessibility. '
			. 'Describe ONLY what can be objectively seen in the image. '
			. 'Never invent elements, brands, proper names or emotions that are not evident. '
			. 'Write every value in the language with code "%1$s". '
			. 'Answer EXCLUSIVELY in JSON format with these keys: '
			. '"alt" (concise alternative text in "%1$s", max. %2$d characters), '
			. '"title" (short title in "%1$s"), '
			. '"description" (1 or 2 sentence description in "%1$s", more detailed than the alt), '
			. '"keywords" (3 to 6 key terms separated by spaces, in "%1$s", without punctuation).',
			$language,
			$max_length
		);
	}

	/**
	 * Prompt de usuario con contexto opcional (taxonomías del sitio).
	 *
	 * @param string               $language Idioma.
	 * @param array<string, mixed> $context  Contexto.
	 * @return string
	 */
	private function user_prompt( string $language, array $context ): string {
		$hint = '';
		if ( ! empty( $context['taxonomies'] ) && is_array( $context['taxonomies'] ) ) {
			$hint = ' Site context (use it only if it is consistent with the image): '
				. implode( ', ', array_map( 'sanitize_text_field', $context['taxonomies'] ) ) . '.';
		}
		return 'Analyze this image and generate the requested JSON.' . $hint;
	}

	/* ----------------------------------------------------------------
	 * Utilidades HTTP / parsing
	 * ---------------------------------------------------------------- */

	/**
	 * Modelo de visión elegido.
	 *
	 * @return string
	 */
	private function model(): string {
		return (string) $this->settings->get( 'ai.vision_model', '' ) ?: Settings::DEFAULT_MODEL;
	}

	/**
	 * Envía una petición de chat. Los modelos no aceptan los mismos parámetros
	 * y cambian con cada generación: si el proveedor rechaza uno, se ajusta, se
	 * repite la petición y se recuerda el ajuste durante un día.
	 *
	 * @param array<string, mixed> $body    Cuerpo con `max_tokens` y, si procede, `temperature` y `response_format`.
	 * @param int                  $timeout Segundos de espera.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function chat( array $body, int $timeout ) {
		$model = (string) $body['model'];

		// Describir una imagen no necesita razonamiento, que gasta tokens y tiempo.
		if ( $this->is_gemini( $model ) || preg_match( '/^gpt-([6-9]|\d{2})/i', $model ) ) {
			$body['reasoning_effort'] = 'none';
		}

		$cache = 'fasterfy_ai_params_' . md5( $this->endpoint( '' ) . '|' . $model );
		$fixes = (array) ( get_transient( $cache ) ?: [] );
		$known = count( $fixes );

		do {
			$response = wp_remote_post(
				$this->endpoint( '/chat/completions' ),
				[
					'timeout' => $timeout,
					'headers' => $this->headers(),
					'body'    => wp_json_encode( self::apply_fixes( $body, $fixes ) ),
				]
			);
			$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$fix  = in_array( $code, [ 400, 422 ], true ) ? self::next_fix( self::error_message( $response ), $fixes ) : '';
			if ( '' !== $fix ) {
				$fixes[] = $fix;
			}
		} while ( '' !== $fix );

		if ( $code >= 200 && $code < 300 && count( $fixes ) > $known ) {
			set_transient( $cache, $fixes, DAY_IN_SECONDS );
		}
		return $response;
	}

	/**
	 * Decide qué ajuste probar según el parámetro que nombra el error. Si no
	 * nombra ninguno, prueba una vez sin los opcionales.
	 *
	 * @param string   $message Mensaje del proveedor.
	 * @param string[] $fixes   Ajustes ya aplicados.
	 * @return string Ajuste, o cadena vacía si no queda ninguno.
	 */
	private static function next_fix( string $message, array $fixes ): string {
		$candidates = [
			'max_tokens'      => [ 'completion_tokens' ],
			'reasoning'       => [ 'low_effort', 'no_effort' ],
			'thinking'        => [ 'low_effort', 'no_effort' ],
			'temperature'     => [ 'no_temperature' ],
			'response_format' => [ 'no_format' ],
		];
		foreach ( $candidates as $word => $options ) {
			if ( false === stripos( $message, $word ) ) {
				continue;
			}
			foreach ( $options as $option ) {
				if ( ! in_array( $option, $fixes, true ) ) {
					return $option;
				}
			}
		}
		return in_array( 'minimal', $fixes, true ) ? '' : 'minimal';
	}

	/**
	 * Aplica los ajustes al cuerpo de la petición.
	 *
	 * @param array<string, mixed> $body  Cuerpo.
	 * @param string[]             $fixes Ajustes.
	 * @return array<string, mixed>
	 */
	private static function apply_fixes( array $body, array $fixes ): array {
		foreach ( $fixes as $fix ) {
			switch ( $fix ) {
				case 'completion_tokens':
					$body['max_completion_tokens'] = $body['max_tokens'];
					unset( $body['max_tokens'] );
					break;
				case 'low_effort':
					$body['reasoning_effort'] = 'low';
					break;
				case 'no_effort':
					unset( $body['reasoning_effort'] );
					break;
				case 'no_temperature':
					unset( $body['temperature'] );
					break;
				case 'no_format':
					unset( $body['response_format'] );
					break;
				case 'minimal':
					unset( $body['reasoning_effort'], $body['temperature'], $body['response_format'] );
					break;
			}
		}
		return $body;
	}

	/**
	 * Mensaje de error del proveedor. Google lo envía a veces dentro de una lista.
	 *
	 * @param array<string, mixed> $response Respuesta HTTP.
	 * @return string
	 */
	private static function error_message( array $response ): string {
		$raw   = json_decode( wp_remote_retrieve_body( $response ), true );
		$error = $raw['error'] ?? $raw[0]['error'] ?? '';
		return is_array( $error ) ? (string) ( $error['message'] ?? '' ) : (string) $error;
	}

	/**
	 * Cabeceras de autenticación.
	 *
	 * @return array<string, string>
	 */
	private function headers(): array {
		return [
			'Authorization' => 'Bearer ' . $this->settings->get_api_key(),
			'Content-Type'  => 'application/json',
		];
	}

	/**
	 * Construye la URL completa del endpoint.
	 *
	 * @param string $path Ruta relativa (con barra inicial).
	 * @return string
	 */
	private function endpoint( string $path ): string {
		$base = untrailingslashit( (string) $this->settings->get( 'ai.api_base', 'https://api.openai.com/v1' ) );
		return $base . $path;
	}

	/**
	 * Determina si el proveedor configurado es Google Gemini (por endpoint o
	 * por nombre de modelo). Se usa para aplicar parámetros específicos de
	 * Google que OpenAI no admite.
	 *
	 * @param string $model Nombre del modelo.
	 * @return bool
	 */
	private function is_gemini( string $model ): bool {
		$base = (string) $this->settings->get( 'ai.api_base', '' );
		return false !== stripos( $base, 'generativelanguage.googleapis.com' )
			|| false !== stripos( $base, 'gemini' )
			|| 0 === stripos( $model, 'gemini' );
	}

	/**
	 * Prepara una copia de la imagen apta para modelos de visión: la reencodea a
	 * JPEG (universalmente soportado; AVIF/otros no siempre lo están) y la
	 * redimensiona para limitar el tamaño del envío.
	 *
	 * @param string $image_path Ruta original.
	 * @return array{path: string, mime: string, temp: bool}
	 */
	private function prepare_for_vision( string $image_path ): array {
		$mime = (string) ( wp_check_filetype( $image_path )['type'] ?? '' );

		// SVG: se envía como texto (algunos modelos lo aceptan).
		if ( 'image/svg+xml' === $mime ) {
			return [ 'path' => $image_path, 'mime' => 'image/svg+xml', 'temp' => false ];
		}

		if ( function_exists( 'wp_get_image_editor' ) ) {
			$editor = wp_get_image_editor( $image_path );
			if ( ! is_wp_error( $editor ) ) {
				$editor->resize( 1280, 1280, false );
				$editor->set_quality( 85 );
				$tmp   = trailingslashit( get_temp_dir() ) . 'fasterfy-ai-' . wp_generate_password( 8, false ) . '.jpg';
				$saved = $editor->save( $tmp, 'image/jpeg' );
				if ( ! is_wp_error( $saved ) && ! empty( $saved['path'] ) && file_exists( $saved['path'] ) ) {
					return [ 'path' => $saved['path'], 'mime' => 'image/jpeg', 'temp' => true ];
				}
			}
		}

		// Respaldo directo (Imagick/GD): garantiza AVIF/WebP → JPEG aunque el
		// editor de WordPress no pueda con el formato.
		$tmp2 = trailingslashit( get_temp_dir() ) . 'fasterfy-ai-' . wp_generate_password( 8, false ) . '.jpg';
		if ( ( new ImageEngine() )->to_jpeg( $image_path, $tmp2, 1280, 85 ) && file_exists( $tmp2 ) ) {
			return [ 'path' => $tmp2, 'mime' => 'image/jpeg', 'temp' => true ];
		}

		// Último recurso: enviar el original tal cual.
		return [ 'path' => $image_path, 'mime' => '' !== $mime ? $mime : 'image/jpeg', 'temp' => false ];
	}

	/**
	 * Convierte la imagen a un data URI base64.
	 *
	 * @param string $image_path Ruta.
	 * @param string $mime       MIME forzado (opcional).
	 * @return string
	 */
	private function to_data_uri( string $image_path, string $mime = '' ): string {
		if ( '' === $mime ) {
			$mime = (string) ( wp_check_filetype( $image_path )['type'] ?? '' );
		}
		if ( '' === $mime ) {
			$mime = 'image/jpeg';
		}

		// Para SVG enviamos el texto tal cual.
		if ( 'image/svg+xml' === $mime ) {
			$svg = (string) file_get_contents( $image_path ); // phpcs:ignore
			return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore
		}

		$binary = file_get_contents( $image_path ); // phpcs:ignore
		if ( false === $binary ) {
			return '';
		}
		return 'data:' . $mime . ';base64,' . base64_encode( $binary ); // phpcs:ignore
	}

	/**
	 * Interpreta el contenido devuelto por el modelo (JSON o texto plano).
	 *
	 * @param string $content Contenido.
	 * @return array{alt: string, title: string, keywords: string}
	 */
	private function parse_content( string $content ): array {
		$out     = [ 'alt' => '', 'title' => '', 'description' => '', 'keywords' => '' ];
		$content = trim( $content );

		// Algunos modelos envuelven el JSON en cercas de código markdown
		// (```json ... ```). Las eliminamos antes de decodificar.
		if ( false !== strpos( $content, '```' ) ) {
			$content = (string) preg_replace( '/```(?:json)?/i', '', $content );
			$content = trim( $content );
		}

		$json = json_decode( $content, true );
		if ( ! is_array( $json ) ) {
			// Intenta extraer el bloque JSON más largo (de la primera { a la última }).
			if ( preg_match( '/\{.*\}/s', $content, $m ) ) {
				$json = json_decode( $m[0], true );
			}
		}

		if ( is_array( $json ) ) {
			$out['alt']         = sanitize_text_field( (string) ( $json['alt'] ?? '' ) );
			$out['title']       = sanitize_text_field( (string) ( $json['title'] ?? '' ) );
			$out['description'] = sanitize_text_field( (string) ( $json['description'] ?? '' ) );
			$out['keywords']    = sanitize_text_field( (string) ( $json['keywords'] ?? '' ) );
			return $out;
		}

		// El JSON llegó incompleto/truncado y no se pudo decodificar. Recuperamos
		// los pares "clave": "valor" individuales que sí estén completos.
		$salvaged = $this->salvage_pairs( $content );
		if ( ! empty( $salvaged ) ) {
			$out['alt']         = sanitize_text_field( $salvaged['alt'] ?? '' );
			$out['title']       = sanitize_text_field( $salvaged['title'] ?? '' );
			$out['description'] = sanitize_text_field( $salvaged['description'] ?? '' );
			$out['keywords']    = sanitize_text_field( $salvaged['keywords'] ?? '' );
			return $out;
		}

		// Último recurso: usa el texto plano como alt, pero solo si no parece
		// un fragmento de JSON (evita guardar '{' o '{ "alt":...' como texto).
		if ( '' !== $content && '{' !== $content[0] ) {
			$out['alt'] = sanitize_text_field( $content );
		}

		return $out;
	}

	/**
	 * Extrae pares "clave": "valor" de un JSON posiblemente truncado. Cada valor
	 * se recupera solo si su comilla de cierre existe, tolerando comillas
	 * escapadas dentro del texto.
	 *
	 * @param string $content Contenido crudo.
	 * @return array<string, string>
	 */
	private function salvage_pairs( string $content ): array {
		$out = [];
		foreach ( [ 'alt', 'title', 'description', 'keywords' ] as $key ) {
			if ( preg_match( '/"' . $key . '"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/', $content, $m ) ) {
				$out[ $key ] = stripslashes( $m[1] );
			}
		}
		return $out;
	}

	/**
	 * Trunca respetando palabras.
	 *
	 * @param string $text   Texto.
	 * @param int    $length Longitud.
	 * @return string
	 */
	private function truncate( string $text, int $length ): string {
		$text = trim( $text );
		if ( mb_strlen( $text ) <= $length ) {
			return $text;
		}
		$cut = mb_substr( $text, 0, $length );
		$pos = mb_strrpos( $cut, ' ' );
		return false !== $pos ? rtrim( mb_substr( $cut, 0, $pos ) ) : $cut;
	}
}
