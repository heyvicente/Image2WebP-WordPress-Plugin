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
use Image2WebP\Queue\Queue;
use Image2WebP\Queue\Runner;

final class Lifecycle {

	/** Network activation: each site's first run waits this long, so activation never spawns N cron requests. */
	public const NETWORK_DELAY = 60;

	/**
	 * Schedules the first conversion run, unless the site cannot convert (the admin notice explains why).
	 *
	 * On a network activation every site gets a delayed run; on a large network none (self_heal() schedules
	 * each site's run the first time someone opens its dashboard).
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
			// Leftover events on a large network are harmless: nothing handles them once the plugin is off.
			self::eachSite( [ self::class, 'stopJob' ] );
		}
		self::stopJob();
		CachePurger::purgeAll(); // Once, here; it also clears the trailing purge event.
		wp_clear_scheduled_hook( CachePurger::EVENT );
	}

	/**
	 * `admin_init`: if no run is scheduled but images are waiting (a network activation on a large network,
	 * or a cron that ran before the plugin was active), schedule one. At most one query, and only when no
	 * event is scheduled; never on the front end.
	 */
	public static function self_heal(): void {
		if ( false !== wp_next_scheduled( Runner::HOOK ) ) {
			return;
		}
		// Autoloaded options only (no query), like Settings::avif().
		$all = wp_load_alloptions();
		if ( isset( $all[ Settings::PAUSED ] ) && (bool) maybe_unserialize( $all[ Settings::PAUSED ] ) ) {
			return;
		}
		if ( ( new Queue() )->remaining() > 0 ) {
			Runner::schedule();
		}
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
