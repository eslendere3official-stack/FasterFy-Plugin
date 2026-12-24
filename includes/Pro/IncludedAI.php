<?php
/**
 * IA incluida en la licencia Pro: los textos se piden al servicio de FasterFy.
 *
 * @package FasterFy
 */

declare( strict_types=1 );

namespace FasterFy\Pro;

use FasterFy\AI\Contracts\AIProvider;
use FasterFy\AI\OpenAIProvider;
use FasterFy\AI\VisionResult;
use FasterFy\Contracts\Bootable;
use FasterFy\License;

defined( 'ABSPATH' ) || exit;

/**
 * Proveedor que usa la licencia en lugar de una clave. El servicio elige el
 * modelo, cubre las caídas y descuenta cada imagen del cupo anual.
 */
final class IncludedAI extends OpenAIProvider implements Bootable {

	/**
	 * Último consumo conocido.
	 */
	private const USAGE = 'fasterfy_ai_usage';

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		add_filter( 'fasterfy_ai_included', fn( $included ): bool => $included || $this->is_ready() );
		add_filter( 'fasterfy_ai_usage', fn() => $this->is_ready() && ! $this->settings->has_api_key() ? $this->usage() : null );
		add_filter(
			'fasterfy_ai_provider',
			fn( AIProvider $provider ): AIProvider => $this->is_ready() && ! $this->settings->has_api_key() ? $this : $provider
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'included';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function is_ready(): bool {
		return '' !== FASTERFY_SERVICE_URL && null !== License::identity();
	}

	/**
	 * {@inheritDoc}
	 */
	public function health(): array {
		$response = $this->request( 'GET', '/v1/usage', '', 20 );
		if ( is_wp_error( $response ) ) {
			return [ 'ok' => false, 'message' => self::unreachable( $response )->message, 'temporary' => true ];
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return [ 'ok' => false, 'message' => $this->failure( $response )->message ];
		}
		return [ 'ok' => true, 'message' => __( 'The AI included in your license is working.', 'fasterfy' ) ];
	}

	/**
	 * {@inheritDoc}
	 */
	protected function chat( array $body, int $timeout ) {
		// El modelo lo elige el servicio, que puede probar dos seguidos.
		unset( $body['model'] );
		return $this->request( 'POST', '/v1/texts', (string) wp_json_encode( $body ), $timeout + 15 );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function failure( array $response ): VisionResult {
		$json   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$detail = 'HTTP ' . wp_remote_retrieve_response_code( $response ) . ' ' . self::error_message( $response );

		switch ( $json['error']['code'] ?? '' ) {
			case 'quota_exhausted':
				return VisionResult::stop( __( 'You have used all the AI images included in your plan for this year. You can move to a larger plan, or add your own AI key in SEO & Texts.', 'fasterfy' ), $detail );
			case 'invalid_licence':
				return VisionResult::stop( __( 'Your license could not be confirmed. Check that it is active and try again.', 'fasterfy' ), $detail );
			case 'invalid_request':
				return VisionResult::fail( __( 'The AI could not read this image.', 'fasterfy' ), false, 0, $detail );
		}
		return VisionResult::fail( __( 'The AI service is very busy right now. Try again in a few minutes.', 'fasterfy' ), true, 15, $detail );
	}

	/**
	 * Consumo del cupo anual, consultado como mucho una vez por hora.
	 *
	 * @return array{used: int, limit: int, renews: string}|null
	 */
	private function usage(): ?array {
		$usage = get_transient( self::USAGE );
		if ( false === $usage ) {
			$this->request( 'GET', '/v1/usage', '', 5 );
			$usage = get_transient( self::USAGE );
			if ( false === $usage ) {
				// Sin respuesta: no se vuelve a preguntar en cada carga del panel.
				set_transient( self::USAGE, [], MINUTE_IN_SECONDS );
			}
		}
		return $usage ?: null;
	}

	/**
	 * Envía una petición firmada con el secreto de la instalación.
	 *
	 * @param string $method  Método HTTP.
	 * @param string $path    Ruta.
	 * @param string $body    Cuerpo.
	 * @param int    $timeout Segundos de espera.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function request( string $method, string $path, string $body, int $timeout ) {
		$identity = (array) License::identity();
		$time     = (string) time();
		$response = wp_remote_request(
			untrailingslashit( FASTERFY_SERVICE_URL ) . $path,
			[
				'method'  => $method,
				'timeout' => $timeout,
				'headers' => [
					'Content-Type'         => 'application/json',
					'X-FasterFy-Install'   => (string) $identity['install'],
					'X-FasterFy-Time'      => $time,
					'X-FasterFy-Signature' => hash_hmac( 'sha256', $method . "\n" . $path . "\n" . $time . "\n" . $body, $identity['secret'] ),
				],
				'body'    => '' === $body ? null : $body,
			]
		);

		$json = is_wp_error( $response ) ? null : json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( isset( $json['usage_year'] ) ) {
			set_transient( self::USAGE, $json['usage_year'], HOUR_IN_SECONDS );
		}
		return $response;
	}
}
