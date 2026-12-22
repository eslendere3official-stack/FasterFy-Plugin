<?php
/**
 * Cambio seguro del archivo de un adjunto.
 *
 * @package FasterFy
 */

declare( strict_types=1 );

namespace FasterFy\Media;

use FasterFy\Support\DatabaseRewriter;

defined( 'ABSPATH' ) || exit;

/**
 * Único punto por el que pasan la optimización, el renombrado y la reversión.
 * El orden importa: primero existen los archivos nuevos, después se actualizan
 * los enlaces y solo al final se borran los antiguos. Si el proceso se corta,
 * sobran archivos, pero no falta ninguno.
 */
final class AttachmentFiles {

	/**
	 * Hace que un adjunto use $new_file, que ya debe existir en disco.
	 *
	 * @param int                      $attachment_id  ID.
	 * @param string                   $old_file       Archivo principal anterior.
	 * @param array<string,mixed>|bool $old_meta       Metadatos anteriores.
	 * @param string                   $new_file       Archivo principal nuevo (mismo directorio).
	 * @param string                   $mime           MIME nuevo.
	 * @param string                   $original_image Imagen previa al escalado de WordPress, si se conoce.
	 * @return bool False si no se pudo; el adjunto queda como estaba.
	 */
	public static function switch_to( int $attachment_id, string $old_file, $old_meta, string $new_file, string $mime, string $original_image = '' ): bool {
		$old_meta = is_array( $old_meta ) ? $old_meta : [];
		$old_mime = (string) get_post_mime_type( $attachment_id );
		$shared   = self::sharing_file( $attachment_id );

		self::point_to( $attachment_id, $new_file, $mime );

		$meta = 'image/svg+xml' === $mime ? $old_meta : self::generate_metadata( $attachment_id, $new_file );
		if ( 'image/svg+xml' !== $mime && empty( $meta['width'] ) ) {
			self::point_to( $attachment_id, $old_file, $old_mime );
			wp_update_attachment_metadata( $attachment_id, $old_meta );
			return false;
		}

		$dir = trailingslashit( dirname( $old_file ) );

		if ( 'image/svg+xml' !== $mime ) {
			// Tamaños que el tema actual ya no genera: se conservan tal cual, porque
			// puede haber contenido antiguo que los use.
			foreach ( (array) ( $old_meta['sizes'] ?? [] ) as $name => $size ) {
				if ( ! isset( $meta['sizes'][ $name ] ) && ! empty( $size['file'] ) && file_exists( $dir . $size['file'] ) ) {
					$meta['sizes'][ $name ] = $size;
				}
			}
			$original_image = $original_image ?: (string) ( $old_meta['original_image'] ?? '' );
			if ( '' !== $original_image && file_exists( $dir . $original_image ) ) {
				$meta['original_image'] = $original_image;
			}
			// La conversión elimina el EXIF; se mantiene lo que WordPress ya había leído.
			if ( ! empty( $old_meta['image_meta'] ) ) {
				$meta['image_meta'] = $old_meta['image_meta'];
			}
		} elseif ( isset( $meta['file'] ) ) {
			$meta['file'] = _wp_relative_upload_path( $new_file );
		}
		wp_update_attachment_metadata( $attachment_id, $meta );

		foreach ( $shared as $other_id ) {
			self::point_to( $other_id, $new_file, $mime );
			wp_update_attachment_metadata( $other_id, $meta );
		}

		DatabaseRewriter::replace_files( self::file_map( $old_file, $old_meta, $new_file, $meta ) );

		// Borrado final de lo que ya nadie usa.
		$keep = array_merge( [ wp_basename( $new_file ), (string) ( $meta['original_image'] ?? '' ) ], wp_list_pluck( $meta['sizes'] ?? [], 'file' ) );
		$old  = array_merge( [ wp_basename( $old_file ) ], wp_list_pluck( $old_meta['sizes'] ?? [], 'file' ) );
		foreach ( array_diff( array_unique( $old ), $keep ) as $name ) {
			if ( '' !== $name && is_file( $dir . $name ) ) {
				wp_delete_file( $dir . $name );
			}
		}

		clean_post_cache( $attachment_id );
		return true;
	}

