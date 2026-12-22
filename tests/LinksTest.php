<?php

namespace FasterFy\Tests;

use FasterFy\Processors\ImageEngine;
use FasterFy\Support\DatabaseRewriter;
use FasterFy\Upgrader;

final class LinksTest extends TestCase {

	/** Página con la imagen completa y dos miniaturas, más Elementor y un widget. */
	private function publish( int $id ): int {
		$html = '';
		foreach ( [ 'full', 'medium', 'large' ] as $size ) {
			$html .= '<img src="' . $this->url( $id, $size ) . '">';
		}
		$page = self::factory()->post->create( [ 'post_content' => $html ] );
		add_post_meta( $page, '_elementor_data', wp_slash( wp_json_encode( [ [ 'url' => $this->url( $id ), 'thumb' => $this->url( $id, 'medium' ) ] ] ) ) );
		update_option( 'widget_custom_html', [ 2 => [ 'title' => 'ñandú', 'content' => '<img src="' . $this->url( $id ) . '">' ] ] );
		return $page;
	}

	private function assertPageWorks( int $page ): void {
		$this->assertLinksWork( 3, get_post( $page )->post_content );
		$this->assertLinksWork( 2, get_post_meta( $page, '_elementor_data', true ) );
		$this->assertIsArray( json_decode( get_post_meta( $page, '_elementor_data', true ), true ) );
		$widget = get_option( 'widget_custom_html' );
		$this->assertSame( 'ñandú', $widget[2]['title'] );
		$this->assertLinksWork( 1, $widget[2]['content'] );
	}

	public function images(): array {
		return [
			'normal'          => [ 'casa.jpg', 1200, 800 ],
			'grande (scaled)' => [ 'grande.jpg', 3000, 2000 ],
			'con acentos'     => [ 'camión-ñu.jpg', 1200, 800 ],
			'png'             => [ 'logo.png', 1200, 800 ],
		];
	}

	/** @dataProvider images */
	public function test_links_survive_optimize_and_rollback( string $name, int $w, int $h ): void {
		$id     = $this->image( $name, $w, $h );
		$page   = $this->publish( $id );
		$before = get_post( $page )->post_content;
		$md5    = md5_file( get_attached_file( $id ) );

		$this->assertSame( 'success', $this->ff->queue()->process_item( $id, 'optimize' ) );
		$this->assertStringNotContainsString( '.jpg', get_post( $page )->post_content );
		$this->assertPageWorks( $page );

		$this->assertSame( 'success', $this->ff->queue()->process_item( $id, 'rollback' ) );
		if ( $w < 2560 ) { // Las escaladas vuelven con otro nombre de miniatura, pero enlazadas.
			$this->assertSame( $before, get_post( $page )->post_content );
		}
		$this->assertSame( $md5, md5_file( get_attached_file( $id ) ) );
		$this->assertPageWorks( $page );
	}

	public function test_avif_or_fallback_keeps_links(): void {
		$this->ff->settings()->update( [ 'conversion' => [ 'target_format' => 'avif' ] ] );
		$id   = $this->image( 'moderna.jpg' );
		$page = $this->publish( $id );
		$this->assertSame( 'success', $this->ff->queue()->process_item( $id, 'optimize' ) );
		$this->assertSame( ImageEngine::supports_format( 'avif' ) ? 'image/avif' : 'image/webp', get_post_mime_type( $id ) );
		$this->assertPageWorks( $page );
	}

	public function test_png_compressed_in_place_keeps_links(): void {
		$this->ff->settings()->update( [ 'conversion' => [ 'png_to_webp' => false ] ] );
		$id   = $this->image( 'plano.png' );
		$page = $this->publish( $id );
		$this->assertSame( 'success', $this->ff->queue()->process_item( $id, 'optimize' ) );
		$this->assertSame( 'image/png', get_post_mime_type( $id ) );
		$this->assertPageWorks( $page );
	}

