<?php
/**
 * Decides whether an image can be decoded without exhausting PHP memory.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Conversion;

final class MemoryGuard {

	/** Decoded RGBA, plus room for the encoder's working copies. */
	public static function fits( int $width, int $height, int $available ): bool {
		return $width * $height * 4 * 3 < $available;
	}

	/**
	 * Bytes still free under memory_limit; PHP_INT_MAX when unlimited.
	 * Filter `i2w_available_memory` lets tests and hosts override it.
	 */
	public static function available(): int {
		$limit = (string) ini_get( 'memory_limit' );
		$free  = '-1' === $limit ? PHP_INT_MAX : wp_convert_hr_to_bytes( $limit ) - memory_get_usage();
		if ( $free < 0 ) {
			$free = 0;
		}
		return (int) apply_filters( 'i2w_available_memory', $free );
	}
}
