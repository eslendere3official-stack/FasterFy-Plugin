<?php
/**
 * Gestor de colas asíncronas no bloqueantes. Procesa la biblioteca histórica
 * en lotes controlados en segundo plano usando Action Scheduler cuando está
 * disponible, con respaldo en WP-Cron. Aplica throttling y control de cuotas.
 *
 * @package FasterFy
 */

declare( strict_types=1 );

namespace FasterFy\Queue;

use FasterFy\AI\AIManager;
use FasterFy\Contracts\Bootable;
use FasterFy\Logger;
use FasterFy\Media\BackupManager;
use FasterFy\Media\MediaScanner;
use FasterFy\Processors\ProcessorFactory;
use FasterFy\Queue\Contracts\QueueJob;
use FasterFy\Settings;
use FasterFy\Support\Lock;

defined( 'ABSPATH' ) || exit;

/**
 * Orquesta el procesamiento masivo por lotes.
 */
final class QueueManager implements Bootable {

	public const BATCH_HOOK   = 'fasterfy_process_batch';
	public const ITEM_HOOK    = 'fasterfy_process_item';
	public const STATE_OPTION = 'fasterfy_queue_state';
	public const AS_GROUP     = 'fasterfy';

	/**
	 * Nº máximo de ciclos consecutivos bloqueados por rate-limit (sin avanzar)
	 * antes de pausar la cola con un aviso. Evita esperar indefinidamente cuando
	 * el proveedor agotó su cuota (p. ej. límite diario del plan gratuito).
	 */
	private const MAX_RL_STREAK = 6;

	/** Intentos para una subida nueva si el proveedor de IA está saturado. */
	private const MAX_ATTEMPTS = 5;

	private Settings $settings;
	private Logger $logger;
	private MediaScanner $scanner;
	private ProcessorFactory $processor;
	private BackupManager $backup;
	private AIManager $ai;

	/**
	 * Segundos de espera solicitados por el proveedor tras un rate-limit (429)
	 * durante el lote en curso. 0 = sin límite alcanzado.
	 *
	 * @var int
	 */
	private int $retry_after = 0;

	/**
	 * Motivo del último fallo de process_item().
	 *
	 * @var string
	 */
	private string $last_error = '';

	/**
	 * Trabajos masivos añadidos, por modo.
	 *
	 * @var array<string, QueueJob>
	 */
	private array $jobs = [];

