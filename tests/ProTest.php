<?php

namespace FasterFy\Tests;

/**
 * Funciones Pro.
 *
 * @group pro
 */
final class ProTest extends TestCase {

	private function moderation_says( bool $flagged ): void {
		add_filter(
			'pre_http_request',
			static fn( $pre, $args, $url ) => str_contains( $url, '/moderations' ) ? [
				'headers'  => [],
				'response' => [ 'code' => 200, 'message' => 'OK' ],
				'body'     => wp_json_encode( [ 'results' => [ [ 'flagged' => $flagged, 'categories' => [ 'sexual' => $flagged ], 'category_scores' => [ 'sexual' => $flagged ? 0.99 : 0.01 ] ] ] ] ),
			] : $pre,
			20,
			3
		);
	}

	public function test_sensitive_image_is_not_sent_to_the_ai(): void {
		$id = $this->image( 'sensible.jpg', 400, 300 );
		$this->fake_ai( self::described() );
		$this->ff->settings()->update( [ 'moderation' => [ 'enabled' => true, 'fallback_alt' => 'Imagen' ] ] );

		$this->moderation_says( true );
		$this->ff->queue()->process_item( $id, 'ai' );
		$this->assertSame( 0, $this->ff->ai()->provider()->calls );
		$this->assertSame( 'blocked', get_post_meta( $id, '_fasterfy_ai_status', true ) );
		$this->assertSame( 'Imagen', get_post_meta( $id, '_wp_attachment_image_alt', true ) );
	}

	public function test_safe_image_is_described(): void {
		$id = $this->image( 'normal.jpg', 400, 300 );
		$this->fake_ai( self::described() );
		$this->ff->settings()->update( [ 'moderation' => [ 'enabled' => true ] ] );
		$this->moderation_says( false );
		$this->ff->queue()->process_item( $id, 'ai' );
		$this->assertSame( 'Alt IA', get_post_meta( $id, '_wp_attachment_image_alt', true ) );
	}

	public function test_texts_are_written_on_upload(): void {
		$this->fake_ai( self::described() );
		$this->ff->settings()->update( [ 'automation' => [ 'ai_on_upload' => true ] ] );
		$id = $this->image( 'subida.jpg', 400, 300 );
		$this->assertNotFalse( wp_next_scheduled( 'fasterfy_process_item', [ $id, 'both', 1 ] ) );

		$this->ff->settings()->update( [ 'automation' => [ 'optimize_on_upload' => false ] ] );
		$id = $this->image( 'subida-2.jpg', 400, 300 );
		$this->assertNotFalse( wp_next_scheduled( 'fasterfy_process_item', [ $id, 'ai', 1 ] ) );
	}

	public function test_whole_library_gets_texts(): void {
		$ids = [ $this->image( 'a.jpg', 400, 300 ), $this->image( 'b.jpg', 400, 300 ) ];
		$this->fake_ai( self::described() );
		$this->assertSame( 2, $this->run_queue( 'both' )['succeeded'] );
		foreach ( $ids as $id ) {
			$this->assertSame( 'image/webp', get_post_mime_type( $id ) );
			$this->assertSame( 'Alt IA', get_post_meta( $id, '_wp_attachment_image_alt', true ) );
		}
	}
}
