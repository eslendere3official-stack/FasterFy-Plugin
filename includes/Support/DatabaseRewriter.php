<?php
/**
 * Reescritura controlada de URLs en la base de datos cuando un activo
 * cambia de nombre o de formato.
 *
 * @package FasterFy
 */

declare( strict_types=1 );

namespace FasterFy\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Sustituye archivos concretos (nunca prefijos), de modo que cambiar
 * "mesa.jpg" no afecte a "mesa-roja.jpg". Reconoce URLs absolutas, sin
 * protocolo y relativas a la raíz, también dentro de JSON (constructores como
 * Elementor) y de datos serializados.
 */
final class DatabaseRewriter {

	/**
	 * Reemplaza archivos de uploads por otros en todo el contenido del sitio.
	 *
	 * @param array<string, string> $map Ruta antigua => nueva, relativas a uploads.
	 * @return int Número de campos modificados.
	 */
	public static function replace_files( array $map ): int {
		global $wpdb;

		$map = array_filter( $map, static fn( string $to, string $from ): bool => '' !== $from && '' !== $to && $from !== $to, ARRAY_FILTER_USE_BOTH );
		if ( ! $map ) {
			return 0;
		}

		$replacer = self::replacer( $map );
		$likes    = self::search_terms( array_keys( $map ) );
		$affected = 0;

		foreach ( self::targets() as $target ) {
			[ $table, $pk, $column, $where ] = $target;

			$conditions = [];
			foreach ( $likes as $like ) {
				$conditions[] = $wpdb->prepare( "{$column} LIKE %s", '%/' . $wpdb->esc_like( $like ) . '%' ); // phpcs:ignore
			}
			// Primero solo los ID: así no se cargan en memoria todos los contenidos a la vez.
			$ids = $wpdb->get_col( "SELECT {$pk} FROM {$table} WHERE ( " . implode( ' OR ', $conditions ) . ' )' . ( $where ? " AND {$where}" : '' ) ); // phpcs:ignore

			foreach ( $ids as $id ) {
				$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$pk} = %d", $id ), ARRAY_A ); // phpcs:ignore
				if ( ! $row ) {
					continue;
				}
				$updated = self::replace_value( (string) $row[ $column ], $replacer );
				if ( $updated === $row[ $column ] ) {
					continue;
				}
				$wpdb->update( $table, [ $column => $updated ], [ $pk => (int) $id ], [ '%s' ], [ '%d' ] ); // phpcs:ignore
				self::flush_cache( $table, $row );
				++$affected;
			}
		}

		if ( $affected ) {
			self::flush_builders();
			/**
			 * Se dispara tras reescribir enlaces a archivos de medios.
			 *
			 * @param array<string, string> $map Ruta antigua => nueva, relativas a uploads.
			 */
			do_action( 'fasterfy_files_replaced', $map );
		}

