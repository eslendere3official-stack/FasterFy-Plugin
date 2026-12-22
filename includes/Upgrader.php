<?php
/**
 * Migraciones entre versiones.
 *
 * @package FasterFy
 */

declare( strict_types=1 );

namespace FasterFy;

use FasterFy\Media\AttachmentFiles;
use FasterFy\Support\DatabaseRewriter;

defined( 'ABSPATH' ) || exit;

/**
 * Las versiones anteriores a la 1.1.0 borraban las miniaturas antiguas sin
 * actualizar los enlaces que las usaban. El registro de respaldo conserva sus
 * nombres, así que esos enlaces se pueden recuperar.
 */
final class Upgrader {

	public const REPAIR_HOOK = 'fasterfy_repair_links';

	private const VERSION_OPTION = 'fasterfy_db_version';
	private const CURSOR_OPTION  = 'fasterfy_repair_cursor';
	private const BATCH          = 10;

	/**
	 * Ejecuta las migraciones pendientes, una sola vez por versión.
	 *
	 * @return void
	 */
	public static function maybe_upgrade(): void {
		$installed = (string) get_option( self::VERSION_OPTION, '' );
		if ( FASTERFY_VERSION === $installed ) {
			return;
		}
		if ( '' !== $installed && version_compare( $installed, '1.1.0', '<' ) ) {
			update_option( self::CURSOR_OPTION, 0, false );
			wp_schedule_single_event( time() + 10, self::REPAIR_HOOK );
		}
		update_option( self::VERSION_OPTION, FASTERFY_VERSION );
	}

	/**
	 * Repara por lotes los enlaces a archivos que ya no existen.
	 *
	 * @return void
	 */
	public static function repair_links(): void {
		global $wpdb;

		$cursor = (int) get_option( self::CURSOR_OPTION, 0 );
		$ids    = array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_fasterfy_backup' AND post_id > %d ORDER BY post_id ASC LIMIT %d",
					$cursor,
					self::BATCH
				)
			)
		);

		foreach ( $ids as $id ) {
			update_option( self::CURSOR_OPTION, $id, false );
			DatabaseRewriter::replace_files( self::broken_files( $id ) );
		}

		if ( count( $ids ) === self::BATCH ) {
			wp_schedule_single_event( time() + 10, self::REPAIR_HOOK );
		} else {
			delete_option( self::CURSOR_OPTION );
		}
	}

	/**
	 * Repara un adjunto concreto si la reparación general aún no ha terminado.
	 * Hay que hacerlo antes de revertirlo, porque después ya no queda registro.
	 *
	 * @param int $attachment_id ID.
	 * @return void
	 */
	public static function repair_before_rollback( int $attachment_id ): void {
		if ( false !== get_option( self::CURSOR_OPTION ) ) {
			DatabaseRewriter::replace_files( self::broken_files( $attachment_id ) );
		}
	}

	/**
	 * Archivos que un adjunto tenía antes de optimizarse y ya no están en disco.
	 *
	 * @param int $attachment_id ID.
	 * @return array<string, string> Ruta antigua => actual, relativas a uploads.
	 */
	private static function broken_files( int $attachment_id ): array {
		$record  = get_post_meta( $attachment_id, '_fasterfy_backup', true );
		$current = (string) get_attached_file( $attachment_id, true );
		$meta    = wp_get_attachment_metadata( $attachment_id, true );
		if ( empty( $record['attached_file'] ) || ! is_array( $meta ) || ! file_exists( $current ) ) {
			return [];
		}

		$basedir  = trailingslashit( wp_upload_dir( null, false )['basedir'] );
		$old_file = $basedir . $record['attached_file'];
		$map      = AttachmentFiles::file_map( $old_file, (array) $record['metadata'], $current, $meta );

		// Si el nombre base cambiaba ("foto" → "foto-1"), la versión antigua sustituía
		// el prefijo "foto-" en todas las URLs: también en las de otras imágenes, como
		// "foto-playa.jpg", y dos veces en la propia ("foto-1-1.webp").
		$old_stem = pathinfo( $old_file, PATHINFO_FILENAME );
		$new_stem = pathinfo( $current, PATHINFO_FILENAME );
		if ( $old_stem !== $new_stem ) {
			$known = $map + self::current_files( $attachment_id );
			foreach ( self::attachments_named( dirname( (string) $record['attached_file'] ) . '/' . $old_stem . '-' ) as $other_id ) {
				$known += self::current_files( $other_id );
			}
			foreach ( $known as $from => $to ) {
				$name = wp_basename( $from );
				if ( str_starts_with( $name, $old_stem . '-' ) ) {
					$map += [ dirname( $from ) . '/' . $new_stem . substr( $name, strlen( $old_stem ) ) => $to ];
				}
			}
		}

		return array_filter( $map, static fn( string $from ): bool => ! file_exists( $basedir . $from ), ARRAY_FILTER_USE_KEY );
	}

	/**
	 * Archivos de un adjunto, por su nombre actual y por el que tenía al respaldarlo.
	 *
	 * @param int $attachment_id ID.
	 * @return array<string, string> Ruta conocida => ruta actual.
	 */
	private static function current_files( int $attachment_id ): array {
		$file  = (string) get_attached_file( $attachment_id, true );
		$meta  = (array) wp_get_attachment_metadata( $attachment_id, true );
		$paths = array_merge( [ wp_basename( $file ) ], array_values( wp_list_pluck( $meta['sizes'] ?? [], 'file' ) ) );
		$paths = array_map( static fn( string $name ): string => dirname( _wp_relative_upload_path( $file ) ) . '/' . $name, $paths );
		$files = array_combine( $paths, $paths );

		$record = get_post_meta( $attachment_id, '_fasterfy_backup', true );
		if ( ! empty( $record['attached_file'] ) ) {
			$old_file = trailingslashit( wp_upload_dir( null, false )['basedir'] ) . $record['attached_file'];
			$files   += AttachmentFiles::file_map( $old_file, (array) $record['metadata'], $file, $meta );
		}
		return $files;
	}

	/**
	 * Adjuntos cuyo archivo empieza por la ruta dada.
	 *
	 * @param string $prefix Comienzo de la ruta relativa a uploads.
	 * @return int[]
	 */
	private static function attachments_named( string $prefix ): array {
		global $wpdb;
		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value LIKE %s",
					$wpdb->esc_like( $prefix ) . '%'
				)
			)
		);
	}
}
