<?php
/**
 * Resultado del análisis de visión de una imagen.
 *
 * @package FasterFy
 */

declare( strict_types=1 );

namespace FasterFy\AI;

defined( 'ABSPATH' ) || exit;

/**
 * Value object con la salida del modelo multimodal.
 */
final class VisionResult {

	public bool $success = false;
	public string $message = '';

	/** Indica si el fallo es transitorio (rate limit, red, 5xx) y conviene reintentar. */
	public bool $retryable = false;

	/** Segundos sugeridos de espera antes de reintentar (Retry-After). */
	public int $retry_after = 0;

	/** Mensaje original del proveedor, para el registro. */
	public string $detail = '';

	/** El fallo no es de esta imagen y se repetiría en todas (clave, saldo, cupo). */
	public bool $affects_all = false;

	/** Texto alternativo (alt) denotativo y fáctico. */
	public string $alt = '';

	/** Título / leyenda sugeridos. */
	public string $title = '';

	/** Descripción detallada (1-2 frases) para el campo Descripción del adjunto. */
	public string $description = '';

	/** Términos clave para el renombrado semántico. */
	public string $keywords = '';

	/** Datos crudos / depuración. */
	public array $raw = [];

	/**
	 * Crea un resultado de éxito.
	 *
	 * @param array<string, mixed> $props Propiedades.
	 * @return self
	 */
	public static function ok( array $props = [] ): self {
		$r          = new self();
		$r->success = true;
		foreach ( $props as $k => $v ) {
			if ( property_exists( $r, $k ) ) {
				$r->{$k} = $v;
			}
		}
		return $r;
	}

	/**
	 * Crea un resultado de error.
	 *
	 * @param string $message     Mensaje.
	 * @param bool   $retryable   Si el fallo es transitorio y conviene reintentar.
	 * @param int    $retry_after Segundos sugeridos de espera.
	 * @param string $detail      Mensaje original del proveedor.
	 * @return self
	 */
	public static function fail( string $message, bool $retryable = false, int $retry_after = 0, string $detail = '' ): self {
		$r              = new self();
		$r->success     = false;
		$r->message     = $message;
		$r->retryable   = $retryable;
		$r->retry_after = max( 0, $retry_after );
		$r->detail      = $detail;
		return $r;
	}

	/**
	 * Crea un error que se repetiría en todas las imágenes: los trabajos masivos
	 * se pausan hasta que el usuario lo resuelva.
	 *
	 * @param string $message Mensaje.
	 * @param string $detail  Mensaje original del proveedor.
	 * @return self
	 */
	public static function stop( string $message, string $detail = '' ): self {
		$r              = self::fail( $message, false, 0, $detail );
		$r->affects_all = true;
		return $r;
	}
}
