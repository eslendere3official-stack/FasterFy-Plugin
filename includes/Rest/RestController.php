<?php
/**
 * Controlador de la API REST de FasterFy. Expone todos los endpoints que
 * consume el panel de administración (SPA).
 *
 * @package FasterFy
 */

declare( strict_types=1 );

namespace FasterFy\Rest;

use FasterFy\AI\AIManager;
use FasterFy\Contracts\Bootable;
use FasterFy\Core;
use FasterFy\Settings;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Registra y atiende las rutas REST bajo el namespace fasterfy/v1.
 */
final class RestController implements Bootable {

	public const NAMESPACE = 'fasterfy/v1';

	/**
	 * Núcleo.
	 *
	 * @var Core
	 */
	private Core $core;

	/**
	 * Constructor.
	 *
	 * @param Core $core Núcleo.
	 */
	public function __construct( Core $core ) {
		$this->core = $core;
	}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	/**
	 * Comprobación de permisos: solo administradores con capacidad de gestión.
	 *
	 * @return bool
	 */
	public function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Registra todas las rutas REST.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		$auth = [ $this, 'can_manage' ];

		$routes = [
			[ 'summary', WP_REST_Server::READABLE, 'get_summary' ],
			[ 'capabilities', WP_REST_Server::READABLE, 'get_capabilities' ],
			[ 'settings', WP_REST_Server::READABLE, 'get_settings' ],
			[ 'settings', WP_REST_Server::EDITABLE, 'update_settings' ],
			[ 'media', WP_REST_Server::READABLE, 'get_media' ],
			[ 'media/detail', WP_REST_Server::READABLE, 'get_detail' ],
			[ 'optimize', WP_REST_Server::CREATABLE, 'optimize_item' ],
			[ 'rollback', WP_REST_Server::CREATABLE, 'rollback_item' ],
			[ 'queue/status', WP_REST_Server::READABLE, 'queue_status' ],
			[ 'queue/start', WP_REST_Server::CREATABLE, 'queue_start' ],
			[ 'queue/run', WP_REST_Server::CREATABLE, 'queue_run' ],
			[ 'queue/pause', WP_REST_Server::CREATABLE, 'queue_pause' ],
			[ 'queue/resume', WP_REST_Server::CREATABLE, 'queue_resume' ],
			[ 'queue/cancel', WP_REST_Server::CREATABLE, 'queue_cancel' ],
			[ 'logs', WP_REST_Server::READABLE, 'get_logs' ],
			[ 'logs', WP_REST_Server::DELETABLE, 'clear_logs' ],
			[ 'ai/test', WP_REST_Server::CREATABLE, 'ai_test' ],
			[ 'ai/connect', WP_REST_Server::CREATABLE, 'ai_connect' ],
			[ 'ai/item', WP_REST_Server::CREATABLE, 'ai_item' ],
			[ 'ai/reset-failed', WP_REST_Server::CREATABLE, 'ai_reset_failed' ],
			// Diagnóstico y testing
			[ 'diagnostic/ai', WP_REST_Server::READABLE, 'diagnostic_ai_config' ],
			[ 'diagnostic/ai/connection', WP_REST_Server::READABLE, 'diagnostic_ai_connection' ],
		];

