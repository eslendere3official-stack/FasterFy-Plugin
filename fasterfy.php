<?php
/**
 * Plugin Name:       FasterFy — Pro Media Optimizer
 * Plugin URI:        https://fasterfy.app
 * Description:       Converts your images to WebP/AVIF, compresses PNG, sanitizes SVG and writes alt text with AI. Works in bulk, in the background, and every original can be restored.
 * Version:           1.5.0
 * Requires at least: 6.0
 * Requires PHP:      8.0
 * Author:            FasterFy
 * Author URI:        https://fasterfy.app
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       fasterfy
 * Domain Path:       /languages
 *
 * @fs_premium_only /includes/Pro/, /admin/js/fasterfy-pro.js
 *
 * @package FasterFy
 */

declare( strict_types=1 );

namespace FasterFy;

// Evita el acceso directo.
defined( 'ABSPATH' ) || exit;

/*
|--------------------------------------------------------------------------
| Versión gratuita y Pro instaladas a la vez
|--------------------------------------------------------------------------
| Solo trabaja la primera que se carga. Freemius desactiva la gratuita al
| activar la Pro; si no está configurado, se avisa.
*/
if ( defined( 'FASTERFY_VERSION' ) ) {
	if ( function_exists( 'fasterfy_fs' ) && fasterfy_fs() ) {
		fasterfy_fs()->set_basename( is_dir( __DIR__ . '/includes/Pro' ), __FILE__ );
	} else {
		add_action(
			'admin_notices',
			static function (): void {
				printf( '<div class="notice notice-warning"><p>%s</p></div>', esc_html__( 'Two copies of FasterFy are active. Deactivate the one you do not want to use.', 'fasterfy' ) );
			}
		);
	}
	return;
}

/*
|--------------------------------------------------------------------------
| Constantes del plugin
|--------------------------------------------------------------------------
*/
define( 'FASTERFY_VERSION', '1.5.0' );
define( 'FASTERFY_FILE', __FILE__ );
define( 'FASTERFY_BASENAME', plugin_basename( __FILE__ ) );
define( 'FASTERFY_PATH', plugin_dir_path( __FILE__ ) );
define( 'FASTERFY_URL', plugin_dir_url( __FILE__ ) );
define( 'FASTERFY_INCLUDES', FASTERFY_PATH . 'includes/' );
define( 'FASTERFY_MIN_PHP', '8.0' );

// Producto de Freemius: ID y clave pública (pk_…). La clave secreta nunca va aquí.
define( 'FASTERFY_FREEMIUS_ID', '50553' );
define( 'FASTERFY_FREEMIUS_PUBLIC_KEY', 'pk_f48ab78a85555824e0a37f8a642f8' );
// Dirección del servicio de IA incluida en la versión Pro (carpeta service/). Vacía: cada cliente usa su clave.
if ( ! defined( 'FASTERFY_SERVICE_URL' ) ) {
	define( 'FASTERFY_SERVICE_URL', '' );
}

/*
|--------------------------------------------------------------------------
| Autoloader propio (PSR-4 ligero, sin Composer)
|--------------------------------------------------------------------------
| Mapea el namespace raíz "FasterFy\" al directorio /includes.
| Ejemplo: FasterFy\Processors\ImageProcessor => includes/Processors/ImageProcessor.php
*/
spl_autoload_register(
	static function ( string $class ): void {
		$prefix   = 'FasterFy\\';
		$base_dir = FASTERFY_INCLUDES;

		$len = strlen( $prefix );
		if ( 0 !== strncmp( $prefix, $class, $len ) ) {
			return;
		}

		$relative = substr( $class, $len );
		$relative = str_replace( '\\', '/', $relative );
		$file     = $base_dir . $relative . '.php';

		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

// Carga opcional del autoloader de Composer si el usuario ejecutó "composer install".
if ( is_readable( FASTERFY_PATH . 'vendor/autoload.php' ) ) {
	require_once FASTERFY_PATH . 'vendor/autoload.php';
}

/*
|--------------------------------------------------------------------------
| Comprobación de versión de PHP
|--------------------------------------------------------------------------
*/
if ( version_compare( PHP_VERSION, FASTERFY_MIN_PHP, '<' ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: required PHP version, 2: current PHP version */
						__( 'FasterFy needs PHP %1$s or higher. Your server runs PHP %2$s.', 'fasterfy' ),
						FASTERFY_MIN_PHP,
						PHP_VERSION
					)
				)
			);
		}
	);
	return;
}

/*
|--------------------------------------------------------------------------
| Licencias y ciclo de vida
|--------------------------------------------------------------------------
*/
require_once FASTERFY_INCLUDES . 'freemius.php';

register_activation_hook( __FILE__, [ Activator::class, 'activate' ] );
register_deactivation_hook( __FILE__, [ Deactivator::class, 'deactivate' ] );
if ( fasterfy_fs() ) {
	fasterfy_fs()->add_action( 'after_uninstall', [ Uninstaller::class, 'run' ] );
} else {
	register_uninstall_hook( __FILE__, [ Uninstaller::class, 'run' ] );
}

/*
|--------------------------------------------------------------------------
| Arranque
|--------------------------------------------------------------------------
*/
add_action(
	'plugins_loaded',
	static function (): void {
		Core::instance()->boot();
	},
	5
);