		return $affected;
	}

	/**
	 * Compatibilidad con la versión 1.0.x: si el plugin se actualiza mientras la
	 * cola trabaja, el código antiguo ya cargado llama a este método.
	 *
	 * @param string $from URL antigua.
	 * @param string $to   URL nueva.
	 * @return int Número de campos modificados.
	 */
	public static function replace_url( string $from, string $to ): int {
		$base = trailingslashit( (string) wp_get_upload_dir()['baseurl'] );
		if ( ! str_starts_with( $from, $base ) || ! str_starts_with( $to, $base ) ) {
			return 0;
		}
		return self::replace_files( [ substr( $from, strlen( $base ) ) => substr( $to, strlen( $base ) ) ] );
	}

	/**
	 * Columnas donde pueden aparecer URLs de medios.
	 *
	 * @return array<int, array{0:string,1:string,2:string,3:string}> Tabla, clave, columna y filtro SQL.
	 */
	private static function targets(): array {
		global $wpdb;

		// Los punteros propios de cada adjunto los gestiona la API de WordPress.
		$own_meta = "meta_key NOT IN ( '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes' ) AND meta_key NOT LIKE '\\_fasterfy\\_%'";
		$options  = "option_name <> 'cron' AND option_name NOT LIKE 'fasterfy\\_%' AND option_name NOT LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_site\\_transient\\_%'";

		return [
			[ $wpdb->posts, 'ID', 'post_content', '' ],
			[ $wpdb->posts, 'ID', 'post_excerpt', '' ],
			[ $wpdb->posts, 'ID', 'post_content_filtered', '' ],
			[ $wpdb->postmeta, 'meta_id', 'meta_value', $own_meta ],
			[ $wpdb->options, 'option_id', 'option_value', $options ],
			[ $wpdb->termmeta, 'meta_id', 'meta_value', '' ],
			[ $wpdb->term_taxonomy, 'term_taxonomy_id', 'description', '' ],
			[ $wpdb->usermeta, 'umeta_id', 'meta_value', '' ],
		];
	}

	/**
	 * Formas en que una ruta puede estar escrita: literal, codificada para URL
	 * (mayúsculas o minúsculas) y con escapes Unicode de JSON.
	 *
	 * @param string $path Ruta.
	 * @return string[]
	 */
	private static function encodings( string $path ): array {
		$url = implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
		return [
			$path,
			$url,
			(string) preg_replace_callback( '/%[0-9A-F]{2}/', static fn( array $m ): string => strtolower( $m[0] ), $url ),
			trim( (string) wp_json_encode( $path, JSON_UNESCAPED_SLASHES ), '"' ),
		];
	}

	/**
	 * Comienzos de nombre para localizar filas candidatas con LIKE.
	 *
	 * @param string[] $paths Rutas antiguas.
	 * @return string[]
	 */
	private static function search_terms( array $paths ): array {
		$names = array_map( 'wp_basename', $paths );
		usort( $names, static fn( string $a, string $b ): int => strlen( $a ) <=> strlen( $b ) );

		$stems = [];
		foreach ( $names as $name ) {
			$stem = (string) preg_replace( '/(-scaled|-\d+x\d+)?\.[^.]+$/', '', $name );
			foreach ( $stems as $known ) {
				if ( str_starts_with( $stem, $known ) ) {
					continue 2;
				}
			}
			$stems[] = $stem;
		}

		$terms = [];
		foreach ( $stems as $stem ) {
			$terms = array_merge( $terms, self::encodings( $stem ) );
		}
		return array_values( array_unique( $terms ) );
	}

	/**
	 * Construye la función que sustituye las URLs dentro de un texto.
	 *
	 * @param array<string, string> $map Ruta antigua => nueva.
	 * @return callable(string): string
	 */
	private static function replacer( array $map ): callable {
		$uploads = wp_upload_dir( null, false );
		$base    = (string) $uploads['baseurl'];
		$prefix  = trailingslashit( (string) wp_parse_url( $base, PHP_URL_PATH ) );
		$hosts   = self::own_hosts( $base );

		$lookup = [];
		foreach ( $map as $from => $to ) {
			$to_forms = self::encodings( $prefix . $to );
			foreach ( self::encodings( $prefix . $from ) as $i => $form ) {
				$lookup[ $form ] = $lookup[ $form ] ?? $to_forms[ $i ];
			}
		}

		// La barra puede venir escapada ("\/") una o más veces.
		$slash = '\\\\*/';
		$alts  = array_map(
			static fn( string $form ): string => str_replace( '/', $slash, preg_quote( $form, '~' ) ),
			array_map( 'strval', array_keys( $lookup ) )
		);
		$regex = '~(?:(?:https?:)?' . $slash . $slash . '([^/\\\\\s"\'<>?#]+)|(?<![\w.\-/\\\\]))'
			. '(' . implode( '|', $alts ) . ')(?![\w\-]|\.\w)~';

		return static function ( string $text ) use ( $regex, $lookup, $hosts ): string {
			$out = preg_replace_callback(
				$regex,
				static function ( array $m ) use ( $lookup, $hosts ): string {
					if ( '' !== $m[1] && ! in_array( strtolower( $m[1] ), $hosts, true ) ) {
						return $m[0]; // Imagen alojada en otro sitio.
					}
					preg_match( '~^\\\\*~', $m[2], $escape );
					$plain = (string) preg_replace( '~\\\\*/~', '/', $m[2] );
					$new   = str_replace( '/', $escape[0] . '/', $lookup[ $plain ] );
					return substr( $m[0], 0, -strlen( $m[2] ) ) . $new;
				},
				$text
			);
			return $out ?? $text;
		};
	}

	/**
	 * Dominios que sirven los medios de este sitio (con y sin "www").
	 *
	 * @param string $base_url URL base de uploads.
	 * @return string[]
	 */
	private static function own_hosts( string $base_url ): array {
		$hosts = [];
		foreach ( [ $base_url, home_url(), site_url() ] as $url ) {
			$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			$port = wp_parse_url( $url, PHP_URL_PORT );
			if ( '' === $host ) {
				continue;
			}
			$bare = (string) preg_replace( '/^www\./', '', $host );
			foreach ( [ $bare, 'www.' . $bare ] as $name ) {
				$hosts[] = $port ? $name . ':' . $port : $name;
			}
		}
		/**
		 * Permite añadir dominios propios (p. ej. un CDN) cuyas URLs guardadas
		 * también deben actualizarse.
		 *
		 * @param string[] $hosts Dominios en minúsculas.
		 */
		return (array) apply_filters( 'fasterfy_own_hosts', array_values( array_unique( $hosts ) ) );
	}

	/**
	 * Aplica el reemplazo a un valor, serializado o no.
	 *
	 * @param string   $value    Valor crudo.
	 * @param callable $replacer Función de reemplazo.
	 * @return string
	 */
	private static function replace_value( string $value, callable $replacer ): string {
		return is_serialized( $value ) ? self::replace_serialized( $value, $replacer ) : $replacer( $value );
	}

	/**
	 * Reemplaza dentro de datos serializados recalculando la longitud de cada
	 * cadena, sin deserializar: ni se instancian objetos ni se pierde su clase.
	 *
	 * @param string   $data     Datos serializados.
	 * @param callable $replacer Función de reemplazo.
	 * @return string El original si la estructura no es la esperada.
	 */
	private static function replace_serialized( string $data, callable $replacer ): string {
		$out = '';
		$pos = 0;
		while ( preg_match( '/(?<![A-Za-z0-9_])([sC]):(\d+):"/', $data, $m, PREG_OFFSET_CAPTURE, $pos ) ) {
			if ( 'C' === $m[1][0] ) {
				return $data; // Formato propio de una clase: no se puede recorrer.
			}
			$start  = $m[0][1] + strlen( $m[0][0] );
			$length = (int) $m[2][0];
			if ( '";' !== substr( $data, $start + $length, 2 ) ) {
				return $data;
			}
			$new  = self::replace_value( substr( $data, $start, $length ), $replacer );
			$out .= substr( $data, $pos, $m[0][1] - $pos ) . 's:' . strlen( $new ) . ':"' . $new . '";';
			$pos  = $start + $length + 2;
		}
		return $out . substr( $data, $pos );
	}

	/**
	 * Invalida la caché de objetos de la fila modificada.
	 *
	 * @param string               $table Tabla.
	 * @param array<string, mixed> $row   Fila.
	 * @return void
	 */
	private static function flush_cache( string $table, array $row ): void {
		global $wpdb;
		switch ( $table ) {
			case $wpdb->posts:
				clean_post_cache( (int) $row['ID'] );
				break;
			case $wpdb->postmeta:
				wp_cache_delete( (int) $row['post_id'], 'post_meta' );
				break;
			case $wpdb->options:
				wp_cache_delete( (string) $row['option_name'], 'options' );
				wp_cache_delete( 'alloptions', 'options' );
				break;
			case $wpdb->termmeta:
				wp_cache_delete( (int) $row['term_id'], 'term_meta' );
				break;
			case $wpdb->term_taxonomy:
				clean_term_cache( (int) $row['term_id'], (string) $row['taxonomy'] );
				break;
			case $wpdb->usermeta:
				wp_cache_delete( (int) $row['user_id'], 'user_meta' );
				break;
		}
	}

	/**
	 * Elementor guarda las imágenes de fondo en archivos CSS generados: hay que
	 * regenerarlos. Se hace una sola vez por petición, al terminar.
	 *
	 * @return void
	 */
	private static function flush_builders(): void {
		static $scheduled = false;
		if ( $scheduled || ! class_exists( '\Elementor\Plugin' ) ) {
			return;
		}
		$scheduled = true;
		add_action(
			'shutdown',
			static function (): void {
				$elementor = \Elementor\Plugin::$instance;
				if ( isset( $elementor->files_manager ) && method_exists( $elementor->files_manager, 'clear_cache' ) ) {
					$elementor->files_manager->clear_cache();
				}
			}
		);
	}
}
