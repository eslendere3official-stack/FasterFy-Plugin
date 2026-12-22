<?php

namespace FasterFy\Tests;

/**
 * Peticiones al proveedor de IA.
 */
final class ProviderTest extends TestCase {

	/** @var array<int, array<string, mixed>> */
	private array $sent = [];

	/** Simula un proveedor: recibe el cuerpo y devuelve [ código, respuesta ]. */
	private function provider( string $model, callable $answer, string $base = 'https://api.openai.com/v1' ): void {
		$this->ff->settings()->update( [ 'ai' => [ 'enabled' => true, 'api_key' => 'x', 'api_base' => $base, 'vision_model' => $model ] ] );
		add_filter(
			'pre_http_request',
			function ( $pre, $args ) use ( $answer ) {
				$body         = json_decode( $args['body'], true );
				$this->sent[] = $body;
				[ $code, $json ] = $answer( $body );
				return [ 'headers' => [], 'response' => [ 'code' => $code, 'message' => '' ], 'body' => wp_json_encode( $json ) ];
			},
			20,
			2
		);
	}

	private static function described_json(): array {
		return [ 200, [ 'choices' => [ [ 'finish_reason' => 'stop', 'message' => [ 'content' => '{"alt":"Un gato","title":"Gato","description":"Un gato gris","keywords":"gato gris"}' ] ] ] ] ];
	}

	private function analyze(): \FasterFy\AI\VisionResult {
		return ( new \FasterFy\AI\OpenAIProvider( $this->ff->settings() ) )->analyze( get_attached_file( $this->image( 'gato.jpg', 400, 300 ) ) );
	}

	public function test_rejected_parameters_are_adjusted_and_remembered(): void {
		$this->provider(
			'gpt-6-luna',
			static function ( array $body ): array {
				foreach ( [ 'max_tokens', 'temperature' ] as $param ) {
					if ( isset( $body[ $param ] ) ) {
						return [ 400, [ 'error' => [ 'message' => "Unsupported parameter: '$param' is not supported with this model." ] ] ];
					}
				}
				return self::described_json();
			}
		);
		$this->assertSame( 'Un gato', $this->analyze()->alt );
		$this->assertCount( 3, $this->sent );
		$this->assertSame( 4000, $this->sent[2]['max_completion_tokens'] );
		$this->assertArrayHasKey( 'response_format', $this->sent[2] );

		$this->analyze();
		$this->assertCount( 4, $this->sent );
	}

	public function test_gemini_that_cannot_stop_thinking_still_answers(): void {
		$this->provider(
			'gemini-3.8-flash',
			static fn( array $body ): array => 'none' === ( $body['reasoning_effort'] ?? '' )
				? [ 400, [ [ 'error' => [ 'message' => 'Thinking cannot be disabled for this model.' ] ] ] ]
				: self::described_json(),
			'https://generativelanguage.googleapis.com/v1beta/openai'
		);
		$this->assertSame( 'Un gato', $this->analyze()->alt );
		$this->assertSame( [ 'none', 'low' ], array_column( $this->sent, 'reasoning_effort' ) );
	}

	public function test_unnamed_rejection_is_retried_only_once(): void {
		$this->provider( 'gemini-3.8-flash', static fn(): array => [ 400, [ [ 'error' => [ 'message' => 'API key not valid.' ] ] ] ] );
		$result = $this->analyze();
		$this->assertSame( 'API key not valid.', $result->message );
		$this->assertFalse( $result->retryable );
		$this->assertCount( 2, $this->sent );
	}

	public function test_connection_test_uses_the_chosen_model(): void {
		$this->provider( 'gemini-2.5-flash', static fn(): array => [ 404, [ [ 'error' => [ 'message' => 'This model is no longer available to new users.' ] ] ] ] );
		$health = ( new \FasterFy\AI\OpenAIProvider( $this->ff->settings() ) )->health();
		$this->assertFalse( $health['ok'] );
		$this->assertStringContainsString( 'no longer available', $health['message'] );
		$this->assertSame( 'gemini-2.5-flash', $this->sent[0]['model'] );
	}
}
