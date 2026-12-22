<?php
/**
 * Arquitectura no destructiva: crea respaldos del activo original antes de
 * la mutación nativa y permite revertir (rollback) con un solo clic.
 *
 * @package FasterFy
 */

declare( strict_types=1 );

namespace FasterFy\Media;

use FasterFy\Contracts\Bootable;
use FasterFy\Logger;
use FasterFy\Settings;
use FasterFy\Upgrader;

defined( 'ABSPATH' ) || exit;

/**
 * Gestiona respaldos aislados y restauración de adjuntos.
 */
final class BackupManager implements Bootable {

	private const META_KEY = '_fasterfy_backup';

	/** Textos que cambió la IA: campo => [ antes, después ]. */
	private const TEXT_KEY = '_fasterfy_ai_text';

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
		// Al borrar un adjunto, limpiamos su respaldo asociado.
		add_action( 'delete_attachment', [ $this, 'on_delete_attachment' ] );
	}

	/**
	 * Directorio base de respaldos.
	 *
	 * @return string
	 */
	public function backup_dir(): string {
		$uploads = wp_upload_dir();
		return trailingslashit( $uploads['basedir'] ) . 'fasterfy-backups';
	}

	/**
	 * Crea un respaldo del archivo original (y de sus miniaturas) antes
	 * de la optimización. No sobrescribe un respaldo ya existente.
	 *
	 * @param int $attachment_id ID del adjunto.
	 * @return bool True si existe un respaldo válido tras la llamada.
	 */
	public function backup( int $attachment_id ): bool {
		// Si ya hay respaldo, no duplicamos.
		if ( $this->has_backup( $attachment_id ) ) {
			return true;
		}

		$file = get_attached_file( $attachment_id );
		if ( ! $file || ! file_exists( $file ) ) {
			$this->logger->warning( __( 'No se pudo respaldar: archivo inexistente.', 'fasterfy' ), 'backup', $attachment_id );
			return false;
		}

		$dest_dir = trailingslashit( $this->backup_dir() ) . $attachment_id;
		if ( ! wp_mkdir_p( $dest_dir ) ) {
			$this->logger->error( __( 'No se pudo crear el directorio de respaldo.', 'fasterfy' ), 'backup', $attachment_id );
			return false;
		}

		$basename = wp_basename( $file );
		$dest     = trailingslashit( $dest_dir ) . $basename;

		// Comprueba el espacio: un respaldo a medias es peor que ninguno.
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( $dest_dir ) : false; // phpcs:ignore
		if ( false !== $free && $free < 3 * (int) filesize( $file ) ) {
			$this->logger->error( __( 'No hay espacio en disco para el respaldo.', 'fasterfy' ), 'backup', $attachment_id );
			return false;
		}

		if ( ! @copy( $file, $dest ) || filesize( $dest ) !== filesize( $file ) ) { // phpcs:ignore
			@unlink( $dest ); // phpcs:ignore
			$this->logger->error( __( 'Falló la copia de respaldo del original.', 'fasterfy' ), 'backup', $attachment_id );
			return false;
		}

		$record = [
			'original_file'     => $file,
			'original_basename' => $basename,
			'backup_path'       => $dest,
			'mime'              => (string) get_post_mime_type( $attachment_id ),
			'metadata'          => wp_get_attachment_metadata( $attachment_id ),
			'attached_file'     => get_post_meta( $attachment_id, '_wp_attached_file', true ),
			'alt'               => get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'created_at'        => current_time( 'mysql', true ),
			'size'              => (int) filesize( $file ),
		];

		update_post_meta( $attachment_id, self::META_KEY, $record );
		$this->logger->info( __( 'Respaldo del original creado.', 'fasterfy' ), 'backup', $attachment_id );

		return true;
	}

	/**
	 * Indica si el adjunto tiene un respaldo válido.
	 *
	 * @param int $attachment_id ID.
	 * @return bool
	 */
	public function has_backup( int $attachment_id ): bool {
		return '' !== $this->backup_path( $attachment_id );
	}

	/**
	 * Indica si hay algo que revertir: el archivo, los textos o ambos.
	 *
	 * @param int $attachment_id ID.
	 * @return bool
	 */
	public function can_rollback( int $attachment_id ): bool {
		return $this->has_backup( $attachment_id ) || (bool) get_post_meta( $attachment_id, self::TEXT_KEY, true );
	}

	/**
	 * Ruta del respaldo en disco. Si el sitio cambió de carpeta (migración), la
	 * ruta absoluta guardada ya no vale y se busca en la ubicación actual.
	 *
	 * @param int $attachment_id ID.
	 * @return string Cadena vacía si no existe.
	 */
	private function backup_path( int $attachment_id ): string {
		$record = get_post_meta( $attachment_id, self::META_KEY, true );
		if ( ! is_array( $record ) || empty( $record['backup_path'] ) ) {
			return '';
		}
		$current = trailingslashit( $this->backup_dir() ) . $attachment_id . '/' . wp_basename( (string) $record['backup_path'] );
		foreach ( [ (string) $record['backup_path'], $current ] as $path ) {
			if ( is_file( $path ) ) {
				return $path;
			}
		}
		return '';
	}

	/**
	 * Descarta el respaldo de una imagen que al final no se modificó.
	 *
	 * @param int $attachment_id ID.
	 * @return void
	 */
	public function discard( int $attachment_id ): void {
		$this->delete_backup_files( $attachment_id );
		delete_post_meta( $attachment_id, self::META_KEY );
	}

	/**
	 * Anota un cambio de texto hecho por la IA para poder revertirlo.
	 *
	 * @param int                   $attachment_id ID.
	 * @param array<string, string> $before        Textos previos (alt, title, excerpt, content).
	 * @return void
	 */
	public static function remember_text( int $attachment_id, array $before ): void {
		$log = get_post_meta( $attachment_id, self::TEXT_KEY, true );
		$log = is_array( $log ) ? $log : [];
		foreach ( self::current_text( $attachment_id ) as $field => $after ) {
			if ( $after === $before[ $field ] ) {
				continue;
			}
			// Si el texto previo ya era de la IA, se conserva el original del usuario.
			$original      = isset( $log[ $field ] ) && $log[ $field ][1] === $before[ $field ] ? $log[ $field ][0] : $before[ $field ];
			$log[ $field ] = [ $original, $after ];
		}
		if ( $log ) {
			update_post_meta( $attachment_id, self::TEXT_KEY, wp_slash( $log ) );
		}
	}

	/**
	 * Textos actuales de un adjunto.
	 *
	 * @param int $attachment_id ID.
	 * @return array<string, string>
	 */
	public static function current_text( int $attachment_id ): array {
		$post = get_post( $attachment_id );
		return [
			'alt'     => (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'title'   => $post ? $post->post_title : '',
			'excerpt' => $post ? $post->post_excerpt : '',
			'content' => $post ? $post->post_content : '',
		];
	}

	/**
	 * Devuelve los textos previos a la IA, salvo los que el usuario haya editado
	 * después: esos son suyos y no se tocan.
	 *
	 * @param int $attachment_id ID.
	 * @return void
	 */
	private function restore_text( int $attachment_id ): void {
		$log     = get_post_meta( $attachment_id, self::TEXT_KEY, true );
		$current = self::current_text( $attachment_id );
		$post    = [];
		foreach ( is_array( $log ) ? $log : [] as $field => $change ) {
			if ( ( $current[ $field ] ?? null ) !== $change[1] ) {
				continue;
			}
			if ( 'alt' !== $field ) {
				$post[ 'post_' . $field ] = $change[0];
			} elseif ( '' === $change[0] ) {
				delete_post_meta( $attachment_id, '_wp_attachment_image_alt' );
			} else {
				update_post_meta( $attachment_id, '_wp_attachment_image_alt', wp_slash( $change[0] ) );
			}
		}
		if ( $post ) {
			wp_update_post( wp_slash( array_merge( [ 'ID' => $attachment_id ], $post ) ) );
		}
		delete_post_meta( $attachment_id, self::TEXT_KEY );
	}

	/**
	 * Restaura el archivo original y los textos previos a la IA.
	 *
	 * @param int $attachment_id ID.
	 * @return bool
	 */
	public function rollback( int $attachment_id ): bool {
		if ( ! $this->can_rollback( $attachment_id ) ) {
			$this->logger->warning( __( 'No hay respaldo para restaurar.', 'fasterfy' ), 'rollback', $attachment_id );
			return false;
		}

		if ( $this->has_backup( $attachment_id ) && ! $this->restore_file( $attachment_id ) ) {
			$this->logger->error( __( 'Falló la restauración del archivo original.', 'fasterfy' ), 'rollback', $attachment_id );
			return false;
		}
		if ( metadata_exists( 'post', $attachment_id, self::TEXT_KEY ) ) {
			$this->restore_text( $attachment_id );
		} else {
			// Imágenes tratadas antes de la 1.1.0: solo se conoce el alt previo.
			$record = get_post_meta( $attachment_id, self::META_KEY, true );
			if ( ! empty( $record['alt'] ) && in_array( get_post_meta( $attachment_id, '_fasterfy_ai_status', true ), [ 'done', 'blocked' ], true ) ) {
				update_post_meta( $attachment_id, '_wp_attachment_image_alt', wp_slash( $record['alt'] ) );
			}
		}

		$this->purge_optimization_meta( $attachment_id );
		$this->discard( $attachment_id );

		clean_post_cache( $attachment_id );
		$this->logger->info( __( 'Adjunto restaurado a su estado original.', 'fasterfy' ), 'rollback', $attachment_id );

		return true;
	}

	/**
	 * Vuelve a poner el archivo original en su sitio.
	 *
	 * @param int $attachment_id ID.
	 * @return bool
	 */
	private function restore_file( int $attachment_id ): bool {
		Upgrader::repair_before_rollback( $attachment_id );

		$record  = (array) get_post_meta( $attachment_id, self::META_KEY, true );
		$uploads = wp_upload_dir( null, false );
		$current = (string) get_attached_file( $attachment_id, true );
		$target  = trailingslashit( $uploads['basedir'] ) . ltrim( (string) ( $record['attached_file'] ?? '' ), '/' );
		if ( empty( $record['attached_file'] ) ) {
			$target = (string) $record['original_file'];
		}

		// Otro archivo pudo ocupar ese nombre mientras tanto: no se sobrescribe.
		if ( $target !== $current && file_exists( $target ) ) {
			$target = trailingslashit( dirname( $target ) ) . wp_unique_filename( dirname( $target ), wp_basename( $target ) );
		}

		wp_mkdir_p( dirname( $target ) );
		$source = $this->backup_path( $attachment_id );
		if ( ! @copy( $source, $target ) || filesize( $source ) !== filesize( $target ) ) { // phpcs:ignore
			return false;
		}

		$shared = AttachmentFiles::sharing_file( $attachment_id );
		$ok     = AttachmentFiles::switch_to(
			$attachment_id,
			$current,
			wp_get_attachment_metadata( $attachment_id, true ),
			$target,
			(string) $record['mime'],
			(string) ( $record['metadata']['original_image'] ?? '' )
		);
		if ( ! $ok ) {
			if ( $target !== $current ) {
				@unlink( $target ); // phpcs:ignore
			}
			return false;
		}

		foreach ( $shared as $other_id ) {
			delete_post_meta( $other_id, '_fasterfy_status' );
		}
		return true;
	}

	/**
	 * Limpia los metadatos de optimización de un adjunto.
	 *
	 * @param int $attachment_id ID.
	 * @return void
	 */
	private function purge_optimization_meta( int $attachment_id ): void {
		$keys = [
			'_fasterfy_status',
			'_fasterfy_original_size',
			'_fasterfy_optimized_size',
			'_fasterfy_saved_bytes',
			'_fasterfy_format_from',
			'_fasterfy_format_to',
			'_fasterfy_optimized_at',
			'_fasterfy_renamed_to',
			'_fasterfy_ai_status',
			'_fasterfy_ai_attempts',
			'_fasterfy_ai_at',
		];
		foreach ( $keys as $key ) {
			delete_post_meta( $attachment_id, $key );
		}
	}

	/**
	 * Elimina los archivos de respaldo de un adjunto.
	 *
	 * @param int $attachment_id ID.
	 * @return void
	 */
	private function delete_backup_files( int $attachment_id ): void {
		$dir = trailingslashit( $this->backup_dir() ) . $attachment_id;
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$files = glob( trailingslashit( $dir ) . '*' );
		foreach ( $files ?: [] as $f ) {
			if ( is_file( $f ) ) {
				@unlink( $f ); // phpcs:ignore
			}
		}
		@rmdir( $dir ); // phpcs:ignore
	}

	/**
	 * Limpia el respaldo cuando se elimina el adjunto.
	 *
	 * @param int $attachment_id ID.
	 * @return void
	 */
	public function on_delete_attachment( int $attachment_id ): void {
		$this->delete_backup_files( $attachment_id );
	}

	/**
	 * Calcula el tamaño total ocupado por los respaldos.
	 *
	 * @return int Bytes.
	 */
	public function total_backup_size(): int {
		$total = 0;
		$base  = $this->backup_dir();
		if ( ! is_dir( $base ) ) {
			return 0;
		}
		$it = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $base, \FilesystemIterator::SKIP_DOTS )
		);
		foreach ( $it as $file ) {
			if ( $file->isFile() ) {
				$total += $file->getSize();
			}
		}
		return $total;
	}
}
