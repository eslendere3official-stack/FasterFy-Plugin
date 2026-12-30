<?php

namespace FasterFy\Tests;

use FasterFy\Processors\ImageEngine;

final class SafetyTest extends TestCase {

	public function test_nothing_is_touched_without_a_backup(): void {
		$id  = $this->image( 'fragil.jpg' );
		$dir = $this->ff->backup()->backup_dir();
		rename( $dir, "$dir-aparte" );
		file_put_contents( $dir, 'impide crear la carpeta' );
		$file = get_attached_file( $id );
		$md5  = md5_file( $file );

		$outcome = $this->ff->queue()->process_item( $id, 'optimize' );
		unlink( $dir );
		rename( "$dir-aparte", $dir );

		$this->assertSame( 'fail', $outcome );
		$this->assertSame( $md5, md5_file( $file ) );
		$this->assertSame( 'error', get_post_meta( $id, '_fasterfy_status', true ) );
	}

	public function test_failed_thumbnails_leave_the_original_in_place(): void {
		$id   = $this->image( 'intacta.jpg' );
		$file = get_attached_file( $id );
		$meta = wp_get_attachment_metadata( $id );
		add_filter( 'wp_generate_attachment_metadata', '__return_empty_array' );
		$this->assertSame( 'fail', $this->ff->queue()->process_item( $id, 'optimize' ) );
		remove_filter( 'wp_generate_attachment_metadata', '__return_empty_array' );

		$this->assertSame( $file, get_attached_file( $id ) );
		$this->assertFileExists( $file );
		$this->assertSame( $meta, wp_get_attachment_metadata( $id ) );
		$this->assertSame( 'image/jpeg', get_post_mime_type( $id ) );
		$this->assertFileDoesNotExist( str_replace( '.jpg', '.webp', $file ) );
	}

	public function test_corrupt_image_is_reported_as_error(): void {
		$file = wp_upload_dir()['path'] . '/rota.jpg';
		file_put_contents( $file, 'no soy un jpg' );
		$id = $this->attach( $file, 'image/jpeg' );
		$this->assertSame( 'fail', $this->ff->queue()->process_item( $id, 'optimize' ) );
		$this->assertSame( 'error', get_post_meta( $id, '_fasterfy_status', true ) );
		$this->assertNotSame( '', $this->ff->queue()->last_error() );
	}

	public function test_optimizing_twice_does_not_degrade(): void {
		$this->ff->settings()->update( [ 'conversion' => [ 'png_to_webp' => false ] ] );
		$id = $this->image( 'doble.png' );
		$this->ff->queue()->process_item( $id, 'optimize' );
		$md5 = md5_file( get_attached_file( $id ) );
		$this->assertSame( 'skipped', $this->ff->queue()->process_item( $id, 'optimize' ) );
		$this->assertSame( $md5, md5_file( get_attached_file( $id ) ) );
	}

	public function test_saved_space_is_not_counted_twice_after_a_rollback(): void {
		$saved = fn(): int => $this->ff->scanner()->summary()['total_saved'];
		$id    = $this->image( 'ahorro.jpg' );
		$this->ff->queue()->process_item( $id, 'optimize' );
		$once = $saved();
		$this->assertGreaterThan( 0, $once );

		$this->ff->queue()->process_item( $id, 'rollback' );
		$this->assertSame( 0, $saved() );

		$this->ff->queue()->process_item( $id, 'optimize' );
		$this->assertSame( $once, $saved() );
	}

	public function test_rollback_does_not_overwrite_a_newer_file(): void {
		$id   = $this->image( 'nombre.jpg' );
		$file = get_attached_file( $id );
		$this->ff->queue()->process_item( $id, 'optimize' );
		file_put_contents( $file, 'archivo de otra persona' );
		$this->assertSame( 'success', $this->ff->queue()->process_item( $id, 'rollback' ) );
		$this->assertSame( 'archivo de otra persona', file_get_contents( $file ) );
		$this->assertNotSame( $file, get_attached_file( $id ) );
		$this->assertFileExists( get_attached_file( $id ) );
	}

