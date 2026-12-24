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
	 * Instancia de Freemius, o null si falta el SDK (lo añade bin/build-zip.sh).
	 *
	 * @return \Freemius|null
	 */
	function fasterfy_fs() {
		global $fasterfy_fs;

		if ( isset( $fasterfy_fs ) ) {
			return $fasterfy_fs;
		}

		$sdk = FASTERFY_PATH . 'vendor/freemius/wordpress-sdk/start.php';
		if ( ! is_readable( $sdk ) ) {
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

		// Pantalla de bienvenida: el icono de FasterFy y un mensaje corto.
		$fasterfy_fs->add_filter( 'plugin_icon', static fn() => FASTERFY_PATH . 'admin/images/icon.svg' );
		$title   = static fn() => '<h2 style="text-align:center">' . esc_html__( 'Do you want notices about FasterFy?', 'fasterfy' ) . '</h2>';
		$message = static fn() => esc_html__( 'You will get security and update notices by email, with a few tips and offers. To send them, FasterFy shares your email and basic details of your site with Freemius, our licensing service. If you skip this, everything works the same.', 'fasterfy' );
		$fasterfy_fs->add_filter( 'connect-header', $title );
		$fasterfy_fs->add_filter( 'connect-header_on-update', $title );
		$fasterfy_fs->add_filter( 'connect_message', $message );
		$fasterfy_fs->add_filter( 'connect_message_on_update', $message );

		// El SDK solo trae español de España: sirve para las demás variantes (es_CO, es_MX…).
		add_filter(
			'load_textdomain_mofile',
			static function ( $file, $domain ) {
				return 'freemius' === $domain && is_string( $file ) && ! is_readable( $file )
					? preg_replace( '/-es_\w+\.mo$/', '-es_ES.mo', $file )
					: $file;
			},
			10,
			2
		);

		do_action( 'fasterfy_fs_loaded' );

		return $fasterfy_fs;
	}
}

\FasterFy\License::connect( fasterfy_fs() );
