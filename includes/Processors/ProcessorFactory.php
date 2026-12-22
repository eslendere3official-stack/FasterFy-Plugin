<?php
/**
 * Orquestador de procesamiento a nivel de adjunto: selecciona el procesador
 * por MIME, ejecuta la transformación y realiza la mutación nativa
 * (reemplazo de archivo, regeneración de miniaturas y reescritura de
 * referencias en la base de datos).
 *
 * @package FasterFy
 */

declare( strict_types=1 );

namespace FasterFy\Processors;

use FasterFy\Logger;
use FasterFy\Media\AttachmentFiles;
use FasterFy\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Punto de entrada de alto nivel para optimizar un adjunto.
 */
final class ProcessorFactory {

	/**
	 * Ajustes.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Procesadores registrados.
	 *
	 * @var Contracts\Processor[]
	 */
	private array $processors;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Ajustes.
	 * @param Logger   $logger   Logger.
	 */
	public function __construct( Settings $settings, Logger $logger ) {
		$this->settings = $settings;
		$this->logger   = $logger;

		$engine           = new ImageEngine();
		$this->processors = [
			new JpegProcessor( $engine ),
			new PngProcessor( $engine ),
			new SvgSanitizer(),
		];
	}

	/**
	 * Devuelve las capacidades del entorno de imagen.
	 *
	 * @return array<string, bool>
	 */
	public function capabilities(): array {
		return ImageEngine::capabilities();
	}

	/**
	 * Lista de MIME types soportados.
	 *
	 * @return string[]
	 */
	public function supported_mimes(): array {
		return [ 'image/jpeg', 'image/jpg', 'image/png', 'image/svg+xml' ];
	}

