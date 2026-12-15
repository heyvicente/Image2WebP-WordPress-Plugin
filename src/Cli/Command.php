<?php
/**
 * WP-CLI: wp image2webp convert | status | reset | cleanup.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Cli;

use Image2WebP\Cleanup;
use Image2WebP\Conversion\Record;
use Image2WebP\Conversion\Stats;
use Image2WebP\Delivery\CachePurger;
use Image2WebP\Delivery\Generation;
use Image2WebP\Encoder\Capabilities;
use Image2WebP\Format;
use Image2WebP\Plugin;
use Image2WebP\Queue\LoadMonitor;
use Image2WebP\Queue\Lock;
use Image2WebP\Queue\Queue;
use Image2WebP\Queue\Runner;
use Image2WebP\Settings;
use WP_CLI;

/**
 * Converts the Media Library to WebP and shows how it is going.
 */
final class Command {

	/** In gentle mode, how many "server busy" checks to sit through before converting anyway. */
	private const MAX_BUSY_CHECKS = 5;

	/** Seconds per cleanup step, so progress shows on big libraries. */
	private const CLEANUP_BUDGET = 10;

	/** Cleanup waits up to LOCK_WAIT seconds, checking every LOCK_RETRY, for a running conversion to stop. */
	private const LOCK_WAIT  = 60;
	private const LOCK_RETRY = 2;

	/** Cleanup steps in a row without progress before giving up. */
	private const MAX_STALLS = 3;

	private const PAUSED_NOTE = 'Conversion is paused. Turn it back on in Settings → Image2WebP, or deactivate the plugin.';

	private ?Runner $runner;
	private ?LoadMonitor $load;
	private ?\Closure $sleep;
	private ?Capabilities $caps;

	/**
	 * All arguments are for tests; WP-CLI constructs the class with none.
	 *
	 * @param \Closure|null $sleep Receives the seconds to wait; defaults to sleep().
	 */
	public function __construct( ?Runner $runner = null, ?LoadMonitor $load = null, ?\Closure $sleep = null, ?Capabilities $caps = null ) {
		$this->runner = $runner;
		$this->load   = $load;
		$this->sleep  = $sleep;
		$this->caps   = $caps;
	}

	/**
	 * Converts waiting images to WebP.
	 *
	 * Runs even when the background job is paused (you asked for it explicitly), and never changes the
	 * paused setting. Only one conversion runs at a time, so this stops if the background job is busy.
	 * If you interrupt it (Ctrl-C), the lock may stay held for up to 5 minutes before another run can start.
	 *
	 * ## OPTIONS
	 *
	 * [--all]
	 * : Keep going until nothing is left, instead of one batch of 10 images.
	 *
	 * [--gentle]
	 * : Go easy on the server: one image at a time, a pause of 60 seconds between images, and waiting while the server is busy.
	 *
	 * ## EXAMPLES
	 *
	 *     # Convert the next 10 images.
	 *     $ wp image2webp convert
	 *
	 *     # Convert everything.
	 *     $ wp image2webp convert --all
	 *
	 *     # Convert everything slowly, for a busy server.
	 *     $ wp image2webp convert --all --gentle
	 *
	 * @param list<string>          $args       Positional arguments (none).
	 * @param array<string, mixed>  $assoc_args Flags.
	 */
	public function convert( $args, $assoc_args ): void {
		unset( $args );
		if ( ! $this->capabilities()->supports( Format::Webp ) ) {
			WP_CLI::error( "This server can't make WebP images yet. Ask your host to enable Imagick or GD with WebP." );
			return;
		}

		$all    = ! empty( $assoc_args['all'] );
		$gentle = ! empty( $assoc_args['gentle'] );
		$queue  = new Queue();
		$runner = $this->runner();

		$lock = new Lock();
		if ( ! $lock->acquire() ) {
			WP_CLI::error( 'Another conversion is running. Try again in a few minutes.' );
			return;
		}

		$converted = 0;
		$batches   = 0;
		$stopped   = false;
		try {
			for ( $pass = 1; $pass <= Record::MAX_ATTEMPTS; $pass++ ) {
				$seen     = []; // Images tried this pass that did not convert; each is tried at most once per pass.
				$snapshot = $queue->done() + $queue->failedCount() + $queue->remaining();
				$counted  = false; // Whether any failed try was recorded as an attempt.
				do {
					$size = $gentle ? 1 : Runner::BATCH;
					$ids  = array_values( array_diff( $queue->next( $size + count( $seen ) ), $seen ) );
					$ids  = array_slice( $ids, 0, $size );
					if ( [] === $ids ) {
						break;
					}

					$batch_ok = 0;
					$tried    = 0;
					foreach ( $ids as $id ) {
						if ( $gentle && ! $this->gentleWait( $lock, $tried > 0 || $batches > 0 ) ) {
							$stopped = true;
							break;
						}
						++$tried;
						$prior = Record::load( $id )->attempts;
						if ( $runner->processOne( $id ) ) {
							++$batch_ok;
						} else {
							$seen[]  = $id;
							$counted = $counted || Record::load( $id )->attempts !== $prior;
						}
						if ( ! $lock->refresh() ) {
							WP_CLI::warning( 'Another conversion took over. Stopping.' );
							$stopped = true;
							break;
						}
					}

					++$batches;
					$converted += $batch_ok;
					$remaining  = $queue->remaining();
					if ( $tried > 0 ) {
						WP_CLI::log( sprintf( 'Batch %d: converted %d of %d, %d waiting.', $batches, $batch_ok, $tried, $remaining ) );
						do_action( 'i2w_batch_done', $batch_ok, $remaining );
					}
					if ( $stopped || $tried < 1 ) {
						break;
					}
				} while ( $all );

				$state = $queue->done() + $queue->failedCount() + $queue->remaining();
				// Another pass only helps images that are still waiting (a failed try is retried), and only if this one changed something (a result, or a recorded attempt).
				if ( ! $all || $stopped || 0 === $queue->remaining() || ( ! $counted && $state === $snapshot ) ) {
					break;
				}
			}
		} finally {
			$lock->release();
		}

		WP_CLI::success( sprintf( 'Converted %d image%s. %d waiting.', $converted, 1 === $converted ? '' : 's', $queue->remaining() ) );
	}

