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
		$last = min( (int) get_option( self::OPTION, 0 ), time() ); // Clamp: a clock that went back must not block purges.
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
		wp_clear_scheduled_hook( self::EVENT ); // This purge covers anything a pending trailing event would do.
		update_option( self::OPTION, time(), false );
		wp_set_option_autoload( self::OPTION, false ); // update_option() may leave the flag of an existing row.
		self::purgeCaches();
	}

	/**
	 * Purges the page caches only: no Generation bump and no option written. For the cleanup, which runs
	 * after every option of the plugin is gone and must not bring one back.
	 */
	public static function purgeCaches(): void {
		// Elementor's own CSS cache is deliberately left alone (spec: "where relevant"): our shadow copies
		// already handle its CSS, and clearing it only forces a costly regeneration.
		foreach ( self::purgers() as $purger ) {
			if ( is_callable( $purger ) ) {
				self::guard( \Closure::fromCallable( $purger ) );
			}
		}
		self::guard( static fn() => do_action( 'i2w_purge_caches_done' ) );
	}

	/**
	 * Named purge callables; each checks that its cache exists and then purges it. Filterable
	 * (`i2w_cache_purgers`, name => callable) so tests and hosts can replace the list.
	 *
	 * @return array<string, callable>
	 */
	public static function purgers(): array {
		$purgers = [
			'wp-rocket'       => static function (): void {
				if ( function_exists( 'rocket_clean_domain' ) ) {
					rocket_clean_domain();
				}
			},
			'w3-total-cache'  => static function (): void {
				// Page cache only, so the object cache is not flushed every few minutes.
				if ( function_exists( 'w3tc_pgcache_flush' ) ) {
					w3tc_pgcache_flush();
				} elseif ( function_exists( 'w3tc_flush_all' ) ) {
					w3tc_flush_all();
				}
			},
			'wp-super-cache'  => static function (): void {
				if ( function_exists( 'wp_cache_clear_cache' ) ) {
					wp_cache_clear_cache( is_multisite() ? get_current_blog_id() : 0 );
				}
			},
			'siteground'      => static function (): void {
				if ( function_exists( 'sg_cachepress_purge_everything' ) ) {
					sg_cachepress_purge_everything();
				} elseif ( function_exists( 'sg_cachepress_purge_cache' ) ) {
					sg_cachepress_purge_cache();
				}
			},
			'litespeed'       => static function (): void {
				do_action( 'litespeed_purge_all' );
			},
			'nginx-helper'    => static function (): void {
				do_action( 'rt_nginx_helper_purge_all' );
			},
			'breeze'          => static function (): void {
				do_action( 'breeze_clear_all_cache' );
			},
			'wp-fastest-cache' => static function (): void {
				if ( function_exists( 'wpfc_clear_all_cache' ) ) {
					wpfc_clear_all_cache( true );
				}
			},
			'hummingbird'     => static function (): void {
				do_action( 'wphb_clear_page_cache' );
			},
			'cache-enabler'   => static function (): void {
				do_action( 'cache_enabler_clear_complete_cache' );
			},
			'wp-engine'       => static function (): void {
				if ( class_exists( 'WpeCommon' ) && method_exists( 'WpeCommon', 'purge_varnish_cache' ) ) {
					\WpeCommon::purge_varnish_cache();
				}
			},
			'kinsta'          => static function (): void {
				$kinsta = $GLOBALS['kinsta_cache']->kinsta_cache_purge ?? null;
				if ( is_object( $kinsta ) && method_exists( $kinsta, 'purge_complete_caches' ) ) {
					$kinsta->purge_complete_caches();
				}
			},
		];
		$filtered = apply_filters( 'i2w_cache_purgers', $purgers );
		return is_array( $filtered ) ? $filtered : [];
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