	/**
	 * Correspondencia entre archivos antiguos y nuevos, relativa a uploads.
	 *
	 * @param string              $old_file Archivo principal anterior.
	 * @param array<string,mixed> $old_meta Metadatos anteriores.
	 * @param string              $new_file Archivo principal nuevo.
	 * @param array<string,mixed> $new_meta Metadatos nuevos.
	 * @return array<string, string>
	 */
	public static function file_map( string $old_file, array $old_meta, string $new_file, array $new_meta ): array {
		$old_relative = _wp_relative_upload_path( $old_file );
		$new_relative = _wp_relative_upload_path( $new_file );
		$old_dir      = '.' === dirname( $old_relative ) ? '' : dirname( $old_relative ) . '/';
		$new_dir      = '.' === dirname( $new_relative ) ? '' : dirname( $new_relative ) . '/';

		$map = [ $old_relative => $new_relative ];
		foreach ( (array) ( $old_meta['sizes'] ?? [] ) as $name => $size ) {
			if ( ! empty( $size['file'] ) && ! empty( $new_meta['sizes'][ $name ]['file'] ) ) {
				$map[ $old_dir . $size['file'] ] = $new_dir . $new_meta['sizes'][ $name ]['file'];
			}
		}
		return array_filter( $map, static fn( string $to, string $from ): bool => $to !== $from, ARRAY_FILTER_USE_BOTH );
	}

	/**
	 * Otros adjuntos que usan el mismo archivo (los plugins multilingües
	 * duplican el adjunto por idioma sin duplicar la imagen).
	 *
	 * @param int $attachment_id ID.
	 * @return int[]
	 */
	public static function sharing_file( int $attachment_id ): array {
		global $wpdb;
		$relative = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( '' === $relative ) {
			return [];
		}
		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s AND post_id <> %d",
					$relative,
					$attachment_id
				)
			)
		);
	}

	/**
	 * Indica si FasterFy está regenerando metadatos en este momento.
	 *
	 * @var bool
	 */
	private static bool $generating = false;

	/**
	 * Permite distinguir una subida del usuario de una regeneración propia.
	 *
	 * @return bool
	 */
	public static function is_generating(): bool {
		return self::$generating;
	}

	/**
	 * Regenera miniaturas sin que WordPress vuelva a escalar la imagen
	 * principal (cambiaría su nombre a mitad del proceso).
	 *
	 * @param int    $attachment_id ID.
	 * @param string $file          Archivo.
	 * @return array<string, mixed>
	 */
	private static function generate_metadata( int $attachment_id, string $file ): array {
		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		wp_raise_memory_limit( 'image' );

		self::$generating = true;
		add_filter( 'big_image_size_threshold', '__return_false', PHP_INT_MAX );
		try {
			$meta = wp_generate_attachment_metadata( $attachment_id, $file );
		} finally {
			remove_filter( 'big_image_size_threshold', '__return_false', PHP_INT_MAX );
			self::$generating = false;
		}
		return is_array( $meta ) ? $meta : [];
	}

	/**
	 * Actualiza el archivo, el MIME y el guid de un adjunto.
	 *
	 * @param int    $attachment_id ID.
	 * @param string $file          Archivo.
	 * @param string $mime          MIME.
	 * @return void
	 */
	private static function point_to( int $attachment_id, string $file, string $mime ): void {
		if ( get_attached_file( $attachment_id, true ) === $file && get_post_mime_type( $attachment_id ) === $mime ) {
			return;
		}
		update_attached_file( $attachment_id, $file );
		$uploads = wp_upload_dir( null, false );
		wp_update_post(
			[
				'ID'             => $attachment_id,
				'post_mime_type' => $mime,
				'guid'           => trailingslashit( $uploads['baseurl'] ) . _wp_relative_upload_path( $file ),
			]
		);
	}
}
