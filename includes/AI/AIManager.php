<?php
/**
 * Orquestador de IA: gobierna la moderación de contenido, el análisis de
 * visión y la inyección nativa de metadatos SEO (_wp_attachment_image_alt),
 * con gestión de excepciones para contenido sensible.
 *
 * @package FasterFy
 */

declare( strict_types=1 );

namespace FasterFy\AI;

use FasterFy\AI\Contracts\AIProvider;
use FasterFy\Contracts\Bootable;
use FasterFy\Logger;
use FasterFy\Media\BackupManager;
use FasterFy\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Punto de entrada de alto nivel del subsistema de IA.
 */
final class AIManager implements Bootable {

	private Settings $settings;
	private Logger $logger;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Ajustes.
	 * @param Logger   $logger   Logger.
	 */
	public function __construct( Settings $settings, Logger $logger ) {
		$this->settings = $settings;
		$this->logger   = $logger;
	}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		// El subsistema de IA se invoca bajo demanda; no requiere hooks propios.
	}

	/**
	 * Resuelve el proveedor configurado.
	 *
	 * @return AIProvider
	 */
	public function provider(): AIProvider {
		// Todos los servicios usan el protocolo compatible con OpenAI y se
		// diferencian por la dirección configurada.
		/**
		 * Permite registrar un proveedor de IA personalizado.
		 *
		 * @param AIProvider $provider Proveedor por defecto.
		 * @param Settings   $settings Ajustes.
		 */
		return apply_filters( 'fasterfy_ai_provider', new OpenAIProvider( $this->settings ), $this->settings );
	}

	/**
	 * Indica si la licencia incluye la IA, sin que el usuario ponga una clave.
	 *
	 * @return bool
	 */
	public static function is_included(): bool {
		/**
		 * Indica si hay un servicio de IA incluido en la licencia.
		 *
		 * @param bool $included Si está disponible.
		 */
		return (bool) apply_filters( 'fasterfy_ai_included', false );
	}

	/**
	 * Indica si se pueden generar textos. La clave propia, si existe, manda sobre
	 * la IA incluida.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return $this->settings->has_api_key() ? (bool) $this->settings->get( 'ai.enabled', false ) : self::is_included();
	}

	/**
	 * Verifica la conexión con el proveedor.
	 *
	 * @return array{ok: bool, message: string}
	 */
	public function health(): array {
		return $this->provider()->health();
	}

	/**
	 * Conecta un servicio de IA solo con su clave: el comienzo indica de quién es.
	 * Si la clave no sirve, se conserva la configuración anterior. Si el servicio
	 * está saturado o no contesta, la clave se guarda: los textos se reintentan.
	 *
	 * @param string $key Clave.
	 * @return array{ok: bool, message: string}
	 */
	public function connect( string $key ): array {
		$service = self::service_for_key( $key );
		if ( null === $service ) {
			return [ 'ok' => false, 'message' => __( 'That does not look like a Google or OpenAI key. Copy it again. To use another service, go to SEO & Texts in the full panel.', 'fasterfy' ) ];
		}

		$previous = get_option( Settings::OPTION_KEY );
		$this->settings->update( [ 'ai' => $service + [ 'enabled' => true, 'api_key' => $key, 'generate_alt' => true, 'generate_title' => true, 'generate_description' => true ] ] );

		$health = $this->health();
		if ( ! $health['ok'] && ! empty( $health['temporary'] ) ) {
			return [ 'ok' => true, 'message' => $health['message'] ];
		}
		if ( ! $health['ok'] ) {
			false === $previous ? delete_option( Settings::OPTION_KEY ) : update_option( Settings::OPTION_KEY, $previous );
			$this->settings->refresh();
		}
		return $health;
	}

	/**
	 * Dirección y modelo del servicio al que pertenece una clave.
	 *
	 * @param string $key Clave.
	 * @return array{api_base: string, vision_model: string}|null
	 */
	private static function service_for_key( string $key ): ?array {
		if ( preg_match( '/^(AIza|AQ\.)[\w.\-]{20,}$/', $key ) ) {
			return [ 'api_base' => 'https://generativelanguage.googleapis.com/v1beta/openai', 'vision_model' => 'gemini-3.8-flash' ];
		}
		// "sk-or-" y "sk-ant-" son de otros servicios.
		if ( preg_match( '/^sk-(?!or-|ant-)[\w\-]{20,}$/', $key ) ) {
			return [ 'api_base' => 'https://api.openai.com/v1', 'vision_model' => Settings::DEFAULT_MODEL ];
		}
		return null;
	}

	/**
	 * Indica qué textos escribiría la IA en un adjunto.
	 *
	 * @param int  $attachment_id ID.
	 * @param bool $keep          Respetar los textos que ya tiene.
	 * @return array{alt: bool, title: bool, excerpt: bool, content: bool}
	 */
	private function fields_to_write( int $attachment_id, bool $keep ): array {
		$text = BackupManager::current_text( $attachment_id );
		// WordPress pone el nombre del archivo como título: eso no es un texto del usuario.
		$name         = preg_replace( '/-scaled$/', '', pathinfo( (string) get_attached_file( $attachment_id ), PATHINFO_FILENAME ) );
		$untitled     = in_array( sanitize_title( $text['title'] ), [ '', sanitize_title( (string) $name ) ], true );
		$free         = static fn( string $field ): bool => ! $keep || '' === trim( $text[ $field ] );

		return [
			'alt'     => (bool) $this->settings->get( 'ai.generate_alt', true ) && $free( 'alt' ),
			'title'   => (bool) $this->settings->get( 'ai.generate_title', false ) && ( ! $keep || $untitled ),
			'excerpt' => (bool) $this->settings->get( 'ai.generate_caption', false ) && $free( 'excerpt' ),
			'content' => (bool) $this->settings->get( 'ai.generate_description', false ) && $free( 'content' ),
		];
	}

	/**
	 * Procesa un adjunto con IA: modera, analiza e inyecta metadatos SEO.
	 *
	 * @param int  $attachment_id ID del adjunto.
	 * @param bool $keep          Rellena solo los textos que faltan, sin tocar los del usuario.
	 * @return array{success: bool, blocked: bool, alt: string, message: string}
	 */
	public function process_attachment( int $attachment_id, bool $keep = false ): array {
		$fail = [ 'success' => false, 'blocked' => false, 'retryable' => false, 'retry_after' => 0, 'alt' => '', 'message' => '' ];

		if ( ! $this->is_enabled() ) {
			$fail['message'] = __( 'AI is not turned on.', 'fasterfy' );
			return $fail;
		}

		$file = get_attached_file( $attachment_id );
		if ( ! $file || ! file_exists( $file ) ) {
			$this->bump_ai_attempts( $attachment_id );
			update_post_meta( $attachment_id, '_fasterfy_ai_status', 'error' );
			$fail['message'] = __( 'The image file was not found.', 'fasterfy' );
			return $fail;
		}

		$write = $this->fields_to_write( $attachment_id, $keep );
		/** This filter is documented in includes/Queue/QueueManager.php */
		if ( $keep && ! array_filter( $write ) && ! apply_filters( 'fasterfy_texts_change_file', false ) ) {
			update_post_meta( $attachment_id, '_fasterfy_ai_status', 'done' );
			return [ 'success' => true, 'skipped' => true, 'message' => __( 'This image already had all its texts.', 'fasterfy' ) ] + $fail;
		}

		/**
		 * Permite revisar la imagen antes de enviarla a la IA. Si el veredicto
		 * incluye 'safe' => false, la imagen no se envía.
		 *
		 * @param array|null $verdict    Veredicto (safe, score, categories) o null.
		 * @param string     $image_path Ruta de la imagen.
		 */
		$verdict = apply_filters( 'fasterfy_moderation_verdict', null, $file );
		if ( is_array( $verdict ) && isset( $verdict['safe'] ) && ! $verdict['safe'] ) {
			return $this->handle_blocked( $attachment_id, $verdict );
		}

		$context = [
			'language'       => $this->settings->get( 'ai.language', 'en' ),
			'alt_max_length' => $this->settings->get( 'ai.alt_max_length', 125 ),
			'taxonomies'     => $this->context_taxonomies( $attachment_id ),
		];

		$result = $this->provider()->analyze( $file, $context );

		if ( ! $result->success ) {
			// Fallo transitorio (rate limit / red / 5xx): NO consumir intento ni
			// marcar error permanente. Se deja como 'pending' para reintentar en
			// el siguiente ciclo, y se informa el tiempo de espera sugerido.
			if ( $result->retryable ) {
				update_post_meta( $attachment_id, '_fasterfy_ai_status', 'pending' );
				$this->logger->warning(
					sprintf(
						/* translators: %s: message */
						__( 'AI postponed (it will be retried): %s', 'fasterfy' ),
						$this->log_line( $result )
					),
					'ai',
					$attachment_id
				);
				return [
					'success'     => false,
					'blocked'     => false,
					'retryable'   => true,
					'retry_after' => $result->retry_after,
					'alt'         => '',
					'message'     => $result->message,
				];
			}

			$this->logger->error( $this->log_line( $result ), 'ai', $attachment_id );
			$fail['message'] = $result->message;

			// La imagen no tiene la culpa: sigue pendiente y no gasta intento.
			if ( $result->affects_all ) {
				return [ 'affects_all' => true ] + $fail;
			}
			$this->bump_ai_attempts( $attachment_id );
			update_post_meta( $attachment_id, '_fasterfy_ai_status', 'error' );
			return $fail;
		}

		// Inyección nativa de metadatos SEO.
		$before       = BackupManager::current_text( $attachment_id );
		$injected_alt = '';
		if ( $write['alt'] && '' !== $result->alt ) {
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', wp_slash( $result->alt ) );
			$injected_alt = $result->alt;
		}

		$post = [];
		if ( $write['title'] && '' !== $result->title ) {
			$post['post_title'] = (bool) $this->settings->get( 'ai.hyphenate_title', false )
				? $this->hyphenate( $result->title )
				: $result->title;
		}
		if ( $write['excerpt'] && '' !== $result->alt ) {
			$post['post_excerpt'] = $result->alt;
		}
		// Usa la descripción detallada, con respaldo al alt si el modelo no la devolvió.
		if ( $write['content'] && '' !== $result->description . $result->alt ) {
			$post['post_content'] = '' !== $result->description ? $result->description : $result->alt;
		}
		if ( $post ) {
			wp_update_post( wp_slash( [ 'ID' => $attachment_id ] + $post ) );
		}

		BackupManager::remember_text( $attachment_id, $before );

		/**
		 * Se dispara cuando la IA ha escrito los textos de una imagen.
		 *
		 * @param int          $attachment_id ID.
		 * @param VisionResult $result        Resultado del análisis.
		 */
		do_action( 'fasterfy_texts_applied', $attachment_id, $result );

		update_post_meta( $attachment_id, '_fasterfy_ai_status', 'done' );
		update_post_meta( $attachment_id, '_fasterfy_ai_at', current_time( 'mysql', true ) );

		$this->logger->info(
			sprintf( /* translators: %s: alt text */ __( 'AI applied: alt="%s".', 'fasterfy' ), $injected_alt ),
			'ai',
			$attachment_id,
			[ 'keywords' => $result->keywords ]
		);

		return [
			'success'     => true,
			'blocked'     => false,
			'retryable'   => false,
			'retry_after' => 0,
			'alt'         => $injected_alt,
			'message'     => __( 'AI texts applied.', 'fasterfy' ),
		];
	}

	/**
	 * Línea de registro de un fallo: el mensaje y lo que respondió el proveedor.
	 *
	 * @param VisionResult $result Resultado fallido.
	 * @return string
	 */
	private function log_line( VisionResult $result ): string {
		return trim( $result->message . ( '' !== $result->detail ? ' [' . $result->detail . ']' : '' ) );
	}

	/**
	 * Gestiona un activo bloqueado por moderación: NO se envía al modelo
	 * generativo, pero se le asigna un alt genérico y se registra el evento.
	 *
	 * @param int                  $attachment_id ID.
	 * @param array<string, mixed> $verdict       Veredicto de moderación.
	 * @return array{success: bool, blocked: bool, alt: string, message: string}
	 */
	private function handle_blocked( int $attachment_id, array $verdict ): array {
		$fallback = (string) $this->settings->get( 'moderation.fallback_alt', '' );
		if ( '' === $fallback ) {
			$taxonomies = $this->context_taxonomies( $attachment_id );
			$fallback   = $taxonomies
				? implode( ', ', array_slice( $taxonomies, 0, 3 ) )
				: get_bloginfo( 'name' );
		}

		$before = BackupManager::current_text( $attachment_id );
		update_post_meta( $attachment_id, '_wp_attachment_image_alt', $fallback );
		BackupManager::remember_text( $attachment_id, $before );
		update_post_meta( $attachment_id, '_fasterfy_ai_status', 'blocked' );

		$this->logger->warning(
			sprintf(
				/* translators: %s: score */
				__( 'Image blocked by moderation (score %s). Generative AI was skipped.', 'fasterfy' ),
				number_format( (float) ( $verdict['score'] ?? 0 ), 2 )
			),
			'moderation',
			$attachment_id,
			[ 'categories' => $verdict['categories'] ?? [] ]
		);

		return [
			'success' => true,
			'blocked' => true,
			'alt'     => $fallback,
			'message' => __( 'Sensitive content: the image was optimized, but generative AI was skipped.', 'fasterfy' ),
		];
	}

	/**
	 * Incrementa el contador de intentos de IA de un adjunto.
	 *
	 * @param int $attachment_id ID.
	 * @return void
	 */
	private function bump_ai_attempts( int $attachment_id ): void {
		$attempts = (int) get_post_meta( $attachment_id, '_fasterfy_ai_attempts', true );
		update_post_meta( $attachment_id, '_fasterfy_ai_attempts', $attempts + 1 );
	}

	/**
	 * Convierte un título en formato con guiones (SEO), conservando acentos
	 * y mayúsculas. Ej.: "Retrato de hombre joven" -> "Retrato-de-hombre-joven".
	 *
	 * @param string $text Título original.
	 * @return string
	 */
	private function hyphenate( string $text ): string {
		$text = wp_strip_all_tags( $text );
		// Elimina signos de puntuación habituales.
		$text = preg_replace( '/[\.,;:!\?¿¡"\'()]+/u', '', $text ) ?? $text;
		// Sustituye secuencias de espacios por un único guión.
		$text = preg_replace( '/\s+/u', '-', trim( $text ) ) ?? $text;
		return trim( $text, '-' );
	}

	/**
	 * Recopila taxonomías/contexto del sitio para guiar a la IA.
	 *
	 * @param int $attachment_id ID.
	 * @return string[]
	 */
	private function context_taxonomies( int $attachment_id ): array {
		$terms  = [];
		$parent = (int) wp_get_post_parent_id( $attachment_id );

		if ( $parent > 0 ) {
			$taxonomies = get_object_taxonomies( get_post_type( $parent ) ?: 'post' );
			foreach ( $taxonomies as $tax ) {
				$post_terms = get_the_terms( $parent, $tax );
				if ( is_array( $post_terms ) ) {
					foreach ( $post_terms as $term ) {
						$terms[] = $term->name;
					}
				}
			}
		}

		return array_values( array_unique( array_filter( $terms ) ) );
	}
}
