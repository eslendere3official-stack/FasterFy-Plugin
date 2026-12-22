<?php

namespace FasterFy\Tests;

use FasterFy\AI\Contracts\AIProvider;
use FasterFy\AI\VisionResult;
use FasterFy\Core;
use FasterFy\Settings;

abstract class TestCase extends \WP_UnitTestCase {

	protected Core $ff;

	public function set_up() {
		parent::set_up();
		$this->ff = Core::instance();
		delete_option( Settings::OPTION_KEY );
		$this->ff->settings()->refresh();
		$this->ff->settings()->update( [ 'moderation' => [ 'enabled' => false ] ] );
		// Las pruebas nunca salen a Internet.
		add_filter( 'pre_http_request', static fn() => new \WP_Error( 'blocked', 'sin red' ) );
	}

	public function tear_down() {
		$this->remove_added_uploads();
		parent::tear_down();
	}

	/** Crea una imagen con ruido suficiente para que convertirla ahorre espacio. */
	protected function image( string $name, int $w = 1200, int $h = 800, bool $palette = false ): int {
		$file = wp_upload_dir()['path'] . '/' . $name;
		wp_mkdir_p( dirname( $file ) );
		$img = imagecreatetruecolor( $w, $h );
		mt_srand( crc32( $name ) );
		for ( $i = 0; $i < 200; $i++ ) {
			$color = imagecolorallocate( $img, mt_rand( 0, 255 ), mt_rand( 0, 255 ), mt_rand( 0, 255 ) );
			imagefilledellipse( $img, mt_rand( 0, $w ), mt_rand( 0, $h ), mt_rand( 20, 200 ), mt_rand( 20, 200 ), $color );
		}
		$png = str_ends_with( $name, '.png' );
		if ( $palette ) {
			imagetruecolortopalette( $img, true, 64 );
		}
		$png ? imagepng( $img, $file, 1 ) : imagejpeg( $img, $file, 95 );
		return $this->attach( $file, $png ? 'image/png' : 'image/jpeg' );
	}

	protected function attach( string $file, string $mime ): int {
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$id = wp_insert_attachment(
			[
				'post_mime_type' => $mime,
				'post_title'     => 'Título original',
				'post_content'   => 'Descripción original',
				'post_status'    => 'inherit',
			],
			$file
		);
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file ) );
		return $id;
	}

	protected function url( int $id, string $size = 'full' ): string {
		return wp_get_attachment_image_url( $id, $size );
	}

	/** Comprueba que cada URL de medios del texto existe en disco. */
	protected function assertLinksWork( int $expected, string $text ): void {
		$uploads = wp_upload_dir();
		$text    = str_replace( '\\/', '/', $text );
		preg_match_all( '#' . preg_quote( $uploads['baseurl'], '#' ) . '[^"\'\s)<]+#', $text, $m );
		$this->assertCount( $expected, $m[0], $text );
		foreach ( $m[0] as $url ) {
			$this->assertFileExists( str_replace( $uploads['baseurl'], $uploads['basedir'], rawurldecode( $url ) ), $url );
		}
	}

	/** Activa una IA simulada que devuelve las respuestas dadas, en orden. */
	protected function fake_ai( VisionResult ...$results ): void {
		$this->ff->settings()->update( [ 'ai' => [ 'enabled' => true, 'api_key' => 'x', 'generate_title' => true, 'hyphenate_title' => false ] ] );
		$fake = new class( $results ) implements AIProvider {
			public int $calls = 0;
			private array $results;
			public function __construct( array $results ) {
				$this->results = $results;
			}
			public function id(): string {
				return 'fake';
			}
			public function health(): array {
				return [ 'ok' => true, 'message' => '' ];
			}
			public function analyze( string $image_path, array $context = [] ): VisionResult {
				++$this->calls;
				return count( $this->results ) > 1 ? array_shift( $this->results ) : $this->results[0];
			}
		};
		$provider = new \ReflectionProperty( $this->ff->ai(), 'provider' );
		$provider->setAccessible( true );
		$provider->setValue( $this->ff->ai(), $fake );
	}

	protected static function described(): VisionResult {
		return VisionResult::ok( [ 'alt' => 'Alt IA', 'title' => 'Título IA', 'description' => 'Descripción IA', 'keywords' => 'mueble madera' ] );
	}

	protected function run_queue( string $mode, int $max = 20 ): array {
		$this->ff->queue()->start( [ 'mode' => $mode ] );
		do {
			$state = $this->ff->queue()->run_batch();
		} while ( 'running' === $state['status'] && 0 === (int) $state['retry_after'] && --$max > 0 );
		return $state;
	}
}
