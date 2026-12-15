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

	/** The exact value this instance wrote, so it only ever releases or refreshes its own lock. */
	private ?string $held = null;

	public function acquire(): bool {
		global $wpdb;

		$value = self::newValue();

		// Like core's WP_Upgrader::create_lock: INSERT IGNORE on the unique option_name, one winner.
		$won = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
				self::OPTION,
				$value
			)
		);
		self::flush();
		if ( 1 === $won ) {
			$this->held = $value;
			return true;
		}

		$current = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) );
		if ( null === $current || time() - (int) $current <= self::STALE ) {
			return false;
		}

		// Compare-and-swap: only the racer that still sees the stale value wins.
		if ( $this->swap( (string) $current, $value ) ) {
			$this->held = $value;
			return true;
		}
		return false;
	}

	/** Moves our lock's timestamp forward so a long image is never mistaken for a dead runner. */
	public function refresh(): bool {
		if ( null === $this->held ) {
			return false;
		}
		$value = self::newValue();
		if ( ! $this->swap( $this->held, $value ) ) {
			$this->held = null; // Someone took it over; we no longer own anything.
			return false;
		}
		$this->held = $value;
		return true;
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

	private function swap( string $old, string $new ): bool {
		global $wpdb;

		$rows = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				$new,
				self::OPTION,
				$old
			)
		);
		self::flush();
		return 1 === $rows;
	}

	private static function newValue(): string {
		return time() . ':' . bin2hex( random_bytes( 4 ) );
	}

	private static function flush(): void {
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}
}