	/**
	 * Shows how the conversion is going.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: text
	 * options:
	 *   - text
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp image2webp status
	 *     $ wp image2webp status --format=json
	 *
	 * @param list<string>          $args       Positional arguments (none).
	 * @param array<string, mixed>  $assoc_args Flags.
	 */
	public function status( $args, $assoc_args ): void {
		unset( $args );
		$queue    = new Queue();
		$settings = new Settings();
		$caps     = $this->capabilities();
		$stats    = ( new Stats() )->get();
		$data     = [
			'done'          => $queue->done(),
			'total'         => $queue->total(),
			'bytes_saved'   => $stats['bytes_saved'],
			'failed'        => $queue->failedCount(),
			'waiting'       => $queue->remaining(),
			'mode'          => $settings->mode(),
			'avif'          => $settings->avif(),
			'paused'        => $settings->paused(),
			'webp_supported' => $caps->supports( Format::Webp ),
			'avif_supported' => $caps->supports( Format::Avif ),
		];

		if ( 'json' === ( $assoc_args['format'] ?? 'text' ) ) {
			WP_CLI::line( (string) wp_json_encode( $data ) );
			return;
		}

		$lines = [
			sprintf( 'Converted: %d of %d', $data['done'], $data['total'] ),
			'Saved: ' . size_format( $data['bytes_saved'], 1 ),
			'Failed: ' . $data['failed'],
			'Waiting: ' . $data['waiting'],
			'Mode: ' . $data['mode'],
			'AVIF: ' . ( $data['avif'] ? 'on' : 'off' ),
			'Paused: ' . ( $data['paused'] ? 'yes' : 'no' ),
			'WebP: ' . ( $data['webp_supported'] ? 'supported' : 'not supported' ),
			'AVIF: ' . ( $data['avif_supported'] ? 'supported' : 'not supported' ),
		];
		foreach ( $lines as $line ) {
			WP_CLI::log( $line );
		}
	}

	/**
	 * Marks every converted image, and every image that failed, to be converted again from scratch.
	 *
	 * Use this after changing settings or encoders. Nothing is converted here; run
	 * `wp image2webp convert --all` afterwards. Originals are never touched.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp image2webp reset --yes
	 *
	 * @param list<string>          $args       Positional arguments (none).
	 * @param array<string, mixed>  $assoc_args Flags.
	 */
	public function reset( $args, $assoc_args ): void {
		unset( $args );
		WP_CLI::confirm( 'Convert every image again from scratch?', $assoc_args );
		$count = ( new Queue() )->requeueAll( true );
		WP_CLI::success( sprintf( '%d image%s will be converted again. Run `wp image2webp convert --all` to do it now.', $count, 1 === $count ? '' : 's' ) );
	}

