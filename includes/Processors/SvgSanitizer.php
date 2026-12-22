<?php
/**
 * Procesador SVG: NO aplica compresión de mapa de bits. Sanitiza el XML
 * eliminando metadatos de software de diseño, comentarios y vectores de
 * ataque (scripts, eventos, hrefs peligrosos).
 *
 * @package FasterFy
 */

declare( strict_types=1 );

namespace FasterFy\Processors;

use FasterFy\Processors\Contracts\Processor;

defined( 'ABSPATH' ) || exit;

/**
 * Limpia y minimiza SVG de forma segura.
 */
final class SvgSanitizer implements Processor {

	/**
	 * Elementos peligrosos que se eliminan por completo.
	 *
	 * @var string[]
	 */
	private const FORBIDDEN_TAGS = [
		'script', 'foreignObject', 'iframe', 'embed', 'object',
		'audio', 'video', 'animate', 'set', 'handler',
	];

	/**
	 * Etiquetas de metadatos de software de diseño a remover.
	 *
	 * @var string[]
	 */
	private const METADATA_TAGS = [ 'metadata', 'sodipodi:namedview', 'inkscape:perspective' ];

	/**
	 * {@inheritDoc}
	 */
	public function supports( string $mime ): bool {
		return in_array( $mime, [ 'image/svg+xml', 'image/svg' ], true );
	}

	/**
	 * {@inheritDoc}
	 */
	public function process( string $file, array $options = [] ): ProcessResult {
		if ( ! is_readable( $file ) ) {
			return ProcessResult::fail( __( 'The SVG file cannot be read.', 'fasterfy' ) );
		}

		$conversion = $options['conversion'] ?? [];
		if ( empty( $conversion['sanitize_svg'] ) ) {
			return ProcessResult::skip( __( 'SVG sanitizing is turned off.', 'fasterfy' ) );
		}

		$original = (string) file_get_contents( $file ); // phpcs:ignore
		if ( '' === trim( $original ) ) {
			return ProcessResult::fail( __( 'The SVG is empty or damaged.', 'fasterfy' ) );
		}

		$original_size = strlen( $original );
		$clean         = $this->sanitize( $original );

		if ( '' === $clean ) {
			return ProcessResult::fail( __( 'The SVG could not be sanitized (invalid XML).', 'fasterfy' ) );
		}

		$temp = trailingslashit( dirname( $file ) ) . pathinfo( $file, PATHINFO_FILENAME ) . '.fasterfy-tmp.svg';
		if ( false === file_put_contents( $temp, $clean ) ) { // phpcs:ignore
			return ProcessResult::fail( __( 'The sanitized SVG could not be written.', 'fasterfy' ) );
		}

		$output_size = strlen( $clean );

		return ProcessResult::ok(
			[
				'original_path'  => $file,
				'output_path'    => $temp,
				'source_mime'    => 'image/svg+xml',
				'output_mime'    => 'image/svg+xml',
				'original_size'  => $original_size,
				'output_size'    => $output_size,
				'format_changed' => false,
				'meta'           => [ 'mode' => 'sanitize' ],
			]
		);
	}

	/**
	 * Sanea el contenido SVG eliminando metadatos y vectores de ataque.
	 *
	 * @param string $svg Contenido XML.
	 * @return string SVG limpio, o cadena vacía si es inválido.
	 */
	private function sanitize( string $svg ): string {
		// Elimina comentarios y la declaración de DOCTYPE (previene XXE).
		$svg = $this->strip_doctype( preg_replace( '/<!--.*?-->/s', '', $svg ) ?? '' );
		if ( '' === $svg ) {
			return '';
		}

		$prev = libxml_use_internal_errors( true );
		$prev_entity_loader = null;
		if ( function_exists( 'libxml_disable_entity_loader' ) && PHP_VERSION_ID < 80000 ) {
			$prev_entity_loader = libxml_disable_entity_loader( true ); // phpcs:ignore
		}

		$dom                     = new \DOMDocument();
		$dom->preserveWhiteSpace = false;
		$dom->formatOutput       = false;

		$loaded = $dom->loadXML( $svg, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );

		if ( ! $loaded || ! $dom->documentElement || 'svg' !== $dom->documentElement->localName ) {
			libxml_clear_errors();
			libxml_use_internal_errors( $prev );
			return '';
		}

		$this->strip_nodes( $dom );
		$this->strip_attributes( $dom );

		$output = (string) $dom->saveXML( $dom->documentElement );

		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		if ( null !== $prev_entity_loader && function_exists( 'libxml_disable_entity_loader' ) ) {
			libxml_disable_entity_loader( $prev_entity_loader ); // phpcs:ignore
		}

		// Cabecera XML mínima.
		return '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . trim( $output );
	}

