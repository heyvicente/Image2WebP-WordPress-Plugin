<?php
/**
 * Purges page caches (and moves the stylesheet shadow names on) as conversions land.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Delivery;

final class CachePurger {

	/** Minimum seconds between purges during a long conversion run. */
	public const THROTTLE = 600;

	/** Non-autoloaded: only ever read in cron, so it stays out of alloptions. */
	public const OPTION = 'i2w_last_purge';

	/** Single cron event that makes a throttled purge happen once the quiet time is over. */
	public const EVENT = 'i2w_purge_caches';

	/**
	 * `i2w_batch_done` callback: purge when something converted, throttled.
	 *
	 * Deliberately never forced when the queue is empty: every single upload ends with an empty queue, so
	 * forcing would flush the whole site cache on every upload. The trailing event makes sure the last
	 * conversions of a run are still purged.
	 */
	public static function on_batch_done( mixed $converted, mixed $remaining ): void {
		if ( (int) $converted > 0 ) {
			self::maybePurge( false );
		}
	}

	/** Purges when forced or when THROTTLE seconds have passed; otherwise schedules one trailing purge. */
	public static function maybePurge( bool $force ): bool {
		$last = (int) get_option( self::OPTION, 0 );
		if ( $force || time() - $last >= self::THROTTLE ) {
			self::purgeAll();
			return true;
		}
		if ( false === wp_next_scheduled( self::EVENT ) ) {
			wp_schedule_single_event( $last + self::THROTTLE, self::EVENT );
		}
		return false;
	}

	/**
	 * Always purges. The Generation bump goes with it: old shadow stylesheets are pruned to the newest few,
	 * so a page cache must never outlive the shadow names it references. Also for deactivation (Task 16).
	 */
	public static function purgeAll(): void {
		Generation::bump();
		update_option( self::OPTION, time(), false );
		wp_set_option_autoload( self::OPTION, false ); // update_option() may leave the flag of an existing row.

		// Elementor's own CSS cache is deliberately left alone (spec: "where relevant"): our shadow copies
		// already handle its CSS, and clearing it only forces a costly regeneration.
		$calls = [
			'rocket_clean_domain',
			'w3tc_flush_all',
			'wp_cache_clear_cache',
			'sg_cachepress_purge_cache',
		];
		foreach ( $calls as $fn ) {
			if ( function_exists( $fn ) ) {
				self::guard( static fn() => $fn() );
			}
		}
		self::guard( static fn() => do_action( 'litespeed_purge_all' ) );
		self::guard( static fn() => do_action( 'i2w_purge_caches_done' ) );
	}

	/** One broken cache plugin must not stop the others or fatal cron. */
	private static function guard( \Closure $call ): void {
		try {
			$call();
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}
}
