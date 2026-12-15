<?php
/**
 * Site-wide totals, kept incrementally in one option.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Conversion;

final class Stats {

	public const OPTION = 'i2w_stats';

	/** Counts one converted output file and the bytes it saved. */
	public function add( int $sourceBytes, int $outputBytes ): void {
		$s = $this->get();
		update_option(
			self::OPTION,
			[
				'converted'   => $s['converted'] + 1,
				'bytes_saved' => $s['bytes_saved'] + max( 0, $sourceBytes - $outputBytes ),
			],
			false
		);
	}

	/** @return array{converted:int, bytes_saved:int} */
	public function get(): array {
		$s = get_option( self::OPTION, [] );
		$s = is_array( $s ) ? $s : [];
		return [
			'converted'   => (int) ( $s['converted'] ?? 0 ),
			'bytes_saved' => (int) ( $s['bytes_saved'] ?? 0 ),
		];
	}

	public function reset(): void {
		delete_option( self::OPTION );
	}
}
