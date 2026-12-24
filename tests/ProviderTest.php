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
		$this->assertStringContainsString( 'did not accept your key', $result->message );
		$this->assertSame( 'HTTP 400 API key not valid.', $result->detail );
		$this->assertTrue( $result->affects_all );
		$this->assertCount( 2, $this->sent );
	}

	public function test_connection_test_uses_the_chosen_model(): void {
		$this->provider( 'gemini-2.5-flash', static fn(): array => [ 404, [ [ 'error' => [ 'message' => 'This model is no longer available to new users.' ] ] ] ] );
		$health = ( new \FasterFy\AI\OpenAIProvider( $this->ff->settings() ) )->health();
		$this->assertFalse( $health['ok'] );
		$this->assertStringContainsString( 'not available for your key', $health['message'] );
		$this->assertSame( 'gemini-2.5-flash', $this->sent[0]['model'] );
	}

	public function test_busy_model_is_covered_by_another_one(): void {
		$this->provider(
			'gemini-3.8-flash',
			static fn( array $body ): array => 'gemini-3.8-flash' === $body['model']
				? [ 503, [ [ 'error' => [ 'message' => 'This model is currently experiencing high demand.' ] ] ] ]
				: self::described_json(),
			'https://generativelanguage.googleapis.com/v1beta/openai'
		);
		$this->assertSame( 'Un gato', $this->analyze()->alt );
		$this->assertSame( [ 'gemini-3.8-flash', 'gemini-3.6-flash' ], array_column( $this->sent, 'model' ) );

		// Durante un minuto se empieza por el que sí responde.
		$this->analyze();
		$this->assertCount( 3, $this->sent );
	}

	public function test_all_models_busy_asks_to_wait_in_plain_words(): void {
		$this->provider( 'gemini-3.8-flash', static fn(): array => [ 503, [ [ 'error' => [ 'message' => 'high demand' ] ] ] ], 'https://generativelanguage.googleapis.com/v1beta/openai' );
		$result = $this->analyze();
		$this->assertTrue( $result->retryable );
		$this->assertStringContainsString( 'very busy', $result->message );
		$this->assertCount( 3, $this->sent );
	}

	public function test_no_credit_is_not_retried(): void {
		$this->provider( 'gpt-6-luna', static fn(): array => [ 429, [ 'error' => [ 'message' => 'You exceeded your quota', 'code' => 'insufficient_quota' ] ] ] );
		$result = $this->analyze();
		$this->assertTrue( $result->affects_all );
		$this->assertFalse( $result->retryable );
	}

	public function test_svg_is_not_sent(): void {
		$this->provider( 'gpt-6-luna', static fn(): array => self::described_json() );
		$file = wp_tempnam( 'logo' ) . '.svg';
		file_put_contents( $file, '<svg xmlns="http://www.w3.org/2000/svg"/>' );
		$this->assertFalse( ( new \FasterFy\AI\OpenAIProvider( $this->ff->settings() ) )->analyze( $file )->success );
		$this->assertSame( [], $this->sent );
	}

	public function test_a_key_is_enough_to_connect(): void {
		$key = 'AIza' . str_repeat( 'x', 35 );
		$this->provider( 'gpt-6-luna', static fn(): array => [ 200, [ 'choices' => [] ] ] );
		$this->ff->settings()->update( [ 'ai' => [ 'api_key' => null ] ] );
		$this->assertTrue( $this->ff->ai()->connect( $key )['ok'] );
		$this->assertTrue( $this->ff->ai()->is_enabled() );
		$this->assertSame( $key, $this->ff->settings()->get_api_key() );
		$this->assertSame( 'gemini-3.8-flash', $this->sent[0]['model'] );
	}

	public function test_a_wrong_key_changes_nothing(): void {
		$this->provider( 'gpt-6-luna', static fn(): array => [ 401, [ 'error' => [ 'message' => 'Incorrect API key' ] ] ] );
		$before = $this->ff->settings()->all();
		$this->assertFalse( $this->ff->ai()->connect( 'sk-' . str_repeat( 'x', 40 ) )['ok'] );
		$this->assertSame( $before, $this->ff->settings()->all() );

		// Una clave de otro servicio no se envía a nadie.
		$sent = count( $this->sent );
		$this->assertFalse( $this->ff->ai()->connect( 'sk-or-v1-' . str_repeat( 'x', 40 ) )['ok'] );
		$this->assertCount( $sent, $this->sent );
	}

	/** Hace que los modelos dados no contesten a tiempo. */
	private function silent( string ...$models ): void {
		add_filter(
			'pre_http_request',
			static fn( $pre, $args ) => in_array( json_decode( $args['body'], true )['model'], $models, true )
				? new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 20001 milliseconds with 0 bytes received' )
				: $pre,
			30,
			2
		);
	}

	public function test_model_that_does_not_answer_is_covered_by_another_one(): void {
		$this->provider( 'gemini-3.8-flash', static fn(): array => self::described_json(), 'https://generativelanguage.googleapis.com/v1beta/openai' );
		$this->silent( 'gemini-3.8-flash' );
		$this->assertSame( 'Un gato', $this->analyze()->alt );

		// La siguiente imagen no vuelve a esperar por él.
		$this->sent = [];
		$this->analyze();
		$this->assertSame( [ 'gemini-3.6-flash' ], array_column( $this->sent, 'model' ) );
	}

	public function test_key_is_kept_when_no_model_answers(): void {
		$this->provider( 'gemini-3.8-flash', static fn(): array => self::described_json(), 'https://generativelanguage.googleapis.com/v1beta/openai' );
		$this->silent( 'gemini-3.8-flash', 'gemini-3.6-flash', 'gemini-3.5-flash-lite' );
		$key = 'AQ.' . str_repeat( 'x', 50 );
		$this->assertTrue( $this->ff->ai()->connect( $key )['ok'] );
		$this->assertSame( $key, $this->ff->settings()->get_api_key() );

		$result = $this->analyze();
		$this->assertTrue( $result->retryable );
		$this->assertStringContainsString( 'too long to answer', $result->message );
		$this->assertStringContainsString( 'cURL error 28', $result->detail );
	}
}
