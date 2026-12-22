<?php
/**
 * Bloqueo atómico con caducidad, apoyado en la clave única de wp_options.
 *
 * @package FasterFy
 */

declare( strict_types=1 );

namespace FasterFy\Support;

defined( 'ABSPATH' ) || exit;

/**
 * A diferencia de un transient (leer y luego escribir), el INSERT IGNORE
 * garantiza que solo un proceso obtiene el bloqueo.
 */
final class Lock {

	private const PREFIX = 'fasterfy_lock_';

	/**
	 * Intenta obtener el bloqueo.
	 *
	 * @param string $name Nombre.
	 * @param int    $ttl  Segundos tras los que se considera abandonado.
	 * @return string Testigo para liberarlo, o cadena vacía si está ocupado.
	 */
	public static function acquire( string $name, int $ttl = 300 ): string {
		global $wpdb;

		$option = self::PREFIX . $name;
		$token  = ( time() + $ttl ) . ':' . wp_generate_password( 12, false );
		$insert = "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' )";

		if ( $wpdb->query( $wpdb->prepare( $insert, $option, $token ) ) ) { // phpcs:ignore
			return $token;
		}

		$held = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option ) );
		if ( '' !== $held && (int) $held >= time() ) {
			return '';
		}

		// Caducado: solo lo hereda quien consiga sustituir el valor que vio.
		$taken = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				$token,
				$option,
				$held
			)
		);
		return $taken ? $token : '';
	}

	/**
	 * Libera el bloqueo si sigue siendo nuestro.
	 *
	 * @param string $name  Nombre.
	 * @param string $token Testigo devuelto por acquire().
	 * @return void
	 */
	public static function release( string $name, string $token ): void {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
				self::PREFIX . $name,
				$token
			)
		);
	}
}