	/**
	 * Constructor.
	 *
	 * @param Settings         $settings  Ajustes.
	 * @param Logger           $logger    Logger.
	 * @param MediaScanner     $scanner   Escáner.
	 * @param ProcessorFactory $processor Procesador.
	 * @param BackupManager    $backup    Respaldos.
	 * @param AIManager        $ai        IA.
	 */
	public function __construct(
		Settings $settings,
		Logger $logger,
		MediaScanner $scanner,
		ProcessorFactory $processor,
		BackupManager $backup,
		AIManager $ai
	) {
		$this->settings  = $settings;
		$this->logger    = $logger;
		$this->scanner   = $scanner;
		$this->processor = $processor;
		$this->backup    = $backup;
		$this->ai        = $ai;
	}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		add_action( self::BATCH_HOOK, [ $this, 'process_batch' ] );
		// Procesamiento asíncrono de un único adjunto (subidas nuevas).
		add_action( self::ITEM_HOOK, [ $this, 'process_item_async' ], 10, 3 );
	}

	/**
	 * Programa el procesamiento asíncrono de un único adjunto.
	 *
	 * @param int    $attachment_id ID.
	 * @param string $mode          optimize|ai|both.
	 * @param int    $delay         Segundos de espera.
	 * @param int    $attempt       Número de intento.
	 * @return void
	 */
	public function schedule_single( int $attachment_id, string $mode = 'both', int $delay = 15, int $attempt = 1 ): void {
		$args = [ $attachment_id, $mode, $attempt ];
		if ( $this->use_action_scheduler() ) {
			as_schedule_single_action( time() + $delay, self::ITEM_HOOK, $args, self::AS_GROUP );
			return;
		}
		if ( ! wp_next_scheduled( self::ITEM_HOOK, $args ) ) {
			wp_schedule_single_event( time() + $delay, self::ITEM_HOOK, $args );
		}
	}

	/**
	 * Anula el procesamiento automático pendiente de un adjunto. Sin esto, una
	 * imagen recién subida y revertida volvía a optimizarse sola.
	 *
	 * @param int $attachment_id ID.
	 * @return void
	 */
	private function cancel_single( int $attachment_id ): void {
		foreach ( [ 'optimize', 'ai', 'both' ] as $mode ) {
			wp_clear_scheduled_hook( self::ITEM_HOOK, [ $attachment_id, $mode ] ); // Formato anterior a la 1.1.0.
			for ( $attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++ ) {
				$args = [ $attachment_id, $mode, $attempt ];
				wp_clear_scheduled_hook( self::ITEM_HOOK, $args );
				if ( function_exists( 'as_unschedule_all_actions' ) ) {
					as_unschedule_all_actions( self::ITEM_HOOK, $args, self::AS_GROUP );
				}
			}
		}
	}

	/**
	 * Callback asíncrono para procesar un único adjunto.
	 *
	 * @param int    $attachment_id ID.
	 * @param string $mode          Modo.
	 * @param int    $attempt       Número de intento.
	 * @return void
	 */
	public function process_item_async( $attachment_id, $mode = 'both', $attempt = 1 ): void {
		$this->retry_after = 0;
		$outcome           = $this->process_item( (int) $attachment_id, (string) $mode );
		if ( in_array( $outcome, [ 'retry', 'busy' ], true ) && (int) $attempt < self::MAX_ATTEMPTS ) {
			$this->schedule_single( (int) $attachment_id, (string) $mode, max( 60, $this->retry_after ) * (int) $attempt, (int) $attempt + 1 );
		}
	}

	/* ----------------------------------------------------------------
	 * Estado de la cola
	 * ---------------------------------------------------------------- */

	/**
	 * Estado actual de la cola.
	 *
	 * @return array<string, mixed>
	 */
	public function get_state(): array {
		$default = [
			'status'      => 'idle', // idle|running|paused|completed.
			'mode'        => 'optimize', // optimize|ai|both.
			'total'       => 0,
			'processed'   => 0,
			'succeeded'   => 0,
			'failed'      => 0,
			'skipped'     => 0,
			'overrides'   => [],
			'started_at'  => null,
			'updated_at'  => null,
			// Segundos que el navegador debe esperar antes del próximo lote
			// cuando el proveedor de IA aplicó rate-limit (0 = ritmo normal).
			'retry_after' => 0,
			// Ciclos consecutivos bloqueados por rate-limit sin avanzar. Si supera
			// el umbral, la cola se pausa con un aviso (evita esperar sin fin).
			'rl_streak'   => 0,
			// Mensaje informativo para el usuario (p. ej. motivo de pausa).
			'notice'      => '',
			// Último ID tratado: cada imagen se procesa como mucho una vez por
			// ejecución, así que la cola siempre termina.
			'cursor'      => 0,
			// Identifica la ejecución: un lote rezagado no pisa una cola nueva.
			'run_id'      => '',
			'engine'      => $this->engine_label(),
		];
		// Otro proceso puede haber pausado o cancelado: no vale la copia en memoria.
		wp_cache_delete( self::STATE_OPTION, 'options' );
		$state = get_option( self::STATE_OPTION, [] );
		return is_array( $state ) ? array_merge( $default, $state ) : $default;
	}

	/**
	 * Persiste cambios parciales del estado.
	 *
	 * @param array<string, mixed> $patch Cambios.
	 * @return array<string, mixed> Estado resultante.
	 */
	private function set_state( array $patch ): array {
		$state               = array_merge( $this->get_state(), $patch );
		$state['updated_at'] = current_time( 'mysql', true );
		update_option( self::STATE_OPTION, $state, false );
		return $state;
	}

	/**
	 * Indica si la cola está activa.
	 *
	 * @return bool
	 */
	public function is_running(): bool {
		return 'running' === $this->get_state()['status'];
	}

	/**
	 * Añade un trabajo masivo a la cola.
	 *
	 * @param string   $mode Nombre del trabajo.
	 * @param QueueJob $job  Trabajo.
	 * @return void
	 */
	public function add_job( string $mode, QueueJob $job ): void {
		$this->jobs[ $mode ] = $job;
	}

	/**
	 * Indica si la cola sabe hacer un trabajo.
	 *
	 * @param string $mode Nombre del trabajo.
	 * @return bool
	 */
	public function has_mode( string $mode ): bool {
		return in_array( $mode, [ 'optimize', 'rollback' ], true ) || isset( $this->jobs[ $mode ] );
	}

	/* ----------------------------------------------------------------
	 * Control de la cola
	 * ---------------------------------------------------------------- */

	/**
	 * Inicia el procesamiento masivo de la biblioteca histórica.
	 *
	 * @param array<string, mixed> $args mode (optimize|ai|both), overrides.
	 * @return array<string, mixed> Estado.
	 */
	public function start( array $args = [] ): array {
		$mode      = (string) ( $args['mode'] ?? 'optimize' );
		$overrides = (array) ( $args['overrides'] ?? [] );

		// Sin IA no hay textos que generar.
		if ( 'both' === $mode && ! $this->ai->is_enabled() ) {
			$mode = 'optimize';
		}
		if ( ! $this->has_mode( $mode ) ) {
			return $this->get_state();
		}

		$total = $this->count_for_mode( $mode );

		$state = $this->set_state(
			[
				'status'     => 'running',
				'mode'       => $mode,
				'total'      => $total,
				'processed'  => 0,
				'succeeded'  => 0,
				'failed'     => 0,
				'skipped'    => 0,
				'overrides'  => $overrides,
				'started_at' => current_time( 'mysql', true ),
				'retry_after' => 0,
				'rl_streak'  => 0,
				'notice'     => '',
				'cursor'     => 0,
				'run_id'     => wp_generate_password( 12, false ),
			]
		);

		$this->logger->info(
			sprintf(
				/* translators: 1: total, 2: mode */
				__( 'Queue started: %1$d images pending (mode: %2$s).', 'fasterfy' ),
				$total,
				$mode
			),
			'queue'
		);

		// Motores de fondo (para que continúe aunque se cierre la pestaña):
		//  1) Programa un lote por cron/Action Scheduler y fuerza su ejecución.
		//  2) El worker loopback se dispara aparte (RestController).
		//  3) El navegador acelera cuando está abierto.
		// Todos comparten el mismo bloqueo, así que nunca duplican trabajo.
		if ( 'rollback' !== $mode ) {
			$this->enqueue_next_batch( 0 );
			if ( function_exists( 'spawn_cron' ) ) {
				spawn_cron();
			}
		}

		return $state;
	}

	/**
	 * Pausa la cola.
	 *
	 * @return array<string, mixed>
	 */
	public function pause(): array {
		$this->cancel_scheduled();
		return $this->set_state( [ 'status' => 'paused' ] );
	}

	/**
	 * Reanuda la cola pausada.
	 *
	 * @return array<string, mixed>
	 */
	public function resume(): array {
		return $this->set_state( [ 'status' => 'running', 'notice' => '' ] );
	}

	/**
	 * Cancela la cola y limpia el estado.
	 *
	 * @return array<string, mixed>
	 */
	public function cancel(): array {
		$this->cancel_scheduled();
		return $this->set_state(
			[
				'status' => 'idle',
				'total'  => 0,
			]
		);
	}

	/* ----------------------------------------------------------------
	 * Programación de lotes (Action Scheduler / WP-Cron)
	 * ---------------------------------------------------------------- */

	/**
	 * Indica si se debe usar Action Scheduler.
	 *
	 * @return bool
	 */
	private function use_action_scheduler(): bool {
		return (bool) $this->settings->get( 'advanced.prefer_action_scheduler', true )
			&& function_exists( 'as_enqueue_async_action' )
			&& function_exists( 'as_schedule_single_action' );
	}

	/**
	 * Etiqueta del motor de cola en uso.
	 *
	 * @return string
	 */
	public function engine_label(): string {
		return $this->use_action_scheduler() ? 'action_scheduler' : 'wp_cron';
	}

	/**
	 * Encola el siguiente lote con un retraso (throttling).
	 *
	 * @param int $delay Segundos de espera.
	 * @return void
	 */
	private function enqueue_next_batch( int $delay = 0 ): void {
		if ( $this->use_action_scheduler() ) {
			if ( $delay > 0 ) {
				as_schedule_single_action( time() + $delay, self::BATCH_HOOK, [], self::AS_GROUP );
			} else {
				as_enqueue_async_action( self::BATCH_HOOK, [], self::AS_GROUP );
			}
			return;
		}

		// Respaldo: WP-Cron.
		if ( ! wp_next_scheduled( self::BATCH_HOOK ) ) {
			wp_schedule_single_event( time() + max( 1, $delay ), self::BATCH_HOOK );
		}
	}

	/**
	 * Cancela cualquier lote programado.
	 *
	 * @return void
	 */
	private function cancel_scheduled(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::BATCH_HOOK, [], self::AS_GROUP );
		}
		$ts = wp_next_scheduled( self::BATCH_HOOK );
		while ( $ts ) {
			wp_unschedule_event( $ts, self::BATCH_HOOK );
			$ts = wp_next_scheduled( self::BATCH_HOOK );
		}
	}

	/* ----------------------------------------------------------------
	 * Worker
	 * ---------------------------------------------------------------- */

	/**
	 * Procesa un lote de adjuntos. Es el callback del hook de cola.
	 *
	 * @return void
	 */
	public function process_batch(): void {
		$state = $this->get_state();

		if ( 'running' !== ( $state['status'] ?? 'idle' ) ) {
			return;
		}

		// Reutiliza run_batch: procesa un lote con bloqueo de concurrencia,
		// presupuesto de tiempo y tope de rate-limit (misma lógica que el
		// navegador y el worker loopback, sin duplicar trabajo gracias al lock).
		$state = $this->run_batch();

		// Si sigue en marcha, reprograma el siguiente lote (motor de fondo por
		// cron/Action Scheduler). Así continúa aunque el navegador esté cerrado.
		if ( 'running' === ( $state['status'] ?? 'idle' ) ) {
			$delay = (int) ( $state['retry_after'] ?? 0 );
			if ( $delay <= 0 ) {
				$delay = (int) $this->settings->get( 'throttling.cooldown_seconds', 5 );
			}
			$this->enqueue_next_batch( max( 1, $delay ) );
		}
	}

	/**
	 * Devuelve los IDs pendientes según el modo.
	 *
	 * @param string $mode  optimize|ai|both.
	 * @param int    $limit Límite.
	 * @param int    $after Cursor.
	 * @return int[]
	 */
	private function pending_for_mode( string $mode, int $limit, int $after ): array {
		if ( isset( $this->jobs[ $mode ] ) ) {
			return $this->jobs[ $mode ]->pending_ids( $limit, $after );
		}
		if ( 'rollback' === $mode ) {
			return $this->scanner->rollback_pending_ids( $limit, $after );
		}
		return $this->scanner->pending_ids( $limit, $after );
	}

	/**
	 * Cuenta los pendientes según el modo.
	 *
	 * @param string $mode  optimize|ai|both.
	 * @param int    $after Cursor.
	 * @return int
	 */
	private function count_for_mode( string $mode, int $after = 0 ): int {
		if ( isset( $this->jobs[ $mode ] ) ) {
			return $this->jobs[ $mode ]->count( $after );
		}
		if ( 'rollback' === $mode ) {
			return $this->scanner->count_rollback_pending( $after );
		}
		return $this->scanner->count_pending( $after );
	}

	/**
	 * Procesa UN lote de forma síncrona y devuelve el estado, SIN programar
	 * el siguiente (el navegador es quien encadena las llamadas). Esto hace
	 * que el procesamiento masivo funcione de forma fiable en cualquier host,
	 * sin depender de WP-Cron ni de Action Scheduler.
	 *
	 * @return array<string, mixed>
	 */
	public function run_batch(): array {
		$state = $this->get_state();
		if ( 'running' !== $state['status'] ) {
			return $state;
		}

		if ( ! $this->has_mode( (string) $state['mode'] ) ) {
			// Por ejemplo, la licencia Pro caducó con la cola en marcha.
			return $this->set_state( [ 'status' => 'paused', 'notice' => __( 'This action is no longer available.', 'fasterfy' ) ] );
		}

		if ( 'ai' === $state['mode'] && ! $this->ai->is_enabled() ) {
			return $this->set_state( [ 'status' => 'paused', 'notice' => __( 'AI is not turned on.', 'fasterfy' ) ] );
		}

		// Evita que dos peticiones (dos pestañas, WP-Cron…) procesen a la vez.
		$lock = Lock::acquire( 'queue', 5 * MINUTE_IN_SECONDS );
		if ( '' === $lock ) {
			return $state; // Otro proceso está trabajando; el navegador reintentará.
		}

		try {
			return $this->run_locked_batch( $this->get_state() );
		} finally {
			Lock::release( 'queue', $lock );
		}
	}

	/**
	 * Cuerpo del lote, con el bloqueo ya adquirido.
	 *
	 * @param array<string, mixed> $state Estado leído tras adquirir el bloqueo.
	 * @return array<string, mixed>
	 */
	private function run_locked_batch( array $state ): array {
		$mode   = (string) $state['mode'];
		$run_id = (string) $state['run_id'];

		// Lotes más pequeños cuando interviene la IA (peticiones de red lentas).
		$limit = ( 'optimize' === $mode )
			? (int) $this->settings->get( 'throttling.batch_size', 10 )
			: 3;
		$limit = max( 1, min( 10, $limit ) );

		// Presupuesto de tiempo: no exceder ~20 s por petición para no chocar
		// con el max_execution_time / timeouts de hosts compartidos.
		$deadline          = microtime( true ) + 20.0;
		$this->retry_after = 0;
		$progressed        = false;

		foreach ( $this->pending_for_mode( $mode, $limit, (int) $state['cursor'] ) as $id ) {
			$state = $this->get_state();
			if ( 'running' !== $state['status'] || $run_id !== $state['run_id'] ) {
				return $state; // Pausada, cancelada o reiniciada mientras tanto.
			}

			// El cursor avanza antes de procesar: si una imagen agota la memoria y
			// mata el proceso, la cola sigue con la siguiente en vez de repetirla.
			$previous = (int) $state['cursor'];
			$this->set_state( [ 'cursor' => $id ] );

			$outcome = $this->process_item( $id, $mode, (array) $state['overrides'] );

			$state = $this->get_state();
			if ( $run_id !== $state['run_id'] ) {
				return $state;
			}

			// Rate-limit del proveedor: corta el lote sin penalizar el adjunto.
			if ( 'retry' === $outcome ) {
				return $this->handle_rate_limit( $previous, $progressed ? 1 : (int) $state['rl_streak'] + 1 );
			}

			// La causa afecta a todas las imágenes: seguir solo repetiría el fallo.
			if ( 'stop' === $outcome ) {
				return $this->set_state( [ 'cursor' => $previous, 'status' => 'paused', 'retry_after' => 0, 'notice' => $this->last_error ] );
			}

			$progressed = true;
			$counter    = [ 'success' => 'succeeded', 'skipped' => 'skipped', 'busy' => 'skipped' ][ $outcome ] ?? 'failed';
			$this->set_state(
				[
					'processed'   => (int) $state['processed'] + 1,
					$counter      => (int) $state[ $counter ] + 1,
					'retry_after' => 0,
					'rl_streak'   => 0,
				]
			);

			if ( microtime( true ) >= $deadline ) {
				break; // Continúa en el siguiente lote.
			}
		}

		$state = $this->get_state();
		if ( 'running' === $state['status'] && $this->count_for_mode( $mode, (int) $state['cursor'] ) <= 0 ) {
			return $this->set_state( [ 'status' => 'completed', 'retry_after' => 0, 'notice' => '' ] );
		}
		return $state;
	}

	/**
	 * Aplaza el lote cuando el proveedor de IA limita las peticiones, o pausa la
	 * cola si lleva demasiados ciclos sin avanzar (cuota diaria agotada).
	 *
	 * @param int $cursor Posición a la que volver para reintentar la imagen.
	 * @param int $streak Ciclos seguidos bloqueados.
	 * @return array<string, mixed>
	 */
	private function handle_rate_limit( int $cursor, int $streak ): array {
		if ( $streak < self::MAX_RL_STREAK ) {
			return $this->set_state(
				[
					'cursor'      => $cursor,
					'retry_after' => max( 5, $this->retry_after ),
					'rl_streak'   => $streak,
				]
			);
		}

		$this->logger->warning(
			__( 'Text generation paused: the AI provider keeps limiting requests (the quota may be used up).', 'fasterfy' ),
			'ai'
		);
		return $this->set_state(
			[
				'cursor'      => $cursor,
				'status'      => 'paused',
				'retry_after' => 0,
				'rl_streak'   => 0,
				'notice'      => __( 'The AI provider is limiting requests (the daily quota of the free plan may be used up). Text generation has been paused. You can resume later, raise the pause between batches or use a paid API.', 'fasterfy' ),
			]
		);
	}

	/**
	 * Procesa un único adjunto: respaldo → optimización → IA.
	 *
	 * @param int                  $attachment_id ID.
	 * @param string               $mode          optimize|ai|both|rollback.
	 * @param array<string, mixed> $overrides     Sobrescrituras de conversión.
	 * @return string success|skipped|fail|busy|retry|stop ('retry' = rate-limit transitorio; 'stop' = fallaría en todas).
	 */
	public function process_item( int $attachment_id, string $mode = 'both', array $overrides = [] ): string {
		$name = 'item_' . $attachment_id;
		$lock = Lock::acquire( $name );
		if ( '' === $lock ) {
			return 'busy';
		}

		$this->last_error = '';
		try {
			return $this->process_locked_item( $attachment_id, $mode, $overrides );
		} catch ( \Throwable $e ) {
			$this->last_error = $e->getMessage();
			$this->logger->error(
				sprintf( /* translators: %s: error message */ __( 'Unexpected error while processing the image: %s', 'fasterfy' ), $e->getMessage() ),
				'queue',
				$attachment_id
			);
			if ( in_array( $mode, [ 'optimize', 'both' ], true ) && 'optimized' !== get_post_meta( $attachment_id, '_fasterfy_status', true ) ) {
				update_post_meta( $attachment_id, '_fasterfy_status', 'error' );
			}
			return 'fail';
		} finally {
			Lock::release( $name, $lock );
		}
	}

	/**
	 * Motivo del último fallo de process_item(), para mostrarlo al usuario.
	 *
	 * @return string
	 */
	public function last_error(): string {
		return $this->last_error;
	}

	/**
	 * Cuerpo de process_item(), con el adjunto ya bloqueado.
	 *
	 * @param int                  $attachment_id ID.
	 * @param string               $mode          Modo.
	 * @param array<string, mixed> $overrides     Sobrescrituras.
	 * @return string
	 */
	private function process_locked_item( int $attachment_id, string $mode, array $overrides ): string {
		if ( 'rollback' === $mode ) {
			if ( $this->backup->rollback( $attachment_id ) ) {
				$this->cancel_single( $attachment_id );
				return 'success';
			}
			$this->last_error = __( 'The image could not be restored (no backup available).', 'fasterfy' );
			return 'fail';
		}

		if ( $this->scanner->is_excluded( $attachment_id ) ) {
			return 'skipped';
		}

		$optimized = 'skipped';
		if ( in_array( $mode, [ 'optimize', 'both' ], true ) ) {
			$optimized = $this->optimize( $attachment_id, $overrides );
		}

		$described = 'skipped';
		if ( in_array( $mode, [ 'ai', 'both' ], true ) && $this->ai->is_enabled()
			// Evita reprocesar (y re-cobrar) lo que ya está hecho o bloqueado.
			&& ! in_array( (string) get_post_meta( $attachment_id, '_fasterfy_ai_status', true ), [ 'done', 'blocked' ], true ) ) {
			// En los trabajos masivos no se pisa lo que escribió el usuario.
			$described = $this->describe( $attachment_id, true )['outcome'];
		}

		foreach ( [ 'stop', 'retry', 'fail', 'success' ] as $outcome ) {
			if ( in_array( $outcome, [ $optimized, $described ], true ) ) {
				return $outcome;
			}
		}
		return 'skipped';
	}

	/**
	 * Optimiza el archivo. Sin respaldo no se toca nada.
	 *
	 * @param int                  $attachment_id ID.
	 * @param array<string, mixed> $overrides     Sobrescrituras.
	 * @return string success|skipped|fail
	 */
	private function optimize( int $attachment_id, array $overrides ): string {
		// Repetir la compresión con pérdida solo degradaría la imagen.
		if ( 'optimized' === get_post_meta( $attachment_id, '_fasterfy_status', true )
			|| ! $this->processor->supports_mime( (string) get_post_mime_type( $attachment_id ) ) ) {
			return 'skipped';
		}

		$had_backup = $this->backup->has_backup( $attachment_id );
		if ( ! $this->backup->backup( $attachment_id ) ) {
			$this->last_error = __( 'The backup could not be created; the image has not been changed.', 'fasterfy' );
			update_post_meta( $attachment_id, '_fasterfy_status', 'error' );
			return 'fail';
		}

		$result = $this->processor->process_attachment( $attachment_id, $overrides );

		if ( ! $result->success ) {
			$this->last_error = $result->message;
			$this->logger->error( $result->message, 'queue', $attachment_id );
			update_post_meta( $attachment_id, '_fasterfy_status', 'error' );
			return 'fail';
		}

		if ( $result->skipped ) {
			// Ya era óptima: el respaldo recién creado solo ocuparía espacio.
			if ( ! $had_backup ) {
				$this->backup->discard( $attachment_id );
			}
			update_post_meta( $attachment_id, '_fasterfy_status', 'optimized' );
			return 'skipped';
		}
		return 'success';
	}

	/**
	 * Genera los textos con IA de un adjunto.
	 *
	 * @param int  $attachment_id ID.
	 * @param bool $keep          Respetar los textos que ya tiene.
	 * @return array<string, mixed> Resultado de la IA más 'outcome'.
	 */
	private function describe( int $attachment_id, bool $keep = false ): array {
		/**
		 * Indica si escribir los textos cambia también el archivo, lo que exige respaldo.
		 *
		 * @param bool $changes Si el archivo va a cambiar.
		 */
		if ( apply_filters( 'fasterfy_texts_change_file', false ) && ! $this->backup->backup( $attachment_id ) ) {
			$this->last_error = __( 'The backup could not be created; the image has not been changed.', 'fasterfy' );
			return [ 'outcome' => 'fail', 'success' => false, 'message' => $this->last_error ];
		}

		$result = $this->ai->process_attachment( $attachment_id, $keep );
		if ( ! empty( $result['success'] ) ) {
			$result['outcome'] = empty( $result['skipped'] ) ? 'success' : 'skipped';
		} elseif ( ! empty( $result['retryable'] ) ) {
			// Fallo transitorio: el adjunto queda pendiente sin gastar intento.
			$this->retry_after = max( $this->retry_after, (int) ( $result['retry_after'] ?? 15 ) );
			$this->last_error  = (string) $result['message'];
			$result['outcome'] = 'retry';
		} else {
			$this->last_error  = (string) $result['message'];
			$result['outcome'] = empty( $result['affects_all'] ) ? 'fail' : 'stop';
		}
		return $result;
	}

	/**
	 * Regenera los textos de un adjunto a petición del usuario, aunque ya los tenga.
	 *
	 * @param int $attachment_id ID.
	 * @return array<string, mixed>
	 */
	public function describe_item( int $attachment_id ): array {
		$name = 'item_' . $attachment_id;
		$lock = Lock::acquire( $name );
		if ( '' === $lock ) {
			return [ 'outcome' => 'busy', 'success' => false, 'message' => __( 'This image is being processed. Try again in a few seconds.', 'fasterfy' ) ];
		}
		try {
			return $this->describe( $attachment_id );
		} finally {
			Lock::release( $name, $lock );
		}
	}
}
