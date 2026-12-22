<?php

namespace FasterFy\Tests;

use FasterFy\AI\VisionResult;
use FasterFy\Support\Lock;

final class QueueTest extends TestCase {

	private function small_images( int $n ): array {
		$ids = [];
		for ( $i = 0; $i < $n; $i++ ) {
			$ids[] = $this->image( "cola-$i.jpg", 400, 300 );
		}
		return $ids;
	}

	/** @group pro */
	public function test_excluded_images_do_not_stop_the_queue(): void {
		$ids = $this->small_images( 5 );
		$this->ff->settings()->update( [ 'exclusions' => [ 'attachment_ids' => array_slice( $ids, 0, 3 ) ], 'throttling' => [ 'batch_size' => 2 ] ] );
		$state = $this->run_queue( 'optimize' );
		$this->assertSame( 'completed', $state['status'] );
		$this->assertSame( [ 2, 2 ], [ $state['total'], $state['succeeded'] ] );
		$this->assertSame( 'image/jpeg', get_post_mime_type( $ids[0] ) );
	}

	/** @group pro */
	public function test_excluded_folder_only_matches_that_folder(): void {
		$id  = $this->image( 'carpeta.jpg', 400, 300 );
		$dir = dirname( get_post_meta( $id, '_wp_attached_file', true ) );
		$this->ff->settings()->update( [ 'exclusions' => [ 'directories' => [ substr( $dir, 0, -1 ) ] ] ] );
		$this->assertSame( 1, $this->ff->scanner()->count_pending() );
		$this->ff->settings()->update( [ 'exclusions' => [ 'directories' => [ "/$dir/" ] ] ] );
		$this->assertSame( 0, $this->ff->scanner()->count_pending() );
		$this->assertTrue( $this->ff->scanner()->is_excluded( $id ) );
	}

	public function test_queue_ends_when_images_fail(): void {
		$this->small_images( 1 );
		$file = wp_upload_dir()['path'] . '/mala.jpg';
		file_put_contents( $file, str_repeat( 'no soy un jpg ', 20 ) );
		$this->attach( $file, 'image/jpeg' );
		$state = $this->run_queue( 'optimize' );
		$this->assertSame( 'completed', $state['status'] );
		$this->assertSame( [ 1, 1 ], [ $state['succeeded'], $state['failed'] ] );
		// Una ejecución nueva la vuelve a intentar.
		$this->assertSame( 1, $this->run_queue( 'optimize' )['failed'] );
	}

	public function test_both_without_ai_ends(): void {
		$this->small_images( 2 );
		$state = $this->run_queue( 'both' );
		$this->assertSame( [ 'completed', 2 ], [ $state['status'], $state['processed'] ] );
	}

	public function test_mass_rollback_ends_with_missing_backup(): void {
		$ids = $this->small_images( 2 );
		$this->run_queue( 'optimize' );
		$record = get_post_meta( $ids[0], '_fasterfy_backup', true );
		unlink( $record['backup_path'] );
		$state = $this->run_queue( 'rollback' );
		$this->assertSame( [ 'completed', 1, 1 ], [ $state['status'], $state['succeeded'], $state['failed'] ] );
	}

	/** @group pro */
	public function test_rate_limited_image_is_retried_not_lost(): void {
		$this->small_images( 2 );
		$this->fake_ai( VisionResult::fail( '429', true, 7 ), self::described() );
		$state = $this->run_queue( 'ai' );
		$this->assertSame( [ 'running', 7, 0 ], [ $state['status'], $state['retry_after'], $state['processed'] ] );
		$state = $this->ff->queue()->run_batch();
		$this->assertSame( [ 'completed', 2 ], [ $state['status'], $state['succeeded'] ] );
	}

	/** @group pro */
	public function test_sustained_rate_limit_pauses(): void {
		$this->small_images( 1 );
		$this->fake_ai( VisionResult::fail( '429', true, 7 ) );
		$this->ff->queue()->start( [ 'mode' => 'ai' ] );
		for ( $i = 0; $i < 6; $i++ ) {
			$state = $this->ff->queue()->run_batch();
		}
		$this->assertSame( 'paused', $state['status'] );
		$this->assertNotSame( '', $state['notice'] );
	}

	public function test_pausing_mid_batch_is_respected(): void {
		$this->small_images( 3 );
		$pause = function ( $meta ) {
			$this->ff->queue()->pause();
			return $meta;
		};
		add_filter( 'wp_generate_attachment_metadata', $pause );
		$state = $this->run_queue( 'optimize' );
		remove_filter( 'wp_generate_attachment_metadata', $pause );
		$this->assertSame( [ 'paused', 1 ], [ $state['status'], $state['processed'] ] );

		$this->ff->queue()->resume();
		$state = $this->ff->queue()->run_batch();
		$this->assertSame( [ 'completed', 3 ], [ $state['status'], $state['processed'] ] );
	}

	public function test_lock_is_exclusive_and_expires(): void {
		$first = Lock::acquire( 'x' );
		$this->assertNotSame( '', $first );
		$this->assertSame( '', Lock::acquire( 'x' ) );
		Lock::release( 'x', 'otro' );
		$this->assertSame( '', Lock::acquire( 'x' ) );
		Lock::release( 'x', $first );
		$this->assertNotSame( '', Lock::acquire( 'x', -10 ) );
		$this->assertNotSame( '', Lock::acquire( 'x' ) );
	}

	public function test_busy_image_is_not_processed_twice(): void {
		$id   = $this->small_images( 1 )[0];
		$lock = Lock::acquire( "item_$id" );
		$this->assertSame( 'busy', $this->ff->queue()->process_item( $id, 'optimize' ) );
		Lock::release( "item_$id", $lock );
	}

	public function test_upload_is_queued_once_when_thumbnails_are_ready(): void {
		$id = $this->image( 'nueva.jpg', 400, 300 );
		$this->assertNotFalse( wp_next_scheduled( 'fasterfy_process_item', [ $id, 'optimize', 1 ] ) );
		$this->ff->queue()->process_item_async( $id, 'optimize' );
		$this->assertSame( 'image/webp', get_post_mime_type( $id ) );
		$this->ff->queue()->process_item( $id, 'rollback' );
		$this->assertFalse( wp_next_scheduled( 'fasterfy_process_item', [ $id, 'optimize', 1 ] ) );
	}
}
