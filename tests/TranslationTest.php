<?php
/**
 * Inglés como idioma base y español completo, también fuera de España.
 *
 * @package FasterFy
 */

namespace FasterFy\Tests;

use FasterFy\Core;

class TranslationTest extends TestCase {

	/** Ruta de la traducción de un script del panel. */
	private function script_file( string $script = 'admin/js/fasterfy-admin.js' ): string {
		return FASTERFY_PATH . 'languages/fasterfy-es_ES-' . md5( $script ) . '.json';
	}

	/** Todo texto del panel tiene su versión en español. */
	public function test_every_panel_text_is_translated(): void {
		$count = 0;
		foreach ( glob( FASTERFY_PATH . 'admin/js/*.js' ) as $path ) {
			$json  = json_decode( (string) file_get_contents( $this->script_file( 'admin/js/' . basename( $path ) ) ), true );
			$texts = $json['locale_data']['messages'];

			preg_match_all( "/\b_[_n]\( '((?:[^'\\\\]|\\\\.)*)'/", (string) file_get_contents( $path ), $found );
			$count += count( $found[1] );

			foreach ( array_unique( $found[1] ) as $text ) {
				$text = stripslashes( $text );
				$this->assertNotEmpty( $texts[ $text ][0] ?? '', "Sin traducir al español: $text" );
				$this->assertSame(
					preg_match_all( '/%(\d+\$)?[sd]/', $text ),
					preg_match_all( '/%(\d+\$)?[sd]/', $texts[ $text ][0] ),
					"La traducción cambia los marcadores: $text"
				);
			}
		}
		$this->assertGreaterThan( 300, $count );
	}

	/** Todo texto de PHP tiene su versión en español. */
	public function test_every_php_text_is_translated(): void {
		$mo = new \MO();
		$this->assertTrue( $mo->import_from_file( FASTERFY_PATH . 'languages/fasterfy-es_ES.mo' ) );

		$files = new \RegexIterator( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( FASTERFY_PATH . 'includes' ) ), '/\.php$/' );
		$count = 0;
		foreach ( $files as $file ) {
			preg_match_all( "/(?:__|esc_html__|esc_attr__)\(\s*'((?:[^'\\\\]|\\\\.)*)',\s*'fasterfy'/", (string) file_get_contents( $file->getPathname() ), $found );
			foreach ( $found[1] as $text ) {
				$text = stripslashes( $text );
				$this->assertArrayHasKey( $text, $mo->entries, "Sin traducir al español: $text" );
				++$count;
			}
		}
		$this->assertGreaterThan( 50, $count );
	}

	/** En Colombia, México o Argentina también se ve en español. */
	public function test_other_spanish_locales_use_the_spanish_translation(): void {
		$core = Core::instance();
		$dir  = FASTERFY_PATH . 'languages/';
		$this->assertSame( $dir . 'fasterfy-es_ES.mo', $core->spanish_fallback( $dir . 'fasterfy-es_CO.mo', 'fasterfy' ) );
		$this->assertSame( $dir . 'fasterfy-fr_FR.mo', $core->spanish_fallback( $dir . 'fasterfy-fr_FR.mo', 'fasterfy' ) );
		$this->assertSame( $dir . 'otro-es_CO.mo', $core->spanish_fallback( $dir . 'otro-es_CO.mo', 'otro' ) );

		$colombian = str_replace( 'es_ES', 'es_CO', $this->script_file() );
		$this->assertSame( $this->script_file(), $core->spanish_script_fallback( $colombian, 'fasterfy-admin', 'fasterfy' ) );
	}

	/** Un sitio nuevo genera los textos de las imágenes en su propio idioma. */
	public function test_texts_are_written_in_the_site_language_by_default(): void {
		$locale = static fn() => 'fr_FR';
		add_filter( 'locale', $locale );
		$defaults = \FasterFy\Settings::defaults();
		remove_filter( 'locale', $locale );
		$this->assertSame( 'fr', $defaults['ai']['language'] );
	}
}
