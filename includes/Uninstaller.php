<?php
/**
 * Rutina de desinstalación de FasterFy.
 *
 * No se usa uninstall.php porque impediría a Freemius cerrar la licencia del sitio.
 *
 * @package FasterFy
 */

declare( strict_types=1 );

namespace FasterFy;

defined( 'ABSPATH' ) || exit;

/**
 * Elimina los datos del plugin.
 */
final class Uninstaller {

	/**
	 * Borra los datos solo si se activó «eliminar datos al desinstalar» y no
	 * queda instalada la otra versión (gratuita o Pro), que usa los mismos.
	 *
	 * @return void
	 */
	public static function run(): void {
		global $wpdb;

		if ( self::other_copy_installed() ) {
			return;
		}

		$settings = get_option( 'fasterfy_settings', [] );
		$purge    = is_array( $settings ) && ! empty( $settings['advanced']['delete_data_on_uninstall'] );

		if ( ! $purge ) {
			return;
		}

		// Borra opciones.
		delete_option( 'fasterfy_settings' );
		delete_option( 'fasterfy_db_version' );
		delete_option( 'fasterfy_stats' );
		delete_option( 'fasterfy_queue_state' );
		delete_option( 'fasterfy_worker_token' );
		delete_option( 'fasterfy_repair_cursor' );
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'fasterfy\\_lock\\_%'" ); // phpcs:ignore WordPress.DB

		// Borra la tabla de logs.
		$table = $wpdb->prefix . 'fasterfy_log';
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB

		// Borra postmeta generada por el plugin.
		$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '_fasterfy_%'" ); // phpcs:ignore WordPress.DB

		// Limpia transitorios.
		delete_transient( 'fasterfy_scan_cache' );
	}

	/**
	 * Indica si hay otra copia de FasterFy instalada.
	 *
	 * @return bool
	 */
	private static function other_copy_installed(): bool {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$copies = array_filter( array_keys( get_plugins() ), static fn( $file ): bool => 'fasterfy.php' === wp_basename( (string) $file ) && file_exists( WP_PLUGIN_DIR . '/' . $file ) );
		return count( $copies ) > 1;
	}
}
