<?php
/**
 * Textos con IA para toda la biblioteca y para cada imagen nueva.
 *
 * @package FasterFy
 */

declare( strict_types=1 );

namespace FasterFy\Pro;

use FasterFy\Contracts\Bootable;
use FasterFy\Core;
use FasterFy\Media\MediaScanner;
use FasterFy\Queue\Contracts\QueueJob;

defined( 'ABSPATH' ) || exit;

/**
 * Añade a la cola los trabajos «ai» (solo textos) y «both» (optimizar y textos).
 */
final class LibraryTexts implements Bootable {

	/**
	 * Núcleo.
	 *
	 * @var Core
	 */
	private Core $core;

	/**
	 * Constructor.
	 *
	 * @param Core $core Núcleo.
	 */
	public function __construct( Core $core ) {
		$this->core = $core;
	}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		$this->core->queue()->add_job( 'ai', self::job( $this->core->scanner(), false ) );
		$this->core->queue()->add_job( 'both', self::job( $this->core->scanner(), true ) );
		add_filter( 'fasterfy_upload_mode', [ $this, 'upload_mode' ] );
	}

	/**
	 * Suma los textos al tratamiento de las imágenes recién subidas.
	 *
	 * @param string $mode Modo previsto: 'optimize' o vacío.
	 * @return string
	 */
	public function upload_mode( $mode ): string {
		if ( ! $this->core->settings()->get( 'automation.ai_on_upload', false ) || ! $this->core->ai()->is_enabled() ) {
			return (string) $mode;
		}
		return 'optimize' === $mode ? 'both' : 'ai';
	}

	/**
	 * Trabajo masivo de textos.
	 *
	 * @param MediaScanner $scanner  Escáner.
	 * @param bool         $optimize Incluir también las imágenes sin optimizar.
	 * @return QueueJob
	 */
	private static function job( MediaScanner $scanner, bool $optimize ): QueueJob {
		return new class( $scanner, $optimize ) implements QueueJob {

			private MediaScanner $scanner;
			private bool $optimize;

			public function __construct( MediaScanner $scanner, bool $optimize ) {
				$this->scanner  = $scanner;
				$this->optimize = $optimize;
			}

			public function pending_ids( int $limit, int $after ): array {
				return $this->optimize ? $this->scanner->both_pending_ids( $limit, $after ) : $this->scanner->ai_pending_ids( $limit, $after );
			}

			public function count( int $after ): int {
				return $this->optimize ? $this->scanner->count_both_pending( $after ) : $this->scanner->count_ai_pending( $after );
			}
		};
	}
}
