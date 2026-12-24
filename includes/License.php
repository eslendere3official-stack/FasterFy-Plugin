<?php
/**
 * Licencia de FasterFy Pro. Es el único punto del plugin que habla con Freemius.
 *
 * @package FasterFy
 */

declare( strict_types=1 );

namespace FasterFy;

defined( 'ABSPATH' ) || exit;

/**
 * Indica si las funciones Pro están disponibles y dónde gestionarlas.
 *
 * El código Pro no viaja en la versión gratuita: esta clase solo decide si se
 * carga cuando existe.
 */
final class License {

	/**
	 * SDK de Freemius, o null si no está configurado.
	 *
	 * @var object|null
	 */
	private static ?object $freemius = null;

	/**
	 * Conecta el SDK ya inicializado.
	 *
	 * @param object|null $freemius SDK de Freemius.
	 * @return void
	 */
	public static function connect( ?object $freemius ): void {
		self::$freemius = $freemius;
	}

	/**
	 * Indica si esta copia del plugin incluye el código Pro.
	 *
	 * @return bool
	 */
	public static function has_pro_code(): bool {
		return is_readable( FASTERFY_INCLUDES . 'Pro/Pro.php' );
	}

	/**
	 * Indica si hay una licencia que permite usar las funciones Pro.
	 *
	 * @return bool
	 */
	public static function is_pro(): bool {
		if ( ! self::has_pro_code() ) {
			return false;
		}
		// Sin producto de Freemius (desarrollo y pruebas) no hay licencia que comprobar.
		if ( '' === FASTERFY_FREEMIUS_ID ) {
			return true;
		}
		return null !== self::$freemius && self::$freemius->can_use_premium_code();
	}

	/**
	 * Identidad de este sitio ante el servicio de IA incluida: su número de
	 * instalación en Freemius y el secreto con el que firma las peticiones.
	 *
	 * @return array{install: int, secret: string}|null Null si no hay licencia activa.
	 */
	public static function identity(): ?array {
		if ( null === self::$freemius || ! self::is_pro() ) {
			return null;
		}
		$site = self::$freemius->get_site();
		return is_object( $site ) ? [ 'install' => (int) $site->id, 'secret' => (string) $site->secret_key ] : null;
	}

	/**
	 * Datos que necesita el panel.
	 *
	 * @return array{pro: bool, plan: string, manage_url: string, upgrade_url: string}
	 */
	public static function for_panel(): array {
		$pro = self::is_pro();
		return [
			'pro'         => $pro,
			'plan'        => $pro && null !== self::$freemius ? (string) self::$freemius->get_plan_title() : '',
			'manage_url'  => $pro && null !== self::$freemius ? (string) self::$freemius->get_account_url() : '',
			'upgrade_url' => ! $pro && null !== self::$freemius ? (string) self::$freemius->get_upgrade_url() : '',
		];
	}
}
