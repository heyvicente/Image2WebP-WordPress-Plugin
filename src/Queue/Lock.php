<?php
/**
 * Keeps two runners (cron, loopback, WP-CLI) from working at once.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Queue;

final class Lock {

	public const OPTION = 'i2w_lock';
	public const STALE  = 300;

	/** The exact value this instance wrote, so it only ever releases its own lock. */
	private ?string $held = null;

	public function acquire(): bool {
		global $wpdb;

		$value = time() . ':' . bin2hex( random_bytes( 4 ) );

		// add_option is one INSERT on a unique key: exactly one racer wins.
		self::flush();
		if ( add_option( self::OPTION, $value, '', false ) ) {
			$this->held = $value;
			return true;
		}

		$current = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) );
		if ( null === $current ) {
			// Released between our insert and our read; the next run will take it.
			return false;
		}
		if ( time() - (int) $current <= self::STALE ) {
			return false;
		}

		// Compare-and-swap: only the racer that still sees the stale value wins.
		$won = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				$value,
				self::OPTION,
				$current
			)
		);
		self::flush();
		if ( 1 === $won ) {
			$this->held = $value;
			return true;
		}
		return false;
	}

	public function release(): void {
		global $wpdb;

		if ( null === $this->held ) {
			return;
		}
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
				self::OPTION,
				$this->held
			)
		);
		$this->held = null;
		self::flush();
	}

	private static function flush(): void {
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
	}
}
