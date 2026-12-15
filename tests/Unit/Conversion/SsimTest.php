<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Unit\Conversion;

use Image2WebP\Conversion\Ssim;
use PHPUnit\Framework\TestCase;

final class SsimTest extends TestCase {
	public function test_identical_is_one(): void {
		$px = range( 0, 255 );
		$this->assertEqualsWithDelta( 1.0, Ssim::compare( $px, $px, 16, 16 ), 1e-9 );
	}

	public function test_inverted_is_low(): void {
		$a = range( 0, 255 );
		$b = array_map( fn( $v ) => 255 - $v, $a );
		$this->assertLessThan( 0.2, Ssim::compare( $a, $b, 16, 16 ) );
	}

	public function test_small_noise_is_high_but_below_one(): void {
		$a = [];
		$b = [];
		for ( $y = 0; $y < 64; $y++ ) {
			for ( $x = 0; $x < 64; $x++ ) {
				$v   = ( $x * 2 + $y * 2 ) % 256;
				$a[] = $v;
				$b[] = max( 0, min( 255, $v + ( ( ( $x * 7 + $y * 13 ) % 5 ) - 2 ) ) );
			}
		}
		$s = Ssim::compare( $a, $b, 64, 64 );
		$this->assertGreaterThan( 0.95, $s );
		$this->assertLessThan( 0.9999, $s );
	}

	public function test_mismatched_lengths_throw(): void {
		$this->expectException( \InvalidArgumentException::class );
		Ssim::compare( [ 1, 2 ], [ 1 ], 2, 1 );
	}
}
