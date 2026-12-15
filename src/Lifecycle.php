<?php
/**
 * Plugin activation and deactivation.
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

	/**
	 * Schedules the first conversion run, unless the site cannot convert (the admin notice explains why).
	 *
	 * @param bool $network_wide Network activation on multisite: every site gets its own run.
	 */
	public static function activate( bool $network_wide = false ): void {
		self::eachSite(
			$network_wide,
			static function (): void {
				$problems = Requirements::problems(
					PHP_VERSION,
					(string) get_bloginfo( 'version' ),
					Capabilities::cached()->supports( Format::Webp )
				);
				if ( [] === $problems ) {
					Runner::schedule( 0 );
				}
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
		self::eachSite(
			$network_wide,
			static function (): void {
				wp_clear_scheduled_hook( Runner::HOOK );
				delete_option( Lock::OPTION );
				CachePurger::purgeAll(); // Also clears the trailing purge event.
				wp_clear_scheduled_hook( CachePurger::EVENT );
			}
		);
	}

	/** Runs $work on this site, or on every site of the network for a network-wide (de)activation. */
	private static function eachSite( bool $network_wide, \Closure $work ): void {
		if ( ! $network_wide || ! is_multisite() ) {
			$work();
			return;
		}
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
