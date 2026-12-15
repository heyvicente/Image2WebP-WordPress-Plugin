<?php
/**
 * Works through the queue: a time-boxed batch (normal) or one image per run (gentle).
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Queue;

use Image2WebP\Conversion\Converter;
use Image2WebP\Conversion\Record;
use Image2WebP\Lifecycle;
use Image2WebP\Settings;

class Runner {

	public const HOOK       = 'i2w_run_queue';
	public const GENTLE_GAP = 60;
	public const BATCH      = 10;

	private readonly Queue $queue;
	private readonly Settings $settings;

	public function __construct(
		private readonly Converter $converter,
		private readonly LoadMonitor $load
	) {
		$this->queue    = new Queue();
		$this->settings = new Settings();
	}

	/** @return array{converted:int, remaining:int} */
	public function run(): array {
		if ( $this->settings->paused() ) {
			return [
				'converted' => 0,
				'remaining' => $this->queue->remaining(),
			];
		}

		$lock = new Lock();
		if ( ! $lock->acquire() ) {
			// Someone else is working. Make sure a later run exists in case that runner died.
			self::schedule( self::GENTLE_GAP );
			return [
				'converted' => 0,
				'remaining' => $this->queue->remaining(),
			];
		}

		if ( isset( wp_load_alloptions()[ Lifecycle::FIRST_RUN ] ) ) {
			delete_option( Lifecycle::FIRST_RUN ); // The first run happened: self-heal is no longer needed.
		}

		$gentle    = 'gentle' === $this->settings->mode();
		$converted = 0;
		$tried     = 0;
		try {
			if ( $gentle && $this->load->isBusy() ) {
				$remaining = $this->queue->remaining();
				$this->reschedule( $remaining > 0, self::GENTLE_GAP );
				return [
					'converted' => 0,
					'remaining' => $remaining,
				];
			}

			$start = microtime( true );
			$limit = $gentle ? 1 : PHP_INT_MAX;
			$seen  = [];
			do {
				$ids = array_values( array_diff( $this->queue->next( self::BATCH + count( $seen ) ), $seen ) );
				$ids = array_slice( $ids, 0, self::BATCH );
				if ( [] === $ids ) {
					break;
				}
				foreach ( $ids as $id ) {
					$seen[] = $id;
					++$tried;
					if ( $this->processOne( $id ) ) {
						++$converted;
					}
					if ( ! $lock->refresh() ) {
						break 2; // Another runner took over: stop touching the queue.
					}
					if ( $tried >= $limit || microtime( true ) - $start >= $this->budgetSeconds() ) {
						break 2;
					}
				}
			} while ( true );
		} finally {
			$lock->release();
		}

		$remaining = $this->queue->remaining();
		$this->reschedule( $remaining > 0, $gentle ? self::GENTLE_GAP : 0 );
		if ( $tried > 0 ) {
			do_action( 'i2w_batch_done', $converted, $remaining );
		}
		return [
			'converted' => $converted,
			'remaining' => $remaining,
		];
	}

	/**
	 * Converts one image. True only when it ended up converted.
	 *
	 * The Converter records failures itself, but an exception before it counted an attempt must still count,
	 * so a poisoned image ends up failed instead of retried forever. Shared with the WP-CLI commands.
	 */
	public function processOne( int $id ): bool {
		$prior = null;
		try {
			$prior = Record::load( $id )->attempts;
			return 'done' === $this->converter->convert( $id )->state;
		} catch ( \Throwable $e ) {
			self::recordCrash( $id, $e, $prior );
			return false;
		}
	}

	/** Queues one run (never duplicates) and, when it is due now, pokes cron to start it. */
	public static function schedule( int $delay = 0 ): void {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + max( 0, $delay ), self::HOOK );
		}
		$cron_off = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$alt_cron = defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON;
		if ( 0 === $delay && ! $cron_off && ! $alt_cron ) {
			spawn_cron();
		}
	}

	/** About half of max_execution_time, never more than 20 seconds. */
	public function budgetSeconds(): int {
		$max = (int) ini_get( 'max_execution_time' );
		if ( $max <= 0 ) {
			return 20;
		}
		return min( 20, max( 1, intdiv( $max, 2 ) ) );
	}

	/**
	 * Counts a thrown exception as an attempt, so a poisoned image ends up failed instead of retried forever.
	 *
	 * @param int|null $prior The stored attempts read before the try. When the count has moved since, the
	 *                        Converter already counted this try: only the error is recorded.
	 */
	public static function recordCrash( int $id, \Throwable $e, ?int $prior = null ): void {
		try {
			$r = Record::load( $id );
			if ( null === $prior || $r->attempts === $prior ) {
				++$r->attempts;
			}
			$r->error = $e->getMessage();
			$r->state = $r->attempts >= Record::MAX_ATTEMPTS ? 'failed' : 'pending';
			$r->save();
		} catch ( \Throwable ) {
			return;
		}
	}

	private function reschedule( bool $more, int $delay ): void {
		wp_clear_scheduled_hook( self::HOOK );
		if ( $more ) {
			self::schedule( $delay );
		}
	}
}
