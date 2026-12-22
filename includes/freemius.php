<?php
/**
 * Arranque del SDK de Freemius (licencias, pagos y actualizaciones de la versión Pro).
 *
 * @package FasterFy
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'fasterfy_fs' ) ) {
	/**
	 * Instancia de Freemius, o null si el producto aún no está configurado.
	 *
	 * @return \Freemius|null
	 */
	function fasterfy_fs() {
		global $fasterfy_fs;

		if ( isset( $fasterfy_fs ) ) {
			return $fasterfy_fs;
		}

		$sdk = FASTERFY_PATH . 'vendor/freemius/wordpress-sdk/start.php';
		if ( '' === FASTERFY_FREEMIUS_ID || '' === FASTERFY_FREEMIUS_PUBLIC_KEY || ! is_readable( $sdk ) ) {
			return null;
		}
		require_once $sdk;

		$fasterfy_fs = fs_dynamic_init(
			array(
				'id'                  => FASTERFY_FREEMIUS_ID,
				'slug'                => 'fasterfy',
				'premium_slug'        => 'fasterfy-premium',
				'type'                => 'plugin',
				'public_key'          => FASTERFY_FREEMIUS_PUBLIC_KEY,
				'is_premium'          => \FasterFy\License::has_pro_code(),
				'premium_suffix'      => 'Pro',
				'has_premium_version' => true,
				'has_addons'          => false,
				'has_paid_plans'      => true,
				'is_org_compliant'    => true,
				'menu'                => array(
					'slug'    => 'fasterfy',
					'contact' => false,
					'support' => false,
				),
			)
		);

		do_action( 'fasterfy_fs_loaded' );

		return $fasterfy_fs;
	}
}

\FasterFy\License::connect( fasterfy_fs() );
