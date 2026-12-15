<?php
/**
 * Structural similarity on luma.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Conversion;

final class Ssim {

	private const WINDOW = 8;
	private const STRIDE = 4;
	private const C1     = ( 0.01 * 255 ) ** 2;
	private const C2     = ( 0.03 * 255 ) ** 2;

	/**
	 * Mean SSIM over 8x8 windows at stride 4.
	 *
	 * @param array<int, int|float> $a      Luma pixels, row-major.
	 * @param array<int, int|float> $b      Luma pixels, row-major.
	 * @throws \InvalidArgumentException When the arrays do not match width * height.
	 */
	public static function compare( array $a, array $b, int $width, int $height ): float {
		$n = $width * $height;
		if ( $width < 1 || $height < 1 || count( $a ) !== $n || count( $b ) !== $n ) {
			throw new \InvalidArgumentException( 'Pixel arrays must both hold width * height values.' );
		}
		$a = array_values( $a );
		$b = array_values( $b );

		$win   = min( self::WINDOW, $width, $height );
		$total = 0.0;
		$count = 0;
		for ( $y = 0; $y + $win <= $height; $y += self::STRIDE ) {
			for ( $x = 0; $x + $win <= $width; $x += self::STRIDE ) {
				$total += self::window( $a, $b, $width, $x, $y, $win );
				++$count;
			}
		}
		return $count > 0 ? $total / $count : 1.0;
	}

	/**
	 * @param array<int, int|float> $a
	 * @param array<int, int|float> $b
	 */
	private static function window( array $a, array $b, int $width, int $x0, int $y0, int $win ): float {
		$sa  = 0.0;
		$sb  = 0.0;
		$saa = 0.0;
		$sbb = 0.0;
		$sab = 0.0;
		for ( $y = $y0; $y < $y0 + $win; $y++ ) {
			$row = $y * $width;
			for ( $x = $x0; $x < $x0 + $win; $x++ ) {
				$p    = $a[ $row + $x ];
				$q    = $b[ $row + $x ];
				$sa  += $p;
				$sb  += $q;
				$saa += $p * $p;
				$sbb += $q * $q;
				$sab += $p * $q;
			}
		}
		$n   = $win * $win;
		$ma  = $sa / $n;
		$mb  = $sb / $n;
		$va  = $saa / $n - $ma * $ma;
		$vb  = $sbb / $n - $mb * $mb;
		$cov = $sab / $n - $ma * $mb;

		return ( ( 2 * $ma * $mb + self::C1 ) * ( 2 * $cov + self::C2 ) )
			/ ( ( $ma * $ma + $mb * $mb + self::C1 ) * ( $va + $vb + self::C2 ) );
	}
}
