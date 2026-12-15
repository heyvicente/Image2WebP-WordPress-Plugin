<?php
/**
 * Counter that makes stylesheet shadow copies pick up newly converted images. Moved on by CachePurger.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Delivery;

final class Generation {

	public const OPTION = 'i2w_generation';

	/**
	 * The current counter. Reads the autoloaded options only (wp_load_alloptions()), so it costs no database
	 * query on a visitor request; the `option_*` filters are bypassed, like Settings::avif().
	 */
	public static function current(): int {
		$all = wp_load_alloptions();
		return isset( $all[ self::OPTION ] ) ? max( 0, (int) maybe_unserialize( $all[ self::OPTION ] ) ) : 0;
	}

	public static function bump(): void {
		update_option( self::OPTION, self::current() + 1, true );
		wp_set_option_autoload( self::OPTION, true ); // update_option() leaves the flag alone on an existing row.
	}
}
