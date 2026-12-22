<?php

namespace FasterFy\Tests;

use FasterFy\License;

/**
 * Versión gratuita: solo tiene sentido sobre una copia sin el código Pro.
 * Ver tests/README.md.
 *
 * @group free
 */
final class FreeTest extends TestCase {

	/** Ajustes que pudo dejar una licencia Pro caducada. */
	private function leftover_pro_settings(): void {
		$this->fake_ai( self::described() );
		$this->ff->settings()->update( [ 'ai' => [ 'semantic_rename' => true ], 'automation' => [ 'ai_on_upload' => true ] ] );
	}

	public function test_pro_code_is_absent(): void {
		$this->assertFalse( License::has_pro_code() );
		$this->assertFalse( License::is_pro() );
		$this->assertFileDoesNotExist( FASTERFY_PATH . 'admin/js/fasterfy-pro.js' );
	}

	public function test_whole_library_can_be_optimized_and_restored(): void {
		$id = $this->image( 'gratis.jpg', 400, 300 );
		$this->assertSame( 1, $this->run_queue( 'optimize' )['succeeded'] );
		$this->assertSame( 'image/webp', get_post_mime_type( $id ) );
		$this->assertSame( 1, $this->run_queue( 'rollback' )['succeeded'] );
		$this->assertSame( 'image/jpeg', get_post_mime_type( $id ) );
	}

	public function test_texts_are_written_image_by_image(): void {
		$this->leftover_pro_settings();
		$id   = $this->image( 'elegida.jpg', 400, 300 );
		$file = get_attached_file( $id );
		$this->assertSame( 'success', $this->ff->queue()->describe_item( $id )['outcome'] );
		$this->assertSame( 'Alt IA', get_post_meta( $id, '_wp_attachment_image_alt', true ) );
		$this->assertSame( $file, get_attached_file( $id ) );
	}

	public function test_uploads_are_only_optimized(): void {
		$this->leftover_pro_settings();
		$id = $this->image( 'subida.jpg', 400, 300 );
		$this->assertNotFalse( wp_next_scheduled( 'fasterfy_process_item', [ $id, 'optimize', 1 ] ) );
	}

	public function test_texts_for_the_whole_library_are_not_available(): void {
		$this->leftover_pro_settings();
		$this->image( 'una.jpg', 400, 300 );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$request = new \WP_REST_Request( 'POST', '/fasterfy/v1/queue/start' );
		$request->set_param( 'mode', 'ai' );
		$this->assertSame( 400, rest_do_request( $request )->get_status() );
		$this->assertNotSame( 'running', $this->ff->queue()->get_state()['status'] );
	}

	public function test_a_running_pro_queue_stops_cleanly(): void {
		$this->leftover_pro_settings();
		$this->image( 'otra.jpg', 400, 300 );
		$this->ff->queue()->start( [ 'mode' => 'optimize' ] );
		update_option( 'fasterfy_queue_state', array_merge( get_option( 'fasterfy_queue_state' ), [ 'mode' => 'both' ] ) );
		$state = $this->ff->queue()->run_batch();
		$this->assertSame( 'paused', $state['status'] );
		$this->assertNotSame( '', $state['notice'] );
	}
}