	/**
	 * Quita el DOCTYPE. Illustrator declara en él entidades para los espacios de
	 * nombres (&ns_svg;), así que las literales se sustituyen antes por su valor.
	 * Las externas o anidadas no: el XML quedará inválido y se rechazará.
	 *
	 * @param string $svg Contenido XML.
	 * @return string Cadena vacía si no se puede tratar.
	 */
	private function strip_doctype( string $svg ): string {
		$pattern = '/<!DOCTYPE[^>\[]*(?:\[((?:[^\]"\']++|"[^"]*+"|\'[^\']*+\')*+)\])?\s*>/i';
		if ( ! preg_match( $pattern, $svg, $m ) ) {
			return PREG_NO_ERROR === preg_last_error() ? $svg : '';
		}
		$svg = (string) preg_replace( $pattern, '', $svg, 1 );

		if ( ! empty( $m[1] ) && preg_match_all( '/<!ENTITY\s+([\w.\-]+)\s+(?:"([^"&%<]{0,300})"|\'([^\'&%<]{0,300})\')\s*>/', $m[1], $found, PREG_SET_ORDER ) ) {
			$entities = [];
			foreach ( array_slice( $found, 0, 50 ) as $entity ) {
				$entities[ '&' . $entity[1] . ';' ] = esc_attr( $entity[2] . ( $entity[3] ?? '' ) );
			}
			$svg = strtr( $svg, $entities );
		}
		return $svg;
	}

	/**
	 * Elimina nodos prohibidos y de metadatos.
	 *
	 * @param \DOMDocument $dom Documento.
	 * @return void
	 */
	private function strip_nodes( \DOMDocument $dom ): void {
		$remove = array_merge( self::FORBIDDEN_TAGS, self::METADATA_TAGS );
		foreach ( $remove as $tag ) {
			$nodes = $dom->getElementsByTagName( $this->local_name( $tag ) );
			// Iteramos en reversa porque la lista es viva.
			for ( $i = $nodes->length - 1; $i >= 0; $i-- ) {
				$node = $nodes->item( $i );
				if ( $node && $node->parentNode ) {
					$node->parentNode->removeChild( $node );
				}
			}
		}
	}

	/**
	 * Elimina atributos peligrosos (eventos on*, hrefs javascript:, etc.).
	 *
	 * @param \DOMDocument $dom Documento.
	 * @return void
	 */
	private function strip_attributes( \DOMDocument $dom ): void {
		$xpath = new \DOMXPath( $dom );
		$nodes = $xpath->query( '//*' );
		if ( ! $nodes ) {
			return;
		}

		foreach ( $nodes as $node ) {
			if ( ! $node instanceof \DOMElement || ! $node->hasAttributes() ) {
				continue;
			}
			$to_remove = [];
			foreach ( iterator_to_array( $node->attributes ) as $attr ) {
				$name  = strtolower( $attr->nodeName );
				$local = strtolower( $attr->localName );
				// Los navegadores ignoran espacios y controles dentro del esquema.
				$value = strtolower( (string) preg_replace( '/[\x00-\x20]+/', '', (string) $attr->nodeValue ) );

				// Manejadores de eventos (onclick, onload...).
				if ( str_starts_with( $local, 'on' ) ) {
					$to_remove[] = $attr->nodeName;
					continue;
				}
				// En enlaces solo se admiten rutas, http(s), mailto/tel e imágenes incrustadas.
				if ( in_array( $local, [ 'href', 'src' ], true )
					&& preg_match( '/^[a-z][a-z0-9+.\-]*:/', $value )
					&& ! preg_match( '#^(https?:|mailto:|tel:|data:image/(png|jpe?g|gif|webp|avif)[;,])#', $value ) ) {
					$to_remove[] = $attr->nodeName;
					continue;
				}
				// Atributos de software de diseño.
				if ( str_starts_with( $name, 'sodipodi:' ) || str_starts_with( $name, 'inkscape:' ) ) {
					$to_remove[] = $attr->nodeName;
				}
			}
			foreach ( $to_remove as $attr_name ) {
				$node->removeAttribute( $attr_name );
			}
		}
	}

	/**
	 * Devuelve el nombre local de una etiqueta (sin prefijo de namespace).
	 *
	 * @param string $tag Etiqueta.
	 * @return string
	 */
	private function local_name( string $tag ): string {
		$pos = strpos( $tag, ':' );
		return false === $pos ? $tag : substr( $tag, $pos + 1 );
	}
}
