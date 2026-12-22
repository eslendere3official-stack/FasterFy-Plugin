<?php

namespace FasterFy\Tests;

use FasterFy\AI\VisionResult;

final class TextTest extends TestCase {

	private function texts( int $id ): array {
		$post = get_post( $id );
		return [ $post->post_title, $post->post_content, $post->post_excerpt, get_post_meta( $id, '_wp_attachment_image_alt', true ) ];
	}

	public function modes(): array {
		return [ [ 'ai' ], [ 'both' ] ];
	}

	/** @dataProvider modes */
	public function test_rollback_restores_texts( string $mode ): void {
		$id     = $this->image( 'texto.jpg', 400, 300 );
		$before = $this->texts( $id );
		$this->fake_ai( self::described() );
		$this->assertSame( 'success', $this->ff->queue()->process_item( $id, $mode ) );
		$this->assertSame( [ 'Título IA', 'Descripción IA', 'Alt IA', 'Alt IA' ], $this->texts( $id ) );
		$this->assertTrue( $this->ff->backup()->can_rollback( $id ) );

		// Regenerar no debe hacer olvidar el texto del usuario.
		$this->fake_ai( VisionResult::ok( [ 'alt' => 'Otro "alt" \\ raro', 'title' => 'Otro', 'description' => 'Otra' ] ) );
		$this->ff->queue()->describe_item( $id );
		$this->assertSame( 'Otro "alt" \\ raro', get_post_meta( $id, '_wp_attachment_image_alt', true ) );

		$this->assertSame( 'success', $this->ff->queue()->process_item( $id, 'rollback' ) );
		$this->assertSame( $before, $this->texts( $id ) );
	}

	public function test_rollback_keeps_later_user_edits(): void {
		$id = $this->image( 'editada.jpg', 400, 300 );
		$this->fake_ai( self::described() );
		$this->ff->queue()->process_item( $id, 'both' );
		wp_update_post( [ 'ID' => $id, 'post_title' => 'Mi título' ] );
		$this->ff->queue()->process_item( $id, 'rollback' );
		$this->assertSame( [ 'Mi título', 'Descripción original', '', '' ], $this->texts( $id ) );
	}

	public function test_api_reports_failures(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$id = $this->image( 'api.jpg', 400, 300 );
		$this->fake_ai( VisionResult::fail( 'Modelo inexistente' ) );
		$request = new \WP_REST_Request( 'POST', '/fasterfy/v1/ai/item' );
		$request->set_param( 'id', $id );
		$response = rest_do_request( $request );
		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'Modelo inexistente', $response->get_data()['message'] );

		wp_set_current_user( 0 );
		$this->assertSame( 401, rest_do_request( $request )->get_status() );
	}
}
