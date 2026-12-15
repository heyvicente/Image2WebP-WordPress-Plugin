<?php
/**
 * Finds the lowest quality that still looks identical.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Conversion;

use Image2WebP\Encoder\Encoder;
use Image2WebP\Format;

final class QualityTuner {

	public function __construct(
		private readonly Encoder $encoder,
		private readonly string $tmpDir
	) {}

	/**
	 * Binary-searches the format's quality range for the lowest passing SSIM.
	 *
	 * @throws \Image2WebP\Encoder\EncodeException When the source cannot be read or encoded.
	 */
	public function tune( string $source, Format $format ): int {
		[ $lo, $max ] = match ( $format ) {
			Format::Webp => [ Tuning::WEBP_MIN, Tuning::WEBP_MAX ],
			Format::Avif => [ Tuning::AVIF_MIN, Tuning::AVIF_MAX ],
		};
		$hi = $max;

		[ $ref, $w, $h ] = $this->encoder->luma( $source, Tuning::LUMA_WIDTH );
		$tmp             = rtrim( $this->tmpDir, '/\\' ) . '/i2w-tune-' . bin2hex( random_bytes( 6 ) ) . '.' . $format->extension();

		$encodes = 0;
		try {
			while ( $lo < $hi && $encodes < Tuning::MAX_ENCODES ) {
				$mid = intdiv( $lo + $hi, 2 );
				$this->encoder->encode( $source, $tmp, $format, $mid );
				++$encodes;
				[ $out ] = $this->encoder->luma( $tmp, Tuning::LUMA_WIDTH );
				if ( Ssim::compare( $ref, $out, $w, $h ) >= Tuning::SSIM_TARGET ) {
					$hi = $mid;
				} else {
					$lo = $mid + 1;
				}
			}
		} finally {
			if ( is_file( $tmp ) ) {
				unlink( $tmp );
			}
		}

		return $hi;
	}
}
