<?php
/**
 * Funciones de FasterFy Pro. Esta carpeta no se incluye en la versión gratuita.
 *
 * @package FasterFy
 */

declare( strict_types=1 );

namespace FasterFy\Pro;

use FasterFy\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Conecta las funciones Pro con los puntos de extensión del plugin.
 */
final class Pro {

	/**
	 * Arranca las funciones Pro.
	 *
	 * @param Core $core Núcleo.
	 * @return void
	 */
	public static function boot( Core $core ): void {
		( new LibraryTexts( $core ) )->register_hooks();
		( new SemanticRenamer( $core->settings() ) )->register_hooks();
		( new Moderation( $core->settings() ) )->register_hooks();
		( new IncludedAI( $core->settings() ) )->register_hooks();
		( new Exclusions( $core->settings() ) )->register_hooks();

		add_action( 'fasterfy_enqueue_panel', [ self::class, 'enqueue_panel' ] );
	}

	/**
	 * Carga la parte Pro del panel, antes que el panel principal.
	 *
	 * @return void
	 */
	public static function enqueue_panel(): void {
		wp_enqueue_script( 'fasterfy-pro', FASTERFY_URL . 'admin/js/fasterfy-pro.js', [ 'wp-hooks', 'wp-i18n' ], FASTERFY_VERSION, true );
		wp_set_script_translations( 'fasterfy-pro', 'fasterfy', FASTERFY_PATH . 'languages' );
	}
}