		foreach ( $routes as [$path, $methods, $callback] ) {
			register_rest_route(
				self::NAMESPACE,
				'/' . $path,
				[
					'methods'             => $methods,
					'callback'            => [ $this, $callback ],
					'permission_callback' => $auth,
				]
			);
		}
	}

	/* ----------------------------------------------------------------
	 * Lectura
	 * ---------------------------------------------------------------- */

	/**
	 * Resumen de la biblioteca + estado de cola + estadísticas.
	 *
	 * @return WP_REST_Response
	 */
	public function get_summary(): WP_REST_Response {
		$summary = $this->core->scanner()->summary();
		$state   = $this->core->queue()->get_state();

		return $this->ok(
			[
				'library'      => $summary,
				'queue'        => $state,
				'ai_enabled'   => $this->core->ai()->is_enabled(),
				/**
				 * Consumo de la IA incluida en la licencia.
				 *
				 * @param array|null $usage Con 'used', 'limit' y 'renews', o null si no aplica.
				 */
				'ai_usage'     => apply_filters( 'fasterfy_ai_usage', null ),
				'backups_size' => $this->core->backup()->total_backup_size(),
			]
		);
	}

	/**
	 * Capacidades del entorno de imagen (motores y formatos).
	 *
	 * @return WP_REST_Response
	 */
	public function get_capabilities(): WP_REST_Response {
		return $this->ok(
			[
				'image'         => $this->core->processor()->capabilities(),
				'queue_engine'  => $this->core->queue()->engine_label(),
				'supported'     => $this->core->processor()->supported_mimes(),
			]
		);
	}

	/**
	 * Devuelve la configuración (sin secretos).
	 *
	 * @return WP_REST_Response
	 */
	public function get_settings(): WP_REST_Response {
		return $this->ok( [ 'settings' => $this->core->settings()->for_frontend() ] );
	}

	/**
	 * Listado paginado de medios.
	 *
	 * @param WP_REST_Request $request Petición.
	 * @return WP_REST_Response
	 */
	public function get_media( WP_REST_Request $request ): WP_REST_Response {
		$listing = $this->core->scanner()->listing(
			[
				'page'     => (int) $request->get_param( 'page' ),
				'per_page' => (int) $request->get_param( 'per_page' ),
				'status'   => (string) $request->get_param( 'status' ),
				'search'   => (string) $request->get_param( 'search' ),
				'orderby'  => (string) $request->get_param( 'orderby' ),
				'date'     => (string) $request->get_param( 'date' ),
			]
		);
		return $this->ok( $listing );
	}

	/**
	 * Devuelve la ficha completa de un adjunto para la vista de detalle.
	 *
	 * @param WP_REST_Request $request Petición.
	 * @return WP_REST_Response
	 */
	public function get_detail( WP_REST_Request $request ): WP_REST_Response {
		$id = absint( $request->get_param( 'id' ) );
		if ( ! $id || 'attachment' !== get_post_type( $id ) ) {
			return $this->error( __( 'Invalid image.', 'fasterfy' ), 400 );
		}

		$post = get_post( $id );
		$file = get_attached_file( $id );
		$meta = wp_get_attachment_metadata( $id );
		$orig = (int) get_post_meta( $id, '_fasterfy_original_size', true );
		$opt  = (int) get_post_meta( $id, '_fasterfy_optimized_size', true );
		$saved = (int) get_post_meta( $id, '_fasterfy_saved_bytes', true );
		$pct  = $orig > 0 ? round( ( $saved / $orig ) * 100, 1 ) : 0.0;

		$detail = [
			'id'              => $id,
			'title'           => $post ? $post->post_title : '',
			'caption'         => $post ? $post->post_excerpt : '',
			'description'     => $post ? $post->post_content : '',
			'alt'             => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'mime'            => (string) get_post_mime_type( $id ),
			'preview'         => wp_get_attachment_image_url( $id, 'large' ) ?: wp_get_attachment_image_url( $id, 'medium' ) ?: wp_get_attachment_image_url( $id, 'full' ),
			'url'             => wp_get_attachment_url( $id ),
			'filename'        => $file ? wp_basename( $file ) : '',
			'width'           => isset( $meta['width'] ) ? (int) $meta['width'] : 0,
			'height'          => isset( $meta['height'] ) ? (int) $meta['height'] : 0,
			'filesize'        => ( $file && file_exists( $file ) ) ? (int) filesize( $file ) : 0,
			'status'          => get_post_meta( $id, '_fasterfy_status', true ) ?: 'pending',
			'ai_status'       => get_post_meta( $id, '_fasterfy_ai_status', true ) ?: '',
			'format_from'     => (string) get_post_meta( $id, '_fasterfy_format_from', true ),
			'format_to'       => (string) get_post_meta( $id, '_fasterfy_format_to', true ),
			'original_size'   => $orig,
			'optimized_size'  => $opt,
			'saved_bytes'     => $saved,
			'savings_percent' => $pct,
			'optimized_at'    => (string) get_post_meta( $id, '_fasterfy_optimized_at', true ),
			'renamed_to'      => (string) get_post_meta( $id, '_fasterfy_renamed_to', true ),
			'has_backup'      => $this->core->backup()->can_rollback( $id ),
			'edit_link'       => get_edit_post_link( $id, 'raw' ),
		];

		return $this->ok( [ 'detail' => $detail ] );
	}

	/**
	 * Logs paginados.
	 *
	 * @param WP_REST_Request $request Petición.
	 * @return WP_REST_Response
	 */
	public function get_logs( WP_REST_Request $request ): WP_REST_Response {
		$result = $this->core->logger()->query(
			[
				'level'    => (string) $request->get_param( 'level' ),
				'context'  => (string) $request->get_param( 'context' ),
				'page'     => (int) $request->get_param( 'page' ),
				'per_page' => (int) $request->get_param( 'per_page' ),
			]
		);
		return $this->ok( $result );
	}

	/* ----------------------------------------------------------------
	 * Escritura
	 * ---------------------------------------------------------------- */

	/**
	 * Actualiza la configuración.
	 *
	 * @param WP_REST_Request $request Petición.
	 * @return WP_REST_Response
	 */
	public function update_settings( WP_REST_Request $request ): WP_REST_Response {
		$input = $request->get_json_params();
		if ( ! is_array( $input ) ) {
			$input = (array) $request->get_param( 'settings' );
		}
		if ( isset( $input['settings'] ) && is_array( $input['settings'] ) ) {
			$input = $input['settings'];
		}

		$this->core->settings()->update( $input );
		return $this->ok( [ 'settings' => $this->core->settings()->for_frontend() ] );
	}

	/**
	 * Optimiza un único adjunto (modo manual desde la galería/panel).
	 *
	 * @param WP_REST_Request $request Petición.
	 * @return WP_REST_Response
	 */
	public function optimize_item( WP_REST_Request $request ): WP_REST_Response {
		$id = absint( $request->get_param( 'id' ) );
		if ( ! $id || 'attachment' !== get_post_type( $id ) ) {
			return $this->error( __( 'Invalid image.', 'fasterfy' ), 400 );
		}

		$mode    = (string) ( $request->get_param( 'mode' ) ?: 'both' );
		$mode    = in_array( $mode, [ 'optimize', 'ai', 'both' ], true ) ? $mode : 'both';
		$outcome = $this->core->queue()->process_item( $id, $mode );
		if ( in_array( $outcome, [ 'fail', 'retry', 'busy' ], true ) ) {
			return $this->item_error( $outcome );
		}

		return $this->ok(
			[
				'id'      => $id,
				'outcome' => $outcome,
				'item'    => $this->item_snapshot( $id ),
			]
		);
	}

	/**
	 * Revierte (rollback) un adjunto a su estado original.
	 *
	 * @param WP_REST_Request $request Petición.
	 * @return WP_REST_Response
	 */
	public function rollback_item( WP_REST_Request $request ): WP_REST_Response {
		$id = absint( $request->get_param( 'id' ) );
		if ( ! $id || 'attachment' !== get_post_type( $id ) ) {
			return $this->error( __( 'Invalid image.', 'fasterfy' ), 400 );
		}
		$outcome = $this->core->queue()->process_item( $id, 'rollback' );
		if ( 'success' !== $outcome ) {
			return $this->item_error( $outcome );
		}
		return $this->ok( [ 'id' => $id, 'item' => $this->item_snapshot( $id ) ] );
	}

	/* ----------------------------------------------------------------
	 * Cola
	 * ---------------------------------------------------------------- */

	public function queue_status(): WP_REST_Response {
		return $this->ok( [ 'queue' => $this->core->queue()->get_state(), 'library' => $this->core->scanner()->summary() ] );
	}

	public function queue_start( WP_REST_Request $request ): WP_REST_Response {
		$mode = (string) ( $request->get_param( 'mode' ) ?: 'optimize' );
		if ( ! $this->core->queue()->has_mode( $mode ) ) {
			return $this->error( __( 'This action is not available.', 'fasterfy' ), 400 );
		}
		$state = $this->core->queue()->start( [ 'mode' => $mode ] );
		// Lanza el procesamiento en segundo plano (continúa aunque se cierre la pestaña).
		$this->core->worker()->dispatch();
		return $this->ok( [ 'queue' => $state ] );
	}

	/**
	 * Procesa un lote de forma síncrona (conducido por el navegador).
	 *
	 * @return WP_REST_Response
	 */
	public function queue_run(): WP_REST_Response {
		$state = $this->core->queue()->run_batch();
		return $this->ok( [ 'queue' => $state, 'library' => $this->core->scanner()->summary() ] );
	}

	public function queue_pause(): WP_REST_Response {
		return $this->ok( [ 'queue' => $this->core->queue()->pause() ] );
	}

	public function queue_resume(): WP_REST_Response {
		$state = $this->core->queue()->resume();
		$this->core->worker()->dispatch();
		return $this->ok( [ 'queue' => $state ] );
	}

	public function queue_cancel(): WP_REST_Response {
		return $this->ok( [ 'queue' => $this->core->queue()->cancel() ] );
	}

	/* ----------------------------------------------------------------
	 * IA
	 * ---------------------------------------------------------------- */

	/**
	 * Prueba la conexión con el proveedor de IA.
	 *
	 * @return WP_REST_Response
	 */
	public function ai_test(): WP_REST_Response {
		return $this->ok( [ 'health' => $this->core->ai()->health() ] );
	}

	/**
	 * Conecta un servicio de IA a partir de su clave.
	 *
	 * @param WP_REST_Request $request Petición.
	 * @return WP_REST_Response
	 */
	public function ai_connect( WP_REST_Request $request ): WP_REST_Response {
		$health = $this->core->ai()->connect( trim( (string) $request->get_param( 'key' ) ) );
		if ( ! $health['ok'] ) {
			return $this->error( $health['message'], 422 );
		}
		return $this->ok( [ 'settings' => $this->core->settings()->for_frontend() ] );
	}

	/**
	 * Aplica IA a un único adjunto.
	 *
	 * @param WP_REST_Request $request Petición.
	 * @return WP_REST_Response
	 */
	public function ai_item( WP_REST_Request $request ): WP_REST_Response {
		$id = absint( $request->get_param( 'id' ) );
		if ( ! $id || 'attachment' !== get_post_type( $id ) ) {
			return $this->error( __( 'Invalid image.', 'fasterfy' ), 400 );
		}
		$result = $this->core->queue()->describe_item( $id );
		if ( 'success' !== $result['outcome'] ) {
			return $this->error( (string) $result['message'], in_array( $result['outcome'], [ 'fail', 'stop' ], true ) ? 422 : 409, (int) ( $result['retry_after'] ?? 0 ) );
		}
		return $this->ok( [ 'id' => $id, 'result' => $result, 'item' => $this->item_snapshot( $id ) ] );
	}

	/**
	 * Reinicia los adjuntos con IA en error para poder reintentarlos.
	 *
	 * @return WP_REST_Response
	 */
	public function ai_reset_failed(): WP_REST_Response {
		$count = $this->core->scanner()->reset_ai_failed();
		return $this->ok( [ 'reset' => $count ] );
	}

	/**
	 * Limpia los logs.
	 *
	 * @return WP_REST_Response
	 */
	public function clear_logs(): WP_REST_Response {
		$this->core->logger()->clear();
		return $this->ok( [ 'cleared' => true ] );
	}

	/* ----------------------------------------------------------------
	 * Utilidades
	 * ---------------------------------------------------------------- */

	/**
	 * Respuesta de error cuando no se pudo tratar una imagen.
	 *
	 * @param string $outcome fail|retry|busy.
	 * @return WP_REST_Response
	 */
	private function item_error( string $outcome ): WP_REST_Response {
		if ( 'busy' === $outcome ) {
			return $this->error( __( 'This image is being processed. Try again in a few seconds.', 'fasterfy' ), 409 );
		}
		$message = $this->core->queue()->last_error() ?: __( 'The image could not be processed.', 'fasterfy' );
		return $this->error( $message, 'fail' === $outcome ? 422 : 409 );
	}

	/**
	 * Snapshot de un adjunto para la UI.
	 *
	 * @param int $id ID.
	 * @return array<string, mixed>
	 */
	private function item_snapshot( int $id ): array {
		return [
			'id'          => $id,
			'thumb'       => wp_get_attachment_image_url( $id, 'thumbnail' ),
			'mime'        => get_post_mime_type( $id ),
			'status'      => get_post_meta( $id, '_fasterfy_status', true ) ?: 'pending',
			'ai_status'   => get_post_meta( $id, '_fasterfy_ai_status', true ) ?: '',
			'alt'         => get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'saved_bytes' => (int) get_post_meta( $id, '_fasterfy_saved_bytes', true ),
			'format_to'   => get_post_meta( $id, '_fasterfy_format_to', true ),
			'has_backup'  => $this->core->backup()->can_rollback( $id ),
		];
	}

	/**
	 * Respuesta de éxito.
	 *
	 * @param array<string, mixed> $data Datos.
	 * @return WP_REST_Response
	 */
	private function ok( array $data ): WP_REST_Response {
		return new WP_REST_Response( array_merge( [ 'ok' => true ], $data ), 200 );
	}

	/**
	 * Respuesta de error.
	 *
	 * @param string $message     Mensaje.
	 * @param int    $status      Código HTTP.
	 * @param int    $retry_after Segundos tras los que conviene repetir la petición (0 = no repetir).
	 * @return WP_REST_Response
	 */
	private function error( string $message, int $status = 400, int $retry_after = 0 ): WP_REST_Response {
		return new WP_REST_Response( [ 'ok' => false, 'message' => $message, 'retry_after' => $retry_after ], $status );
	}

	/* ----------------------------------------------------------------
	 * Diagnóstico (testing de configuración)
	 * ---------------------------------------------------------------- */

	/**
	 * Endpoint de diagnóstico completo de configuración de IA.
	 * Retorna un reporte detallado del estado.
	 *
	 * GET /wp-json/fasterfy/v1/diagnostic/ai
	 *
	 * @return WP_REST_Response
	 */
	public function diagnostic_ai_config(): WP_REST_Response {
		$report = [];

		// 1. ¿IA habilitada?
		$ai_enabled = $this->core->ai()->is_enabled();
		$report['ai_enabled'] = [
			'value'  => $ai_enabled,
			'status' => $ai_enabled ? 'ok' : 'error',
			'message' => $ai_enabled
				? __( 'AI is turned on in the settings.', 'fasterfy' )
				: __( 'AI is turned OFF. Turn it on in SEO & Texts.', 'fasterfy' ),
		];

		// 2. ¿API Key configurada?
		$has_key = $this->core->settings()->has_api_key() || AIManager::is_included();
		$report['api_key'] = [
			'value'  => $has_key,
			'status' => $has_key ? 'ok' : 'error',
			'message' => $has_key
				? __( 'An API key is saved (encrypted).', 'fasterfy' )
				: __( 'There is NO API key. Paste yours in SEO & Texts.', 'fasterfy' ),
		];

		// 3. URL base del API
		$api_base = (string) $this->core->settings()->get( 'ai.api_base', 'https://api.openai.com/v1' );
		$report['api_base'] = [
			'value'   => $api_base,
			'status'  => '' !== $api_base ? 'ok' : 'warning',
			'message' => '' !== $api_base
				? sprintf( /* translators: %s: URL */ __( 'Base URL: %s', 'fasterfy' ), $api_base )
				: __( 'Empty base URL (the OpenAI default will be used).', 'fasterfy' ),
		];

		// 4. Modelo de visión
		$model = (string) $this->core->settings()->get( 'ai.vision_model', Settings::DEFAULT_MODEL );
		$report['vision_model'] = [
			'value'   => $model,
			'status'  => '' !== $model ? 'ok' : 'warning',
			'message' => '' !== $model
				? sprintf( /* translators: %s: model name */ __( 'Vision model: %s', 'fasterfy' ), $model )
				: __( 'Empty model (the default will be used).', 'fasterfy' ),
		];

		// 5. Idioma
		$language = (string) $this->core->settings()->get( 'ai.language', 'en' );
		$report['language'] = [
			'value'   => $language,
			'message' => sprintf( /* translators: %s: language code */ __( 'Language for the texts: %s', 'fasterfy' ), $language ),
		];

		// 6. Temperatura
		$temperature = (float) $this->core->settings()->get( 'ai.temperature', 0.1 );
		$report['temperature'] = [
			'value'   => $temperature,
			'status'  => $temperature <= 0.3 ? 'ok' : 'warning',
			'message' => $temperature <= 0.3
				? sprintf( /* translators: %.2f: temperature */ __( 'Temperature: %.2f (good for factual descriptions).', 'fasterfy' ), $temperature )
				: sprintf( /* translators: %.2f: temperature */ __( 'Temperature: %.2f (high, it may make things up).', 'fasterfy' ), $temperature ),
		];

		// 7. Opciones de generación
		$generate_alt         = (bool) $this->core->settings()->get( 'ai.generate_alt', true );
		$generate_title       = (bool) $this->core->settings()->get( 'ai.generate_title', false );
		$generate_description = (bool) $this->core->settings()->get( 'ai.generate_description', false );
		$semantic_rename      = (bool) $this->core->settings()->get( 'ai.semantic_rename', false );

		$report['generation_options'] = [
			'generate_alt'         => $generate_alt,
			'generate_title'       => $generate_title,
			'generate_description' => $generate_description,
			'semantic_rename'      => $semantic_rename,
			'status'               => $generate_alt ? 'ok' : 'warning',
			'message'              => $generate_alt
				? __( '"Write alt text" is turned on.', 'fasterfy' )
				: __( 'WARNING: "Write alt text" is turned off. Nothing will be written.', 'fasterfy' ),
		];

		// 8. Moderación
		$moderation_enabled = (bool) $this->core->settings()->get( 'moderation.enabled', false );
		$block_generative   = (bool) $this->core->settings()->get( 'moderation.block_generative', true );

		$report['moderation'] = [
			'enabled'          => $moderation_enabled,
			'block_generative' => $block_generative,
			'message'          => $moderation_enabled
				? __( 'Moderation is on (images are checked before being sent to the AI).', 'fasterfy' )
				: __( 'Moderation is off.', 'fasterfy' ),
		];

		// 9. Estado general
		$is_usable = $ai_enabled && $has_key && $generate_alt;
		$report['overall'] = [
			'status'  => $is_usable ? 'ok' : 'error',
			'message' => $is_usable
				? __( '✅ The basic settings are complete. Test the connection with GET /diagnostic/ai/connection', 'fasterfy' )
				: __( '❌ The settings are incomplete. Check the errors above.', 'fasterfy' ),
		];

		return new WP_REST_Response( $report, 200 );
	}

	/**
	 * Endpoint de prueba de conexión con el proveedor de IA.
	 * Intenta listar modelos disponibles para verificar autenticación.
	 *
	 * GET /wp-json/fasterfy/v1/diagnostic/ai/connection
	 *
	 * @return WP_REST_Response
	 */
	public function diagnostic_ai_connection(): WP_REST_Response {
		if ( ! $this->core->ai()->is_enabled() ) {
			return new WP_REST_Response(
				[
					'ok'      => false,
					'message' => __( 'AI is not turned on or has no API key.', 'fasterfy' ),
				],
				400
			);
		}

		$health = $this->core->ai()->health();

		return new WP_REST_Response(
			[
				'ok'      => $health['ok'],
				'message' => $health['message'],
				'details' => [
					'api_base'      => $this->core->settings()->get( 'ai.api_base', 'https://api.openai.com/v1' ),
					'vision_model'  => $this->core->settings()->get( 'ai.vision_model', Settings::DEFAULT_MODEL ),
					'test_endpoint' => 'POST /chat/completions',
				],
			],
			$health['ok'] ? 200 : 500
		);
	}
}
