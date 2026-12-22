<?php

namespace FasterFy\Tests;

use FasterFy\Settings;
use FasterFy\Uninstaller;

final class UninstallTest extends TestCase {

	public function test_data_is_kept_unless_the_user_asked_to_delete_it(): void {
		$id = $this->image( 'dato.jpg', 400, 300 );
		update_post_meta( $id, '_fasterfy_status', 'optimized' );

		Uninstaller::run();
		$this->assertNotFalse( get_option( Settings::OPTION_KEY ) );

		$this->ff->settings()->update( [ 'advanced' => [ 'delete_data_on_uninstall' => true ] ] );
		Uninstaller::run();
		$this->assertFalse( get_option( Settings::OPTION_KEY ) );
		wp_cache_flush();
		$this->assertSame( '', get_post_meta( $id, '_fasterfy_status', true ) );
	}
}
