<?php
/**
 * Imágenes, carpetas y tipos de archivo que FasterFy no debe tocar.
 *
 * @package FasterFy
 */

declare( strict_types=1 );

namespace FasterFy\Pro;

use FasterFy\Contracts\Bootable;
use FasterFy\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Aplica las exclusiones a la cola, a las subidas y a las acciones sueltas.
 */
final class Exclusions implements Bootable {

	/**
	 * Ajustes.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Ajustes.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		add_filter( 'fasterfy_pending_where', [ $this, 'where' ] );
		add_filter( 'fasterfy_is_excluded', [ $this, 'is_excluded' ], 10, 2 );
	}

	/**
	 * Exclusiones como condición SQL sobre la tabla de adjuntos «p». Filtrarlas
	 * después de aplicar el LIMIT dejaba lotes vacíos y la cola terminaba antes
	 * de tiempo.
	 *
	 * @param string $sql Condiciones previas.
	 * @return string
	 */
	public function where( $sql ): string {
		global $wpdb;
		$sql = (string) $sql;

		if ( $this->ids() ) {
			$sql .= ' AND p.ID NOT IN (' . implode( ',', $this->ids() ) . ')';
		}
		$mimes = $this->mimes();
		if ( $mimes ) {
			$sql .= $wpdb->prepare( ' AND p.post_mime_type NOT IN (' . implode( ',', array_fill( 0, count( $mimes ), '%s' ) ) . ')', $mimes ); // phpcs:ignore WordPress.DB
		}
		foreach ( $this->dirs() as $dir ) {
			$sql .= $wpdb->prepare(
				" AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} f WHERE f.post_id = p.ID AND f.meta_key = '_wp_attached_file' AND f.meta_value LIKE %s )",
				$wpdb->esc_like( $dir ) . '%'
			);
		}
		return $sql;
	}

	/**
	 * Indica si una imagen está excluida.
	 *
	 * @param bool $excluded      Resultado previo.
	 * @param int  $attachment_id ID.
	 * @return bool
	 */
	public function is_excluded( $excluded, $attachment_id ): bool {
		$attachment_id = (int) $attachment_id;
		if ( $excluded || in_array( $attachment_id, $this->ids(), true )
			|| in_array( (string) get_post_mime_type( $attachment_id ), $this->mimes(), true ) ) {
			return true;
		}
		$file = ltrim( (string) get_post_meta( $attachment_id, '_wp_attached_file', true ), '/' );
		foreach ( $this->dirs() as $dir ) {
			if ( str_starts_with( $file, $dir ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * IDs excluidos.
	 *
	 * @return int[]
	 */
	private function ids(): array {
		return array_values( array_filter( array_map( 'absint', (array) $this->settings->get( 'exclusions.attachment_ids', [] ) ) ) );
	}

	/**
	 * Tipos de archivo excluidos.
	 *
	 * @return string[]
	 */
	private function mimes(): array {
		return array_values( array_filter( array_map( 'strval', (array) $this->settings->get( 'exclusions.mime_types', [] ) ) ) );
	}

	/**
	 * Carpetas excluidas, con barra final ("2020/1" no debe excluir "2020/10").
	 *
	 * @return string[]
	 */
	private function dirs(): array {
		$dirs = array_map( static fn( $dir ): string => trim( (string) $dir, "/ \t" ), (array) $this->settings->get( 'exclusions.directories', [] ) );
		return array_map( 'trailingslashit', array_filter( $dirs ) );
	}
}
