<?php
/**
 * Arranque de las pruebas sobre un WordPress real. Ver tests/README.md.
 */

$root = dirname( __DIR__ );
define( 'FASTERFY_SERVICE_URL', 'https://ia.example' );
require_once $root . '/vendor/autoload.php';

putenv( 'WP_PHPUNIT__TESTS_CONFIG=' . __DIR__ . '/wp-tests-config.php' );
$tests_dir = getenv( 'WP_TESTS_DIR' ) ?: getenv( 'WP_PHPUNIT__DIR' );

require_once $tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $root ): void {
		require $root . '/fasterfy.php';
		// Licencia activa mientras arranca el plugin, para que cargue el código Pro.
		\FasterFy\License::connect(
			new class() {
				public function can_use_premium_code(): bool {
					return true;
				}
			}
		);
	}
);
tests_add_filter( 'init', static fn() => \FasterFy\License::connect( null ), 1 );
tests_add_filter( 'init', [ \FasterFy\Activator::class, 'activate' ] );

require $tests_dir . '/includes/bootstrap.php';
