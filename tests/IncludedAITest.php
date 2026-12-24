<?php

namespace FasterFy\Tests;

use FasterFy\License;

/**
 * IA incluida en la licencia Pro.
 *
 * @group pro
 */
final class IncludedAITest extends TestCase {

	/** @var array<int, array<string, mixed>> */
	private array $sent = [];

	/** Licencia simulada. */
	private object $licence;

	public function set_up() {
		parent::set_up();
		delete_transient( 'fasterfy_ai_usage' );
		$this->licence = new class() {
			public bool $active = true;
			public function can_use_premium_code(): bool {
				return $this->active;
			}
			public function get_site(): object {
				return (object) [ 'id' => '5', 'secret_key' => 'sk_sitio' ];
			}
		};
		License::connect( $this->licence );
	}

	public function tear_down() {
		License::connect( null );
		parent::tear_down();
	}

	private function service( int $code, array $json ): void {
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $code, $json ) {
				if ( ! str_starts_with( $url, FASTERFY_SERVICE_URL ) ) {
					return $pre;
				}
				$this->sent[] = $args + [ 'url' => $url ];
				return [ 'headers' => [], 'response' => [ 'code' => $code, 'message' => '' ], 'body' => wp_json_encode( $json ) ];
			},
			20,
			3
		);
	}

	public function test_texts_need_no_key(): void {
		$id = $this->image( 'gato.jpg', 400, 300 );
		$this->service( 200, [ 'choices' => [ [ 'message' => [ 'content' => '{"alt":"Un gato","title":"Gato","description":"Un gato gris"}' ] ] ], 'usage_year' => [ 'used' => 3, 'limit' => 5000, 'renews' => '2027-12-23' ] ] );
		$this->assertTrue( $this->ff->ai()->is_enabled() );
		$this->assertSame( 'success', $this->ff->queue()->process_item( $id, 'ai' ) );
		$this->assertSame( 'Un gato', get_post_meta( $id, '_wp_attachment_image_alt', true ) );
		$this->assertSame( 3, apply_filters( 'fasterfy_ai_usage', null )['used'] );

		[ 'headers' => $headers, 'body' => $body, 'url' => $url ] = $this->sent[0];
		$this->assertSame( FASTERFY_SERVICE_URL . '/v1/texts', $url );
		$this->assertSame( hash_hmac( 'sha256', "POST\n/v1/texts\n{$headers['X-FasterFy-Time']}\n$body", 'sk_sitio' ), $headers['X-FasterFy-Signature'] );
		$this->assertStringNotContainsString( 'sk_sitio', wp_json_encode( $this->sent[0] ) );
	}

	public function test_own_key_comes_first(): void {
		$this->ff->settings()->update( [ 'ai' => [ 'enabled' => true, 'api_key' => 'x' ] ] );
		$this->assertSame( 'openai', $this->ff->ai()->provider()->id() );
		$this->ff->settings()->update( [ 'ai' => [ 'api_key' => null ] ] );
		$this->assertSame( 'included', $this->ff->ai()->provider()->id() );
	}

	public function test_used_up_allowance_pauses_the_queue(): void {
		$this->image( 'a.jpg', 400, 300 );
		$this->image( 'b.jpg', 400, 300 );
		$this->service( 402, [ 'error' => [ 'code' => 'quota_exhausted', 'message' => '' ] ] );
		$state = $this->run_queue( 'ai' );
		$this->assertSame( 'paused', $state['status'] );
		$this->assertStringContainsString( 'larger plan', $state['notice'] );
		$this->assertCount( 1, $this->sent );
		$this->assertSame( 2, $this->ff->scanner()->count_ai_pending() );
	}

	public function test_needs_a_licence(): void {
		$this->assertTrue( License::is_pro() );
		$this->licence->active = false;
		$this->assertFalse( License::is_pro() );
		$this->assertFalse( $this->ff->ai()->is_enabled() );
		License::connect( null );
		$this->assertFalse( License::is_pro() );
		$this->assertFalse( $this->ff->ai()->is_enabled() );
	}
}
