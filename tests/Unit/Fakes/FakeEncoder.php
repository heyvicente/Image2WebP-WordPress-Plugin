<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Unit\Fakes;

use Image2WebP\Encoder\Encoder;
use Image2WebP\Format;

/**
 * Deterministic encoder: encode() writes the quality into the file, and luma() of that
 * file is the source luma plus noise that shrinks as quality rises. With the default
 * noise step SSIM crosses the target at a quality inside the tuning range.
 */
final class FakeEncoder implements Encoder {

	public const SIDE = 32;

	/** Noise amplitude per quality point below 100. Calibrated, see FakeEncoderTest. */
	public const NOISE_STEP = 0.1745;

	/** @var list<int> */
	public array $qualities = [];

	/** @param float $noiseStep Pass a large value to make no quality ever pass. */
	public function __construct( private readonly float $noiseStep = self::NOISE_STEP ) {}

	public function encode( string $source, string $dest, Format $format, int $quality, bool $lossless = false ): int {
		$this->qualities[] = $quality;
		return (int) file_put_contents( $dest, (string) $quality );
	}

	public function luma( string $file, int $width ): array {
		$pixels = self::source();
		$q      = (int) file_get_contents( $file );
		if ( $q > 0 ) {
			$amp = ( 100 - $q ) * $this->noiseStep;
			foreach ( $pixels as $i => $v ) {
				$pixels[ $i ] = $v + ( ( ( $i * $i + 3 * $i ) % 5 ) < 3 ? $amp : -$amp );
			}
		}
		return [ $pixels, self::SIDE, self::SIDE ];
	}

	public function dimensions( string $file ): array {
		return [ self::SIDE, self::SIDE ];
	}

	/** @return list<int> Textured, deterministic 32x32 luma. */
	public static function source(): array {
		$px = [];
		for ( $i = 0; $i < self::SIDE * self::SIDE; $i++ ) {
			$px[] = 64 + ( ( $i * 7919 + ( $i % 7 ) * 31 ) % 128 );
		}
		return $px;
	}
}
