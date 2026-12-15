<?php
/**
 * Counter that makes stylesheet shadow copies pick up newly converted images.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Delivery;

final class Generation {

	public const OPTION    = 'i2w_generation';
	public const AT_OPTION = 'i2w_generation_at';

	/** Minimum seconds between bumps during a long conversion run. */
	public const THROTTLE = 900;

	/** Single cron event that makes a throttled bump happen once the quiet time is over. */
	public const EVENT = 'i2w_generation_bump';

	/**
	 * The current counter. Reads the autoloaded options only (wp_load_alloptions()), so it costs no database
	 * query on a visitor request; the `option_*` filters are bypassed, like Settings::avif().
	 */
	public static function current(): int {
		$all = wp_load_alloptions();
		return isset( $all[ self::OPTION ] ) ? max( 0, (int) maybe_unserialize( $all[ self::OPTION ] ) ) : 0;
	}

	public static function bump(): void {
		self::store( self::OPTION, self::current() + 1 );
		self::store( self::AT_OPTION, time() );
	}

	/**
	 * `i2w_batch_done` callback: bump when something converted, at most once per 15 minutes (a one-image
	 * upload batch also ends with an empty queue). A throttled bump is not lost: one trailing event makes
	 * it when the 15 minutes are over, so the last conversions still show up.
	 */
	public static function on_batch_done( mixed $converted, mixed $remaining ): void {
		if ( (int) $converted <= 0 ) {
			return;
		}
		$all  = wp_load_alloptions();
		$last = isset( $all[ self::AT_OPTION ] ) ? (int) maybe_unserialize( $all[ self::AT_OPTION ] ) : 0;
		if ( time() - $last >= self::THROTTLE ) {
			self::bump();
		} elseif ( false === wp_next_scheduled( self::EVENT ) ) {
			wp_schedule_single_event( $last + self::THROTTLE, self::EVENT );
		}
	}

	private static function store( string $name, int $value ): void {
		update_option( $name, $value, true );
		wp_set_option_autoload( $name, true ); // update_option() leaves the flag alone on an existing row.
	}
}