	public function test_rollback_works_after_moving_the_site(): void {
		$id = $this->image( 'mudanza.jpg' );
		$this->ff->queue()->process_item( $id, 'optimize' );
		$record                  = get_post_meta( $id, '_fasterfy_backup', true );
		$record['backup_path']   = str_replace( ABSPATH, '/otro/servidor/', $record['backup_path'] );
		$record['original_file'] = str_replace( ABSPATH, '/otro/servidor/', $record['original_file'] );
		update_post_meta( $id, '_fasterfy_backup', $record );
		$this->assertSame( 'success', $this->ff->queue()->process_item( $id, 'rollback' ) );
		$this->assertStringEndsWith( 'mudanza.jpg', get_attached_file( $id ) );
	}

	public function test_palette_png_converts_to_webp_with_gd(): void {
		$id = $this->image( 'paleta.png', 600, 400, true );
		$to = get_temp_dir() . 'ff-paleta.webp';
		$gd = new \ReflectionMethod( ImageEngine::class, 'convert_gd' );
		$gd->setAccessible( true );
		$this->assertTrue( $gd->invoke( new ImageEngine(), get_attached_file( $id ), $to, 'webp', 80, 0 ) );
		$this->assertSame( 'image/webp', getimagesize( $to )['mime'] );
		unlink( $to );
	}

	public function engines(): array {
		$sets = [];
		foreach ( [ 'gd', 'imagick' ] as $engine ) {
			for ( $o = 1; $o <= 8; $o++ ) {
				$sets[ "$engine $o" ] = [ $engine, $o ];
			}
		}
		return $sets;
	}

	/** @dataProvider engines */
	public function test_camera_rotation_is_applied( string $engine, int $orientation ): void {
		if ( ! extension_loaded( $engine ) || ! function_exists( 'exif_read_data' ) ) {
			$this->markTestSkipped( "Falta $engine o exif." );
		}
		// Esquina superior izquierda roja una vez aplicada la rotación.
		$corner = [ 1 => [ 0, 0 ], 2 => [ 1, 0 ], 3 => [ 1, 1 ], 4 => [ 0, 1 ], 5 => [ 0, 0 ], 6 => [ 0, 1 ], 7 => [ 1, 1 ], 8 => [ 1, 0 ] ][ $orientation ];
		$img    = imagecreatetruecolor( 200, 100 );
		imagefilledrectangle( $img, $corner[0] * 120, $corner[1] * 50, $corner[0] * 120 + 79, $corner[1] * 50 + 49, imagecolorallocate( $img, 255, 0, 0 ) );
		$from = get_temp_dir() . 'ff-exif.jpg';
		$to   = get_temp_dir() . 'ff-exif.webp';
		imagejpeg( $img, $from, 95 );
		$exif = "Exif\0\0MM\0*\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0" . chr( $orientation ) . "\0\0\0\0\0\0";
		$jpeg = file_get_contents( $from );
		file_put_contents( $from, substr( $jpeg, 0, 2 ) . "\xFF\xE1" . pack( 'n', strlen( $exif ) + 2 ) . $exif . substr( $jpeg, 2 ) );

		$method = new \ReflectionMethod( ImageEngine::class, "convert_$engine" );
		$method->setAccessible( true );
		$args = [ $from, $to, 'webp', 90, 0 ];
		$this->assertTrue( $method->invoke( new ImageEngine(), ...( 'imagick' === $engine ? array_merge( $args, [ true ] ) : $args ) ) );

		$out = imagecreatefromwebp( $to );
		$this->assertSame( $orientation >= 5 ? [ 100, 200 ] : [ 200, 100 ], [ imagesx( $out ), imagesy( $out ) ] );
		$this->assertGreaterThan( 200, imagecolorsforindex( $out, imagecolorat( $out, 10, 10 ) )['red'] );
		$this->assertLessThan( 60, imagecolorsforindex( $out, imagecolorat( $out, imagesx( $out ) - 10, imagesy( $out ) - 10 ) )['red'] );
		unlink( $from );
		unlink( $to );
	}
}
