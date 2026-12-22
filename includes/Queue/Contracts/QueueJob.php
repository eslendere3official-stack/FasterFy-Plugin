<?php
/**
 * Contrato de los trabajos que se pueden lanzar sobre toda la biblioteca.
 *
 * @package FasterFy
 */

declare( strict_types=1 );

namespace FasterFy\Queue\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Selecciona las imágenes de un trabajo masivo; la cola se encarga del resto.
 */
interface QueueJob {

	/**
	 * Imágenes pendientes, por ID ascendente.
	 *
	 * @param int $limit Máximo de IDs.
	 * @param int $after Solo adjuntos con ID mayor (cursor de la cola).
	 * @return int[]
	 */
	public function pending_ids( int $limit, int $after ): array;

	/**
	 * Número de imágenes pendientes.
	 *
	 * @param int $after Solo adjuntos con ID mayor (cursor de la cola).
	 * @return int
	 */
	public function count( int $after ): int;
}
