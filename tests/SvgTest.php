<?php

namespace FasterFy\Tests;

final class SvgTest extends TestCase {

	private function clean( string $svg, string $expected = 'success' ): string {
		$file = wp_upload_dir()['path'] . '/dibujo.svg';
		wp_mkdir_p( dirname( $file ) );
		file_put_contents( $file, $svg );
		$id = $this->attach( $file, 'image/svg+xml' );
		$this->assertSame( $expected, $this->ff->queue()->process_item( $id, 'optimize' ) );
		$this->assertSame( 'success' === $expected ? 'optimized' : 'error', get_post_meta( $id, '_fasterfy_status', true ) );
		return (string) file_get_contents( $file );
	}

	public function test_illustrator_file_is_cleaned(): void {
		$out = $this->clean(
			'<?xml version="1.0"?><!-- x --><!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd" [ <!ENTITY ns_svg "http://www.w3.org/2000/svg"> ]>'
			. '<svg xmlns="&ns_svg;"><script>alert(1)</script><path d="M0 0h9" onclick="x()"/></svg>'
		);
		$this->assertStringContainsString( 'xmlns="http://www.w3.org/2000/svg"', $out );
		$this->assertStringContainsString( '<path', $out );
		$this->assertStringNotContainsString( 'script', $out );
		$this->assertStringNotContainsString( 'onclick', $out );
	}

	public function test_dangerous_links_are_removed(): void {
		$out = $this->clean(
			'<svg xmlns="http://www.w3.org/2000/svg" xmlns:x="http://www.w3.org/1999/xlink" xmlns:s="http://www.w3.org/2000/svg">'
			. '<s:script>alert(1)</s:script><a href="java&#10;script:alert(1)"><text>a</text></a><a x:href="javascript:alert(2)"><text>b</text></a>'
			. '<use href="data:image/svg+xml;base64,AAAA"/><use href="#icono"/><image href="data:image/png;base64,BBBB"/><a href="https://example.org/"><text>c</text></a></svg>'
		);
		foreach ( [ 'script', 'svg+xml;', 'alert' ] as $bad ) {
			$this->assertStringNotContainsString( $bad, $out );
		}
		foreach ( [ '#icono', 'image/png', 'https://example.org/' ] as $good ) {
			$this->assertStringContainsString( $good, $out );
		}
	}

	public function hostile(): array {
		return [
			'archivo local' => [ '<!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg"><text>&x;</text></svg>' ],
			'expansión'     => [ '<!DOCTYPE svg [<!ENTITY a "aaaa"><!ENTITY b "&a;&a;">]><svg xmlns="http://www.w3.org/2000/svg"><text>&b;</text></svg>' ],
			'no es svg'     => [ '<html xmlns="http://www.w3.org/1999/xhtml"><body/></html>' ],
		];
	}

	/** @dataProvider hostile */
	public function test_hostile_files_are_rejected( string $svg ): void {
		$this->assertStringNotContainsString( 'root:', $this->clean( $svg, 'fail' ) );
	}
}
