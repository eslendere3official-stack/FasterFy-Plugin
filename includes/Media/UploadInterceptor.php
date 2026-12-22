<?php
/**
 * Detección de eventos de subida: optimiza automáticamente (y opcionalmente
 * aplica IA) a los activos nuevos cargados en la biblioteca de medios,
 * de forma asíncrona para no bloquear la carga del administrador.
 *
 * @package FasterFy
 */

declare( strict_types=1 );

namespace FasterFy\Media;

use FasterFy\Contracts\Bootable;
use FasterFy\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Escucha la creación de adjuntos y los encola para procesamiento.
 */
final class UploadInterceptor implements Bootable {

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
		// Con 'add_attachment' las miniaturas aún no existían: si la optimización
		// arrancaba enseguida, borraba el original mientras WordPress lo leía.
		add_filter( 'wp_generate_attachment_metadata', [ $this, 'on_metadata' ], PHP_INT_MAX, 3 );
	}

	/**
	 * Detecta el final de una subida (no las regeneraciones posteriores).
	 *
	 * @param mixed  $metadata      Metadatos (se devuelven intactos).
	 * @param int    $attachment_id ID.
	 * @param string $context       'create' o 'update'.
	 * @return mixed
	 */
	public function on_metadata( $metadata, $attachment_id = 0, $context = 'create' ) {
		if ( $attachment_id && 'create' === $context && ! AttachmentFiles::is_generating()
			&& ! get_post_meta( (int) $attachment_id, '_fasterfy_status', true ) ) {
			$this->on_new_attachment( (int) $attachment_id );
		}
		return $metadata;
	}

	/**
	 * Encola el procesamiento del adjunto nuevo según la automatización.
	 *
	 * @param int $attachment_id ID.
	 * @return void
	 */
	public function on_new_attachment( int $attachment_id ): void {
		$settings = $this->core->settings();

		/**
		 * Cambia lo que se hace con una imagen recién subida.
		 *
		 * @param string $mode 'optimize', 'ai', 'both' o vacío para no hacer nada.
		 */
		$mode = (string) apply_filters( 'fasterfy_upload_mode', $settings->get( 'automation.optimize_on_upload', true ) ? 'optimize' : '' );
		if ( '' === $mode ) {
			return;
		}

		$mime = (string) get_post_mime_type( $attachment_id );
		if ( ! $this->core->processor()->supports_mime( $mime ) ) {
			return;
		}
		if ( $this->core->scanner()->is_excluded( $attachment_id ) ) {
			return;
		}

		// Procesamiento asíncrono para no penalizar la subida.
		$this->core->queue()->schedule_single( $attachment_id, $mode );
	}
}
