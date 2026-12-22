<?php
/**
 * Capa de administración: registra el menú, encola los assets del panel
 * SPA y añade enlaces/acciones contextuales.
 *
 * @package FasterFy
 */

declare( strict_types=1 );

namespace FasterFy\Admin;

use FasterFy\Contracts\Bootable;
use FasterFy\Core;
use FasterFy\License;

defined( 'ABSPATH' ) || exit;

/**
 * Gestiona la interfaz de administración de FasterFy.
 */
final class Admin implements Bootable {

	public const MENU_SLUG = 'fasterfy';

	/**
	 * Núcleo.
	 *
	 * @var Core
	 */
	private Core $core;

	/**
	 * Sufijo del hook de la página del plugin.
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

	/**
	 * Constructor.
	 *
	 * @param Core $core Núcleo.
	 */
	public function __construct( Core $core ) {
		$this->core = $core;
	}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		add_action( 'admin_menu', [ $this, 'register_menu' ] );
		add_action( 'admin_init', [ $this, 'privacy_policy_content' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
		add_filter( 'plugin_action_links_' . FASTERFY_BASENAME, [ $this, 'action_links' ] );
		// Acción rápida en la fila de cada adjunto del listado de medios.
		add_filter( 'media_row_actions', [ $this, 'media_row_actions' ], 10, 2 );
	}

	/**
	 * Registra el menú principal del plugin.
	 *
	 * @return void
	 */
	public function register_menu(): void {
		$this->hook_suffix = (string) add_menu_page(
			__( 'FasterFy', 'fasterfy' ),
			__( 'FasterFy', 'fasterfy' ),
			'manage_options',
			self::MENU_SLUG,
			[ $this, 'render_app' ],
			$this->menu_icon(),
			81
		);
	}

	/**
	 * Ícono del menú (escudo de marca FasterFy) como data URI SVG.
	 *
	 * @return string
	 */
	private function menu_icon(): string {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48">'
			. '<path d="M24 2 44 13 44 35 24 46 4 35 4 13Z" fill="#33EE33"/>'
			. '<path d="M26 10 15 27 22 27 19 39 33 21 25 21Z" fill="#1F1F1F"/>'
			. '</svg>';
		return 'data:image/svg+xml;base64,' . base64_encode( $svg );
	}

	/**
	 * Renderiza el contenedor de la SPA.
	 *
	 * @return void
	 */
	public function render_app(): void {
		$view = FASTERFY_PATH . 'admin/views/app.php';
		if ( is_readable( $view ) ) {
			require $view;
		}
	}

	/**
	 * Propone un texto para la política de privacidad del sitio.
	 *
	 * @return void
	 */
	public function privacy_policy_content(): void {
		wp_add_privacy_policy_content(
			'FasterFy',
			wp_kses_post(
				'<p>' . __( 'If you turn on text generation, FasterFy sends a copy of your images to the AI service you set up, so it can describe them. If any image shows people, mention that service here and link to its privacy policy.', 'fasterfy' ) . '</p>' .
				'<p>' . __( 'FasterFy does not collect data about your visitors.', 'fasterfy' ) . '</p>'
			)
		);
	}

	/**
	 * Encola CSS/JS solo en la página del plugin.
	 *
	 * @param string $hook_suffix Hook actual.
	 * @return void
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( $hook_suffix !== $this->hook_suffix ) {
			return;
		}

		wp_enqueue_style(
			'fasterfy-admin',
			FASTERFY_URL . 'admin/css/fasterfy-admin.css',
			[],
			FASTERFY_VERSION
		);

		/**
		 * Se dispara antes de encolar el panel, para sumarle otros scripts.
		 */
		do_action( 'fasterfy_enqueue_panel' );

		wp_enqueue_script(
			'fasterfy-admin',
			FASTERFY_URL . 'admin/js/fasterfy-admin.js',
			[ 'wp-hooks', 'wp-i18n' ],
			FASTERFY_VERSION,
			true
		);
		wp_set_script_translations( 'fasterfy-admin', 'fasterfy', FASTERFY_PATH . 'languages' );

		wp_localize_script(
			'fasterfy-admin',
			'FasterFyData',
			[
				'restUrl'      => esc_url_raw( rest_url( 'fasterfy/v1' ) ),
				'nonce'        => wp_create_nonce( 'wp_rest' ),
				'settings'     => $this->core->settings()->for_frontend(),
				'capabilities' => [
					'image'        => $this->core->processor()->capabilities(),
					'queue_engine' => $this->core->queue()->engine_label(),
					'supported'    => $this->core->processor()->supported_mimes(),
				],
				'adminUrl'     => esc_url_raw( admin_url() ),
				'version'      => FASTERFY_VERSION,
				'license'      => License::for_panel(),
			]
		);
	}

	/**
	 * Añade enlace "Dashboard" en la lista de plugins.
	 *
	 * @param string[] $links Enlaces.
	 * @return string[]
	 */
	public function action_links( array $links ): array {
		$url   = admin_url( 'admin.php?page=' . self::MENU_SLUG );
		$extra = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Dashboard', 'fasterfy' ) . '</a>';
		array_unshift( $links, $extra );
		return $links;
	}

	/**
	 * Añade una acción "Optimizar con FasterFy" a cada fila de medios.
	 *
	 * @param array<string, string> $actions Acciones.
	 * @param \WP_Post               $post    Adjunto.
	 * @return array<string, string>
	 */
	public function media_row_actions( array $actions, \WP_Post $post ): array {
		if ( 'attachment' !== $post->post_type ) {
			return $actions;
		}
		if ( ! $this->core->processor()->supports_mime( (string) $post->post_mime_type ) ) {
			return $actions;
		}
		$url = admin_url( 'admin.php?page=' . self::MENU_SLUG . '#/media?focus=' . $post->ID );
		$actions['fasterfy'] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Optimize (FasterFy)', 'fasterfy' ) . '</a>';
		return $actions;
	}
}
