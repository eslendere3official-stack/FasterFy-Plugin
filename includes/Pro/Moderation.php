<?php
/**
 * Capa de moderación de contenido (NSFW / SafeSearch). Antes de enviar un
 * activo al modelo generativo, se evalúa si contiene material explícito o
 * violento. Si supera el umbral, se bloquea el envío para proteger las
 * cuentas de API corporativas.
 *
 * @package FasterFy
 */

declare( strict_types=1 );

namespace FasterFy\Pro;

use FasterFy\Contracts\Bootable;
use FasterFy\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Evalúa la seguridad del contenido visual.
 */
final class Moderation implements Bootable {

	/**
	 * Ajustes.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Ajustes.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		// Prioridad tardía: respeta el veredicto de otro servicio, si lo hay.
		add_filter( 'fasterfy_moderation_verdict', [ $this, 'evaluate' ], 100, 2 );
	}

	/**
	 * Determina si una imagen es segura para enviarse al modelo generativo.
	 *
	 * @param array|null $verdict    Veredicto de otro servicio, o null.
	 * @param string     $image_path Ruta de la imagen.
	 * @return array|null Veredicto, o null si no se pudo comprobar.
	 */
	public function evaluate( $verdict, $image_path ) {
		if ( is_array( $verdict )
			|| ! $this->settings->get( 'moderation.enabled', true )
			|| ! $this->settings->get( 'moderation.block_generative', true )
			|| ! $this->settings->has_api_key() ) {
			return $verdict;
		}
		return $this->evaluate_openai( (string) $image_path );
	}

	/**
	 * Evalúa usando el endpoint de moderación multimodal de OpenAI.
	 *
	 * @param string $image_path Ruta.
	 * @return array{safe: bool, score: float, categories: array<string, float>, message: string}|null
	 */
	private function evaluate_openai( string $image_path ): ?array {
		$mime   = (string) ( wp_check_filetype( $image_path )['type'] ?? 'image/jpeg' );
		$binary = @file_get_contents( $image_path ); // phpcs:ignore
		if ( false === $binary ) {
			return null;
		}
		$data_uri = 'data:' . $mime . ';base64,' . base64_encode( $binary ); // phpcs:ignore

		$base = untrailingslashit( (string) $this->settings->get( 'ai.api_base', 'https://api.openai.com/v1' ) );

		$response = wp_remote_post(
			$base . '/moderations',
			[
				'timeout' => 30,
				'headers' => [
					'Authorization' => 'Bearer ' . $this->settings->get_api_key(),
					'Content-Type'  => 'application/json',
				],
				'body'    => wp_json_encode(
					[
						'model' => 'omni-moderation-latest',
						'input' => [
							[
								'type'      => 'image_url',
								'image_url' => [ 'url' => $data_uri ],
							],
						],
					]
				),
			]
		);

		if ( is_wp_error( $response ) ) {
			return null;
		}
		$code = wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return null;
		}

		$body   = json_decode( wp_remote_retrieve_body( $response ), true );
		$result = $body['results'][0] ?? null;
		if ( ! is_array( $result ) ) {
			return null;
		}

		$scores    = isset( $result['category_scores'] ) && is_array( $result['category_scores'] ) ? $result['category_scores'] : [];
		$max_score = $scores ? (float) max( $scores ) : 0.0;
		$threshold = (float) $this->settings->get( 'moderation.nsfw_threshold', 0.7 );

		$flagged = ! empty( $result['flagged'] ) || $max_score >= $threshold;

		return [
			'safe'       => ! $flagged,
			'score'      => $max_score,
			'categories' => array_map( 'floatval', $scores ),
			'message'    => $flagged ? __( 'Content marked as sensitive by moderation.', 'fasterfy' ) : '',
		];
	}
}