	public function test_scaled_image_keeps_the_full_original(): void {
		$id = $this->image( 'grande.jpg', 3000, 2000 );
		$this->ff->queue()->process_item( $id, 'optimize' );
		$this->assertSame( 'grande.jpg', wp_get_attachment_metadata( $id )['original_image'] );
		$this->assertFileExists( wp_get_original_image_path( $id ) );
	}

	/** @group pro */
	public function test_similar_names_are_not_touched(): void {
		$table = $this->image( 'mesa.jpg' );
		$red   = $this->image( 'mesa-roja.jpg' );
		$page  = $this->publish( $table );
		$other = $this->publish( $red );
		$html  = get_post( $other )->post_content;

		$this->ff->settings()->update( [ 'ai' => [ 'semantic_rename' => true ] ] );
		$this->fake_ai( self::described() );
		$this->assertSame( 'success', $this->ff->queue()->process_item( $table, 'ai' ) );

		$this->assertSame( 'mueble-madera.jpg', wp_basename( get_attached_file( $table ) ) );
		$this->assertLinksWork( 3, get_post( $page )->post_content );
		$this->assertSame( $html, get_post( $other )->post_content );
	}

	public function test_sizes_from_a_previous_theme_are_kept(): void {
		add_image_size( 'tema-viejo', 500, 200, true );
		$id   = $this->image( 'banner.jpg' );
		$page = self::factory()->post->create( [ 'post_content' => '<img src="' . $this->url( $id, 'tema-viejo' ) . '">' ] );
		remove_image_size( 'tema-viejo' );
		$this->ff->queue()->process_item( $id, 'optimize' );
		$this->assertLinksWork( 1, get_post( $page )->post_content );
	}

	public function test_duplicated_attachments_follow_the_shared_file(): void {
		$id   = $this->image( 'comun.jpg' );
		$copy = self::factory()->post->create( [ 'post_type' => 'attachment', 'post_mime_type' => 'image/jpeg', 'post_status' => 'inherit' ] );
		update_post_meta( $copy, '_wp_attached_file', get_post_meta( $id, '_wp_attached_file', true ) );
		wp_update_attachment_metadata( $copy, wp_get_attachment_metadata( $id ) );

		$this->ff->queue()->process_item( $id, 'optimize' );
		$this->assertFileExists( get_attached_file( $copy ) );
		$this->assertSame( 'image/webp', get_post_mime_type( $copy ) );
		$this->ff->queue()->process_item( $id, 'rollback' );
		$this->assertFileExists( get_attached_file( $copy ) );
		$this->assertSame( 'image/jpeg', get_post_mime_type( $copy ) );
	}

	public function test_only_own_and_exact_urls_are_rewritten(): void {
		$map  = [ '2026/01/a.jpg' => '2026/01/a.webp' ];
		$base = content_url( 'uploads' );
		$path = wp_parse_url( $base, PHP_URL_PATH );
		$same = [
			"https://otro-sitio.com{$path}/2026/01/a.jpg",
			"{$base}/2026/01/a.jpg.bak",
			"{$base}/2026/01/a.jpg-copia",
			"{$base}/2026/01/xa.jpg",
			"{$base}/2025/01/a.jpg",
		];
		$changed = [
			"{$base}/2026/01/a.jpg",
			"{$path}/2026/01/a.jpg",
			"//www.example.org{$path}/2026/01/a.jpg?v=2",
			"Mira {$base}/2026/01/a.jpg.",
			str_replace( '/', '\\/', "{$base}/2026/01/a.jpg" ),
		];
		$post = self::factory()->post->create();
		global $wpdb;
		$wpdb->update( $wpdb->posts, [ 'post_content' => implode( "\n", array_merge( $same, $changed ) ) ], [ 'ID' => $post ] );
		DatabaseRewriter::replace_files( $map );

		$expected = array_merge( $same, array_map( static fn( $u ) => str_replace( 'a.jpg', 'a.webp', $u ), $changed ) );
		$this->assertSame( implode( "\n", $expected ), $wpdb->get_var( "SELECT post_content FROM {$wpdb->posts} WHERE ID = {$post}" ) );
	}

