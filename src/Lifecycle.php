<?php
/**
 * Plugin activation and deactivation, plus a cheap admin-side self-heal for a lost first run.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP;

use Image2WebP\Delivery\CachePurger;
use Image2WebP\Encoder\Capabilities;
use Image2WebP\Queue\Lock;
use Image2WebP\Queue\Runner;

final class Lifecycle {

	/** Network activation: each site's first run waits this long, so activation never spawns N cron requests. */
	public const NETWORK_DELAY = 60;

	/** Autoloaded flag: activation scheduled a first run that has not run yet. Runner::run() deletes it. */
	public const FIRST_RUN = 'i2w_first_run';

	/**
	 * Schedules the first conversion run, unless the site cannot convert (the admin notice explains why).
	 *
	 * On a network activation every site gets a delayed run. On a large network none: each site starts with
	 * its first new upload or when an admin presses Start.
	 *
	 * @param bool $network_wide Network activation on multisite.
	 */
	public static function activate( bool $network_wide = false ): void {
		if ( ! $network_wide || ! is_multisite() ) {
			self::scheduleFirstRun( 0 );
			return;
		}
		if ( wp_is_large_network() ) {
			return;
		}
		self::eachSite(
			static function (): void {
				self::scheduleFirstRun( self::NETWORK_DELAY );
			}
		);
	}

	/**
	 * Stops the job and purges page caches so cached pages stop pointing at the copies.
	 * The converted files stay, so reactivating is instant.
	 *
	 * @param bool $network_wide Network deactivation on multisite.
	 */
	public static function deactivate( bool $network_wide = false ): void {
		if ( $network_wide && is_multisite() && ! wp_is_large_network() ) {
			// Every site's cached pages point at its copies: stop and purge each one. On a large network only
			// this site; leftover events there are harmless, nothing handles them once the plugin is off.
			self::eachSite(
				static function (): void {
					self::stopJob();
					CachePurger::purgeAll();
				}
			);
			return;
		}
		self::stopJob();
		CachePurger::purgeAll(); // It also clears the trailing purge event.
	}

	/**
	 * `admin_init`: activation's first run can be lost (a cron spawned before the plugin was active network-wide
	 * consumes the event). While the first-run flag is set and no run is scheduled, schedule one.
	 *
	 * Steady state (flag gone once the runner has run): one array lookup in the autoloaded options, no query.
	 * Never on the front end, in admin-ajax or in cron.
	 */
	public static function self_heal(): void {
		$all = wp_load_alloptions();
		if ( empty( $all[ self::FIRST_RUN ] ) ) {
			return;
		}
		if ( wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}
		if ( false !== wp_next_scheduled( Runner::HOOK ) ) {
			return;
		}
		if ( isset( $all[ Settings::PAUSED ] ) && (bool) maybe_unserialize( $all[ Settings::PAUSED ] ) ) {
			return;
		}
		Runner::schedule();
	}

	/** Clears this site's scheduled runs and its lock. */
	public static function stopJob(): void {
		wp_clear_scheduled_hook( Runner::HOOK );
		wp_clear_scheduled_hook( CachePurger::EVENT );
		delete_option( Lock::OPTION );
	}

	private static function scheduleFirstRun( int $delay ): void {
		$problems = Requirements::problems(
			PHP_VERSION,
			(string) get_bloginfo( 'version' ),
			Capabilities::cached()->supports( Format::Webp )
		);
		if ( [] === $problems ) {
			update_option( self::FIRST_RUN, '1', true );
			wp_set_option_autoload( self::FIRST_RUN, true );
			Runner::schedule( $delay );
		}
	}

	/** Runs $work on every site of the network. */
	private static function eachSite( callable $work ): void {
		foreach ( get_sites(
			[
				'fields' => 'ids',
				'number' => 0,
			]
		) as $site ) {
			switch_to_blog( (int) $site );
			try {
				$work();
			} finally {
				restore_current_blog();
			}
		}
	}
}
