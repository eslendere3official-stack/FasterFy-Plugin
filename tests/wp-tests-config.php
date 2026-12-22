<?php
/**
 * Configuración de la base de datos de pruebas. SE BORRA en cada ejecución.
 */

$core = getenv( 'WP_CORE_DIR' ) ?: '/tmp/wordpress';
define( 'ABSPATH', rtrim( $core, '/' ) . '/' );

define( 'DB_NAME', getenv( 'WP_TESTS_DB_NAME' ) ?: 'fasterfy_tests' );
define( 'DB_USER', getenv( 'WP_TESTS_DB_USER' ) ?: 'root' );
define( 'DB_PASSWORD', getenv( 'WP_TESTS_DB_PASSWORD' ) ?: '' );
define( 'DB_HOST', getenv( 'WP_TESTS_DB_HOST' ) ?: '127.0.0.1' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

$table_prefix = 'fftests_';

define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'FasterFy Tests' );
define( 'WP_PHP_BINARY', 'php' );
define( 'WP_DEBUG', true );