	/**
	 * Deletes everything the plugin made: WebP and AVIF copies, extra sizes, the uploads/image2webp folder,
	 * and all its settings, records and scheduled runs. Originals and WordPress's own sizes are never touched.
	 *
	 * Afterwards conversion stays paused, so nothing is converted again. Turn it back on in
	 * Settings → Image2WebP, or deactivate the plugin.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp image2webp cleanup --yes
	 *
	 * @param list<string>          $args       Positional arguments (none).
	 * @param array<string, mixed>  $assoc_args Flags.
	 */
	public function cleanup( $args, $assoc_args ): void {
		unset( $args );
		WP_CLI::confirm( 'Delete every WebP and AVIF copy and all Image2WebP data? Originals are kept.', $assoc_args );

		// Stop the background job first, so it does not make new copies while we delete: pause it, then wait
		// for a runner that is already working to finish its image and hand over the lock.
		$settings  = new Settings();
		$wasPaused = $settings->paused();
		$settings->setPaused( true );
		wp_clear_scheduled_hook( Runner::HOOK );
		wp_clear_scheduled_hook( CachePurger::EVENT );

		$lock = new Lock();
		for ( $waited = 0; ! $lock->acquire(); $waited += self::LOCK_RETRY ) {
			if ( $waited >= self::LOCK_WAIT ) {
				$settings->setPaused( $wasPaused );
				if ( ! $wasPaused ) {
					Runner::schedule( 60 ); // Put back the run we cleared.
				}
				WP_CLI::error( 'A conversion is still running, so nothing was deleted. Try again in a few minutes.' );
				return;
			}
			$this->pause( self::LOCK_RETRY );
		}

		$generation = Generation::current();
		$total      = Cleanup::remaining();
		$done       = false;
		$finished   = false; // A finished cleanup has already purged the page caches.
		try {
			$stalls = 0;
			$state  = [ $total, get_option( Cleanup::CURSOR, 0 ) ];
			while ( true ) {
				$finished = Cleanup::run( self::CLEANUP_BUDGET );
				if ( $finished ) {
					break;
				}
				$left = Cleanup::remaining();
				WP_CLI::log( sprintf( 'Cleaned %d of %d images.', $total - $left, $total ) );
				$now    = [ $left, get_option( Cleanup::CURSOR, 0 ) ];
				$stalls = $now === $state ? $stalls + 1 : 0;
				$state  = $now;
				if ( $stalls >= self::MAX_STALLS ) {
					$finished = Cleanup::run( PHP_INT_MAX ); // One last unbudgeted attempt, then stop.
					break;
				}
				if ( ! $lock->refresh() ) {
					WP_CLI::warning( 'Another process took over. Stopping; run the cleanup again to finish.' );
					break;
				}
			}
			$done = true;
			// Cleanup removed every state, so the whole library looks new: keep the job paused.
			$settings->setPaused( true );
		} finally {
			$lock->release();
			if ( $done ) {
				// Cached pages and CDN copies still point at the deleted files: purge them, once (a finished cleanup
				// already did). The generation moves past every value already used, so new shadow stylesheet names
				// never match ones a CDN still holds.
				update_option( Generation::OPTION, max( $generation, Generation::current() ), true );
				if ( $finished ) {
					Generation::bump();
				} else {
					CachePurger::purgeAll();
				}
			}
		}

		$left = Cleanup::remaining();
		if ( $left > 0 ) {
			WP_CLI::warning( sprintf( '%d image%s could not be cleaned up. Run the command again. %s', $left, 1 === $left ? '' : 's', self::PAUSED_NOTE ) );
			return;
		}
		WP_CLI::success( sprintf( 'Removed the copies of %d image%s and all Image2WebP data. %s', $total, 1 === $total ? '' : 's', self::PAUSED_NOTE ) );
	}

	private function pause( int $seconds ): void {
		$sleep = $this->sleep ?? static function ( int $s ): void {
			sleep( $s );
		};
		$sleep( $seconds );
	}

	/**
	 * Gentle mode's waiting. Refreshes the lock before and after every sleep.
	 *
	 * @param bool $gap Whether to pause between images first.
	 * @return bool False when the lock was lost (the caller must stop).
	 */
	private function gentleWait( Lock $lock, bool $gap ): bool {
		if ( $gap && ! $this->nap( $lock ) ) {
			return false;
		}
		$checks = 0;
		while ( $checks < self::MAX_BUSY_CHECKS && $this->load()->isBusy() ) {
			WP_CLI::log( 'Server is busy. Waiting.' );
			if ( ! $this->nap( $lock ) ) {
				return false;
			}
			++$checks;
		}
		return true;
	}

	private function nap( Lock $lock ): bool {
		if ( ! $lock->refresh() ) {
			WP_CLI::warning( 'Another conversion took over. Stopping.' );
			return false;
		}
		$this->pause( Runner::GENTLE_GAP );
		if ( ! $lock->refresh() ) {
			WP_CLI::warning( 'Another conversion took over. Stopping.' );
			return false;
		}
		return true;
	}

	private function runner(): Runner {
		return $this->runner ??= new Runner( Plugin::make_converter(), $this->load() );
	}

	private function load(): LoadMonitor {
		return $this->load ??= new LoadMonitor();
	}

	private function capabilities(): Capabilities {
		return $this->caps ??= Capabilities::cached();
	}
}