	/**
	 * Indica si un MIME es procesable.
	 *
	 * @param string $mime MIME type.
	 * @return bool
	 */
	public function supports_mime( string $mime ): bool {
		foreach ( $this->processors as $p ) {
			if ( $p->supports( $mime ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Optimiza un adjunto completo, aplicando la mutación nativa.
	 *
	 * @param int                  $attachment_id ID del adjunto.
	 * @param array<string, mixed> $overrides     Sobrescrituras de opciones de conversión.
	 * @return ProcessResult
	 */
	public function process_attachment( int $attachment_id, array $overrides = [] ): ProcessResult {
		$file = get_attached_file( $attachment_id );
		if ( ! $file || ! file_exists( $file ) ) {
			return ProcessResult::fail( __( 'No se encontró el archivo del adjunto.', 'fasterfy' ) );
		}

		$mime = (string) get_post_mime_type( $attachment_id );

		$processor = $this->resolve_processor( $mime );
		if ( ! $processor ) {
			return ProcessResult::skip(
				sprintf(
					/* translators: %s = MIME type */
					__( 'Tipo de archivo no soportado: %s', 'fasterfy' ),
					$mime
				)
			);
		}

		$options = [
			'conversion' => array_merge( (array) $this->settings->get( 'conversion', [] ), $overrides ),
		];

		$result = $processor->process( $file, $options );

		if ( ! $result->success || $result->skipped ) {
			return $result;
		}

		// Confirma (commit) la mutación nativa en disco y base de datos.
		$committed = $this->commit( $attachment_id, $result );

		if ( $committed->success && ! $committed->skipped ) {
			$this->record_meta( $attachment_id, $committed );
			$this->logger->info(
				sprintf(
					/* translators: 1: origen, 2: destino, 3: ahorro % */
					__( 'Optimizado %1$s → %2$s (%3$s%% de ahorro).', 'fasterfy' ),
					$committed->source_mime,
					$committed->output_mime,
					$committed->savings_percent()
				),
				'processor',
				$attachment_id,
				$committed->to_array()
			);
		}

		return $committed;
	}

	/**
	 * Resuelve el procesador adecuado para un MIME.
	 *
	 * @param string $mime MIME type.
	 * @return Contracts\Processor|null
	 */
	private function resolve_processor( string $mime ): ?Contracts\Processor {
		foreach ( $this->processors as $p ) {
			if ( $p->supports( $mime ) ) {
				return $p;
			}
		}
		return null;
	}

	/**
	 * Aplica el resultado al sistema de archivos y a la base de datos.
	 *
	 * @param int           $attachment_id ID del adjunto.
	 * @param ProcessResult $result        Resultado del procesador.
	 * @return ProcessResult
	 */
	private function commit( int $attachment_id, ProcessResult $result ): ProcessResult {
		$original = $result->original_path;
		$temp     = $result->output_path;

		if ( ! file_exists( $temp ) ) {
			return ProcessResult::fail( __( 'El archivo temporal de salida no existe.', 'fasterfy' ) );
		}

		$old_metadata = wp_get_attachment_metadata( $attachment_id, true );

		if ( $result->format_changed ) {
			// Cambio de formato: el original sigue en disco hasta que todo lo demás esté listo.
			$dir      = dirname( $original );
			$base     = pathinfo( $original, PATHINFO_FILENAME );
			$new_file = trailingslashit( $dir ) . wp_unique_filename( $dir, $base . '.' . $this->ext_from_mime( $result->output_mime ) );

			if ( ! @rename( $temp, $new_file ) ) { // phpcs:ignore
				@unlink( $temp ); // phpcs:ignore
				return ProcessResult::fail( __( 'No se pudo mover el archivo convertido.', 'fasterfy' ) );
			}
		} else {
			// Mismo formato (compresión PNG / sanitización SVG).
			$new_file = $original;
			if ( ! @rename( $temp, $original ) ) { // phpcs:ignore
				@unlink( $temp ); // phpcs:ignore
				return ProcessResult::fail( __( 'No se pudo reemplazar el archivo original.', 'fasterfy' ) );
			}
		}

		if ( ! AttachmentFiles::switch_to( $attachment_id, $original, $old_metadata, $new_file, $result->output_mime ) ) {
			if ( $new_file !== $original ) {
				@unlink( $new_file ); // phpcs:ignore
			}
			return ProcessResult::fail( __( 'WordPress no pudo generar las miniaturas de la imagen optimizada.', 'fasterfy' ) );
		}

		$result->output_path = $new_file;
		$result->replaced    = true;
		return $result;
	}

	/**
	 * Deriva la extensión de archivo a partir del MIME.
	 *
	 * @param string $mime MIME type.
	 * @return string
	 */
	private function ext_from_mime( string $mime ): string {
		$map = [
			'image/webp'    => 'webp',
			'image/avif'    => 'avif',
			'image/jpeg'    => 'jpg',
			'image/png'     => 'png',
			'image/svg+xml' => 'svg',
		];
		return $map[ $mime ] ?? 'webp';
	}

	/**
	 * Guarda metadatos de optimización en el adjunto y actualiza estadísticas.
	 *
	 * @param int           $attachment_id ID.
	 * @param ProcessResult $result        Resultado.
	 * @return void
	 */
	private function record_meta( int $attachment_id, ProcessResult $result ): void {
		update_post_meta( $attachment_id, '_fasterfy_status', 'optimized' );
		update_post_meta( $attachment_id, '_fasterfy_original_size', $result->original_size );
		update_post_meta( $attachment_id, '_fasterfy_optimized_size', $result->output_size );
		update_post_meta( $attachment_id, '_fasterfy_saved_bytes', $result->bytes_saved() );
		update_post_meta( $attachment_id, '_fasterfy_format_from', $result->source_mime );
		update_post_meta( $attachment_id, '_fasterfy_format_to', $result->output_mime );
		update_post_meta( $attachment_id, '_fasterfy_optimized_at', current_time( 'mysql', true ) );

		// Actualiza estadísticas globales.
		$stats = get_option( 'fasterfy_stats', [] );
		$stats = is_array( $stats ) ? $stats : [];

		$stats['total_optimized'] = (int) ( $stats['total_optimized'] ?? 0 ) + 1;
		$stats['total_saved']     = (int) ( $stats['total_saved'] ?? 0 ) + $result->bytes_saved();
		$stats['last_run']        = current_time( 'mysql', true );

		update_option( 'fasterfy_stats', $stats, false );
	}
}
