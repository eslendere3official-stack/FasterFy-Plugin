<?php
/**
 * Motor de imagen de bajo nivel: detección de capacidades, conversión
 * de formatos (WebP/AVIF) y compresión/cuantización, usando Imagick
 * cuando está disponible y GD como respaldo.
 *
 * @package FasterFy
 */

declare( strict_types=1 );

namespace FasterFy\Processors;

defined( 'ABSPATH' ) || exit;

/**
 * Abstrae las operaciones de codificación de imágenes.
 */
final class ImageEngine {

	/**
	 * Cache de capacidades detectadas.
	 *
	 * @var array<string, bool>|null
	 */
	private static ?array $caps = null;

	/**
	 * Detecta las capacidades del entorno (motores y formatos).
	 *
	 * @return array<string, bool>
	 */
	public static function capabilities(): array {
		if ( null !== self::$caps ) {
			return self::$caps;
		}

		$caps = [
			'imagick'      => false,
			'gd'           => false,
			'webp'         => false,
			'avif'         => false,
			'png_quantize' => false,
		];

		if ( extension_loaded( 'imagick' ) && class_exists( '\Imagick' ) ) {
			$caps['imagick'] = true;
			try {
				$formats = array_map( 'strtoupper', \Imagick::queryFormats() );
				$caps['webp'] = $caps['webp'] || in_array( 'WEBP', $formats, true );
				$caps['avif'] = $caps['avif'] || in_array( 'AVIF', $formats, true );
				// Imagick puede cuantizar color de forma nativa.
				$caps['png_quantize'] = true;
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}

		if ( extension_loaded( 'gd' ) && function_exists( 'gd_info' ) ) {
			$caps['gd'] = true;
			$info       = gd_info();
			$caps['webp'] = $caps['webp'] || ! empty( $info['WebP Support'] );
			$caps['avif'] = $caps['avif'] || ! empty( $info['AVIF Support'] );
			// GD permite reducir a paleta (cuantización aproximada).
			$caps['png_quantize'] = $caps['png_quantize'] || function_exists( 'imagetruecolortopalette' );
		}

		// No basta con poder crear el archivo: WordPress también tiene que saber
		// generar sus miniaturas (AVIF, por ejemplo, requiere WordPress 6.5).
		foreach ( [ 'webp', 'avif' ] as $format ) {
			$caps[ $format ] = $caps[ $format ] && wp_image_editor_supports( [ 'mime_type' => 'image/' . $format ] );
		}

		self::$caps = $caps;

		// Muchos servidores anuncian AVIF y solo saben leerlo (al escribir dejan un
		// archivo vacío, sin error). La única comprobación fiable es convertir algo.
		foreach ( [ 'webp', 'avif' ] as $format ) {
			self::$caps[ $format ] = $caps[ $format ] && self::can_encode( $format );
		}
		$caps = self::$caps;
		return $caps;
	}

	/**
	 * Convierte una imagen mínima para saber si el servidor puede con el formato.
	 *
	 * @param string $format 'webp' o 'avif'.
	 * @return bool
	 */
	private static function can_encode( string $format ): bool {
		$base = trailingslashit( get_temp_dir() ) . 'fasterfy-probe-' . wp_generate_password( 8, false );
		$png  = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
		file_put_contents( $base . '.png', base64_decode( $png ) ); // phpcs:ignore
		$ok = ( new self() )->convert( $base . '.png', $base . '.' . $format, $format, 50 );
		@unlink( $base . '.png' ); // phpcs:ignore
		@unlink( $base . '.' . $format ); // phpcs:ignore
		return $ok;
	}

	/**
	 * Indica si el archivo generado existe y no está vacío.
	 *
	 * @param string $file Ruta.
	 * @return bool
	 */
	private static function is_written( string $file ): bool {
		clearstatcache( true, $file );
		return is_file( $file ) && filesize( $file ) > 0;
	}

	/**
	 * Indica si un formato objetivo es soportado por el entorno.
	 *
	 * @param string $format 'webp' o 'avif'.
	 * @return bool
	 */
	public static function supports_format( string $format ): bool {
		$caps = self::capabilities();
		return ! empty( $caps[ $format ] );
	}

	/**
	 * Convierte una imagen a WebP/AVIF.
	 *
	 * @param string $source      Ruta del archivo origen.
	 * @param string $destination Ruta del archivo destino.
	 * @param string $format      'webp' o 'avif'.
	 * @param int    $quality     Calidad 1-100.
	 * @param int    $max_width   Ancho máximo (0 = sin límite).
	 * @param bool   $strip_meta  Eliminar metadatos.
	 * @return bool
	 */
	public function convert( string $source, string $destination, string $format, int $quality, int $max_width = 0, bool $strip_meta = true ): bool {
		$caps = self::capabilities();

		if ( $caps['imagick'] ) {
			$ok = $this->convert_imagick( $source, $destination, $format, $quality, $max_width, $strip_meta );
			if ( $ok ) {
				return true;
			}
		}

		if ( $caps['gd'] ) {
			return $this->convert_gd( $source, $destination, $format, $quality, $max_width );
		}

		return false;
	}

	/**
	 * Comprime un PNG (lossless o lossy mediante cuantización de color),
	 * conservando el canal alfa.
	 *
	 * @param string $source      Ruta origen.
	 * @param string $destination Ruta destino.
	 * @param string $strategy    'lossless' o 'lossy'.
	 * @param int    $max_colors  Colores objetivo (lossy).
	 * @param int    $max_width   Ancho máximo (0 = sin límite).
	 * @return bool
	 */
	public function compress_png( string $source, string $destination, string $strategy = 'lossy', int $max_colors = 256, int $max_width = 0 ): bool {
		$caps = self::capabilities();

		if ( $caps['imagick'] ) {
			$ok = $this->compress_png_imagick( $source, $destination, $strategy, $max_colors, $max_width );
			if ( $ok ) {
				return true;
			}
		}

		if ( $caps['gd'] ) {
			return $this->compress_png_gd( $source, $destination, $strategy, $max_colors, $max_width );
		}

		return false;
	}

	/* ----------------------------------------------------------------
	 * Imagick
	 * ---------------------------------------------------------------- */

	/**
	 * Conversión mediante Imagick.
	 */
	private function convert_imagick( string $source, string $destination, string $format, int $quality, int $max_width, bool $strip_meta ): bool {
		try {
			$img = new \Imagick( $source );

			// Aplanar GIF/animaciones tomando el primer frame coherente.
			if ( $img->getNumberImages() > 1 ) {
				$img = $img->coalesceImages();
			}

			// Aplica la rotación indicada por la cámara: al quitar el EXIF se perdería.
			$this->imagick_orient( $img );

			if ( $strip_meta ) {
				$profiles = $img->getImageProfiles( 'icc', true );
				$img->stripImage();
				// Reinyecta perfil ICC para conservar fidelidad de color.
				if ( ! empty( $profiles['icc'] ) ) {
					$img->profileImage( 'icc', $profiles['icc'] );
				}
			}

			$this->maybe_resize_imagick( $img, $max_width );

			$img->setImageFormat( $format );
			$img->setImageCompressionQuality( $quality );

			if ( 'webp' === $format ) {
				$img->setOption( 'webp:method', '6' );
				$img->setOption( 'webp:low-memory', 'true' );
			} elseif ( 'avif' === $format ) {
				$img->setOption( 'heic:speed', '4' );
			}

			$written = $img->writeImage( $destination );
			$img->clear();
			$img->destroy();
			return (bool) $written && self::is_written( $destination );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Compresión PNG mediante Imagick.
	 */
	private function compress_png_imagick( string $source, string $destination, string $strategy, int $max_colors, int $max_width ): bool {
		try {
			$img = new \Imagick( $source );
			$img->setImageFormat( 'png' );

			$this->maybe_resize_imagick( $img, $max_width );

			if ( 'lossy' === $strategy ) {
				$colors = max( 2, min( 256, $max_colors ) );
				// Cuantización conservando transparencia.
				$img->quantizeImage( $colors, \Imagick::COLORSPACE_SRGB, 0, false, false );
				$img->setImageType( \Imagick::IMGTYPE_PALETTEMATTE );
			}

			// Compresión PNG máxima sin pérdida del canal alfa.
			$img->setImageCompression( \Imagick::COMPRESSION_ZIP );
			$img->setImageCompressionQuality( 95 ); // PNG: nivel/filtro, no pérdida real.
			$img->setOption( 'png:compression-level', '9' );

			$written = $img->writeImage( $destination );
			$img->clear();
			$img->destroy();
			return (bool) $written && self::is_written( $destination );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Aplica la rotación EXIF con Imagick.
	 *
	 * @param \Imagick $img Imagen.
	 * @return void
	 */
	private function imagick_orient( \Imagick $img ): void {
		$orientation = $img->getImageOrientation();
		$angles      = [ 3 => 180, 4 => 180, 5 => 90, 6 => 90, 7 => 270, 8 => 270 ];
		if ( isset( $angles[ $orientation ] ) ) {
			$img->rotateImage( 'none', $angles[ $orientation ] );
		}
		if ( in_array( $orientation, [ 2, 4, 5, 7 ], true ) ) {
			$img->flopImage();
		}
		$img->setImageOrientation( \Imagick::ORIENTATION_TOPLEFT );
	}

	/**
	 * Redimensiona con Imagick si excede el ancho máximo.
	 */
	private function maybe_resize_imagick( \Imagick $img, int $max_width ): void {
		if ( $max_width <= 0 ) {
			return;
		}
		$w = $img->getImageWidth();
		if ( $w > $max_width ) {
			$img->resizeImage( $max_width, 0, \Imagick::FILTER_LANCZOS, 1 );
		}
	}

	/* ----------------------------------------------------------------
	 * GD (respaldo)
	 * ---------------------------------------------------------------- */

	/**
	 * Conversión mediante GD.
	 */
	private function convert_gd( string $source, string $destination, string $format, int $quality, int $max_width ): bool {
		$img = $this->gd_load( $source );
		if ( ! $img ) {
			return false;
		}

		$img = $this->gd_orient( $img, $source );
		$img = $this->gd_maybe_resize( $img, $max_width );

		// WebP y AVIF no admiten imágenes de paleta (PNG de 8 bits).
		if ( ! imageistruecolor( $img ) ) {
			imagepalettetotruecolor( $img );
		}

		imagealphablending( $img, false );
		imagesavealpha( $img, true );

		$ok = false;
		if ( 'webp' === $format && function_exists( 'imagewebp' ) ) {
			$ok = imagewebp( $img, $destination, $quality );
		} elseif ( 'avif' === $format && function_exists( 'imageavif' ) ) {
			$ok = imageavif( $img, $destination, $quality );
		}

		imagedestroy( $img );
		return $ok && self::is_written( $destination );
	}

	/**
	 * Compresión PNG mediante GD.
	 */
	private function compress_png_gd( string $source, string $destination, string $strategy, int $max_colors, int $max_width ): bool {
		if ( ! function_exists( 'imagecreatefrompng' ) ) {
			return false;
		}
		$img = $this->gd_load( $source );
		if ( ! $img ) {
			return false;
		}

		$img = $this->gd_maybe_resize( $img, $max_width );

		imagealphablending( $img, false );
		imagesavealpha( $img, true );

		if ( 'lossy' === $strategy && function_exists( 'imagetruecolortopalette' ) ) {
			$colors = max( 2, min( 256, $max_colors ) );
			imagetruecolortopalette( $img, true, $colors );
		}

		// Nivel de compresión PNG máximo (0-9).
		$ok = imagepng( $img, $destination, 9 );
		imagedestroy( $img );
		return $ok && self::is_written( $destination );
	}

	/**
	 * Genera una copia JPEG de cualquier imagen (incluido AVIF/WebP),
	 * aplanando la transparencia sobre gris (sobre blanco
	 * desaparecería un logotipo blanco) y redimensionando. Pensado
	 * para preparar imágenes para modelos de visión que no leen AVIF.
	 *
	 * @param string $source      Ruta origen.
	 * @param string $destination Ruta destino (.jpg).
	 * @param int    $max_width   Ancho máximo.
	 * @param int    $quality     Calidad JPEG.
	 * @return bool
	 */
	public function to_jpeg( string $source, string $destination, int $max_width = 1280, int $quality = 85 ): bool {
		$caps = self::capabilities();

		if ( $caps['imagick'] ) {
			try {
				$img = new \Imagick( $source );
				if ( $img->getNumberImages() > 1 ) {
					$img = $img->coalesceImages();
				}
				$img->setImageBackgroundColor( '#808080' );
				if ( method_exists( $img, 'mergeImageLayers' ) ) {
					$img = $img->mergeImageLayers( \Imagick::LAYERMETHOD_FLATTEN );
				} else {
					$img->flattenImages();
				}
				if ( $max_width > 0 && $img->getImageWidth() > $max_width ) {
					$img->resizeImage( $max_width, 0, \Imagick::FILTER_LANCZOS, 1 );
				}
				$img->setImageFormat( 'jpeg' );
				$img->setImageCompressionQuality( $quality );
				$written = $img->writeImage( $destination );
				$img->clear();
				$img->destroy();
				if ( $written && self::is_written( $destination ) ) {
					return true;
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}

		if ( $caps['gd'] ) {
			$img = $this->gd_load( $source );
			if ( ! $img ) {
				return false;
			}
			$img = $this->gd_maybe_resize( $img, $max_width );
			$w   = imagesx( $img );
			$h   = imagesy( $img );
			// Aplana sobre fondo gris (JPEG no tiene alfa).
			$canvas = imagecreatetruecolor( $w, $h );
			$gray   = imagecolorallocate( $canvas, 128, 128, 128 );
			imagefilledrectangle( $canvas, 0, 0, $w, $h, $gray );
			imagecopy( $canvas, $img, 0, 0, 0, 0, $w, $h );
			$ok = function_exists( 'imagejpeg' ) ? imagejpeg( $canvas, $destination, $quality ) : false;
			imagedestroy( $img );
			imagedestroy( $canvas );
			return $ok && self::is_written( $destination );
		}

		return false;
	}

	/**
	 * Carga una imagen con GD según su tipo.
	 *
	 * @param string $source Ruta.
	 * @return \GdImage|false
	 */
	private function gd_load( string $source ) {
		$info = @getimagesize( $source ); // phpcs:ignore
		if ( ! $info || ! $this->fits_in_memory( (int) $info[0], (int) $info[1] ) ) {
			return false;
		}
		switch ( $info[2] ) {
			case IMAGETYPE_JPEG:
				return function_exists( 'imagecreatefromjpeg' ) ? @imagecreatefromjpeg( $source ) : false; // phpcs:ignore
			case IMAGETYPE_PNG:
				return function_exists( 'imagecreatefrompng' ) ? @imagecreatefrompng( $source ) : false; // phpcs:ignore
			case IMAGETYPE_GIF:
				return function_exists( 'imagecreatefromgif' ) ? @imagecreatefromgif( $source ) : false; // phpcs:ignore
			case IMAGETYPE_WEBP:
				return function_exists( 'imagecreatefromwebp' ) ? @imagecreatefromwebp( $source ) : false; // phpcs:ignore
			case ( defined( 'IMAGETYPE_AVIF' ) ? IMAGETYPE_AVIF : -999 ):
				return function_exists( 'imagecreatefromavif' ) ? @imagecreatefromavif( $source ) : false; // phpcs:ignore
			default:
				return false;
		}
	}

	/**
	 * GD descomprime la imagen en la memoria de PHP; quedarse sin ella es un
	 * error fatal que no se puede capturar, así que se comprueba antes.
	 *
	 * @param int $width  Ancho.
	 * @param int $height Alto.
	 * @return bool
	 */
	private function fits_in_memory( int $width, int $height ): bool {
		wp_raise_memory_limit( 'image' );
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		if ( $limit <= 0 ) {
			return true;
		}
		// ~5 bytes por píxel, por dos copias (original y resultado).
		return ( $width * $height * 10 ) < ( $limit - memory_get_usage( true ) );
	}

	/**
	 * Aplica la rotación EXIF de un JPEG.
	 *
	 * @param \GdImage $img    Recurso.
	 * @param string   $source Ruta origen.
	 * @return \GdImage
	 */
	private function gd_orient( $img, string $source ) {
		if ( ! function_exists( 'exif_read_data' ) || ! function_exists( 'exif_imagetype' ) || IMAGETYPE_JPEG !== @exif_imagetype( $source ) ) { // phpcs:ignore
			return $img;
		}
		$exif        = @exif_read_data( $source ); // phpcs:ignore
		$orientation = (int) ( $exif['Orientation'] ?? 1 );
		$angles      = [ 3 => 180, 4 => 180, 5 => 270, 6 => 270, 7 => 90, 8 => 90 ];
		if ( isset( $angles[ $orientation ] ) ) {
			$rotated = imagerotate( $img, $angles[ $orientation ], 0 );
			if ( $rotated ) {
				$img = $rotated;
			}
		}
		if ( in_array( $orientation, [ 2, 4, 5, 7 ], true ) ) {
			imageflip( $img, IMG_FLIP_HORIZONTAL );
		}
		return $img;
	}

	/**
	 * Redimensiona un recurso GD si excede el ancho máximo.
	 *
	 * @param \GdImage $img       Recurso.
	 * @param int      $max_width Ancho máximo.
	 * @return \GdImage
	 */
	private function gd_maybe_resize( $img, int $max_width ) {
		if ( $max_width <= 0 ) {
			return $img;
		}
		$w = imagesx( $img );
		$h = imagesy( $img );
		if ( $w <= $max_width ) {
			return $img;
		}
		$new_w  = $max_width;
		$new_h  = (int) round( $h * ( $max_width / $w ) );
		$resized = imagecreatetruecolor( $new_w, $new_h );
		imagealphablending( $resized, false );
		imagesavealpha( $resized, true );
		imagecopyresampled( $resized, $img, 0, 0, 0, 0, $new_w, $new_h, $w, $h );
		imagedestroy( $img );
		return $resized;
	}
}