	public function test_serialized_objects_and_nested_data_survive(): void {
		$url    = content_url( 'uploads/2026/01/a.jpg' );
		$object = (object) [ 'src' => $url, 'nested' => serialize( [ 'x' => $url . ' "; s:3:"' ] ) ];
		$post   = self::factory()->post->create();
		add_post_meta( $post, 'galeria', [ 'o' => $object, 'n' => 5 ] );
		DatabaseRewriter::replace_files( [ '2026/01/a.jpg' => '2026/01/foto-más-larga.webp' ] );

		$value = get_post_meta( $post, 'galeria', true );
		$this->assertInstanceOf( \stdClass::class, $value['o'] );
		$this->assertStringEndsWith( 'foto-más-larga.webp', $value['o']->src );
		$this->assertStringContainsString( 'foto-más-larga.webp "; s:3:"', unserialize( $value['o']->nested )['x'] );
		$this->assertSame( 5, $value['n'] );
	}

	public function test_upgrade_repairs_links_broken_by_old_versions(): void {
		$id     = $this->image( 'vieja.jpg' );
		$page   = $this->publish( $id );
		$broken = get_post( $page )->post_content;
		$this->ff->queue()->process_item( $id, 'optimize' );
		// Estado que dejaba la 1.0.29: archivo principal enlazado, miniaturas no.
		global $wpdb;
		$wpdb->update( $wpdb->posts, [ 'post_content' => str_replace( 'vieja.jpg', 'vieja.webp', $broken ) ], [ 'ID' => $page ] );
		clean_post_cache( $page );

		update_option( 'fasterfy_db_version', '1.0.29' );
		Upgrader::maybe_upgrade();
		$this->assertNotFalse( wp_next_scheduled( Upgrader::REPAIR_HOOK ) );
		Upgrader::repair_links();
		$this->assertLinksWork( 3, get_post( $page )->post_content );
	}

	public function test_upgrade_repairs_links_of_other_images(): void {
		$short = $this->image( 'patio.jpg' );
		$long  = $this->image( 'patio-verde.jpg' );
		$html  = '';
		foreach ( [ 'full', 'medium' ] as $size ) {
			$html .= '<img src="' . $this->url( $short, $size ) . '"><img src="' . $this->url( $long, $size ) . '">';
		}
		$page = self::factory()->post->create( [ 'post_content' => $html ] );
		// Obliga a que el archivo nuevo se llame "patio-1.webp".
		file_put_contents( dirname( get_attached_file( $short ) ) . '/patio.webp', 'ocupado' );
		$this->ff->queue()->process_item( $short, 'optimize' );
		$this->ff->queue()->process_item( $long, 'optimize' );
		$this->assertSame( 'patio-1.webp', wp_basename( get_attached_file( $short ) ) );

		// Lo que escribía la 1.0.29 en ese caso.
		global $wpdb;
		$broken = str_replace( 'patio-1.jpg', 'patio-1-1.webp', str_replace( '/patio', '/patio-1', $html ) );
		$wpdb->update( $wpdb->posts, [ 'post_content' => $broken ], [ 'ID' => $page ] );
		clean_post_cache( $page );
		update_option( 'fasterfy_repair_cursor', 0 );
		Upgrader::repair_links();
		$this->assertLinksWork( 4, get_post( $page )->post_content );
	}

	/** Si se actualiza con la cola en marcha, el código 1.0.x ya cargado sigue funcionando. */
	public function test_old_code_can_still_replace_a_url_during_an_update(): void {
		$base = wp_get_upload_dir()['baseurl'];
		$post = self::factory()->post->create( [ 'post_content' => '<img src="' . $base . '/2026/01/mesa.jpg">' ] );

		\FasterFy\Support\DatabaseRewriter::replace_url( $base . '/2026/01/mesa.jpg', $base . '/2026/01/mesa.webp' );
		clean_post_cache( $post );

		$this->assertStringContainsString( '/2026/01/mesa.webp', get_post( $post )->post_content );
	}
}
