<?php
/**
 * GD encoder.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Encoder;

use Image2WebP\Format;

final class GdEncoder implements Encoder {

	public function encode( string $source, string $dest, Format $format, int $quality, bool $lossless = false ): int {
		return AtomicWriter::write(
			$dest,
			function ( string $tmp ) use ( $source, $format, $quality, $lossless ): void {
				$img = $this->load( $source );
				imagepalettetotruecolor( $img );
				imagealphablending( $img, false );
				imagesavealpha( $img, true );

				$ok = match ( $format ) {
					Format::Webp => imagewebp( $img, $tmp, $lossless ? 101 : $quality ),
					Format::Avif => imageavif( $img, $tmp, $quality ),
				};
				if ( ! $ok ) {
					throw new EncodeException( 'GD could not write the image.' );
				}
			}
		);
	}

	public function luma( string $file, int $width ): array {
		$img    = $this->load( $file );
		$scaled = imagescale( $img, $width, max( 1, (int) round( imagesy( $img ) * $width / max( 1, imagesx( $img ) ) ) ), IMG_BILINEAR_FIXED );
		if ( false === $scaled ) {
			throw new EncodeException( 'GD could not resize the image.' );
		}
		$w      = imagesx( $scaled );
		$h      = imagesy( $scaled );
		$pixels = [];
		for ( $y = 0; $y < $h; $y++ ) {
			for ( $x = 0; $x < $w; $x++ ) {
				$rgb      = imagecolorat( $scaled, $x, $y );
				$pixels[] = (int) round( 0.299 * ( ( $rgb >> 16 ) & 0xFF ) + 0.587 * ( ( $rgb >> 8 ) & 0xFF ) + 0.114 * ( $rgb & 0xFF ) );
			}
		}
		return [ $pixels, $w, $h ];
	}

	public function dimensions( string $file ): array {
		$size = @getimagesize( $file );
		if ( false === $size ) {
			throw new EncodeException( 'Could not read the image size.' );
		}
		return [ $size[0], $size[1] ];
	}

	private function load( string $file ): \GdImage {
		if ( ! is_file( $file ) ) {
			throw new EncodeException( 'The source image does not exist.' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$data = file_get_contents( $file );
		$img  = false === $data ? false : @imagecreatefromstring( $data );
		if ( false === $img ) {
			throw new EncodeException( 'Could not read the image.' );
		}
		return $this->orient( $img, $file );
	}

	private function orient( \GdImage $img, string $file ): \GdImage {
		$o = self::exifOrientation( $file );

		if ( in_array( $o, [ 2, 4, 5, 7 ], true ) ) {
			imageflip( $img, 4 === $o ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL );
		}
		$angle = match ( $o ) {
			3       => 180,
			6, 7    => -90,
			8, 5    => 90,
			default => 0,
		};
		if ( 0 !== $angle ) {
			$rotated = imagerotate( $img, $angle, 0 );
			if ( false !== $rotated ) {
				return $rotated;
			}
		}
		return $img;
	}

	/**
	 * Reads the EXIF orientation (1-8) from a JPEG without the exif extension.
	 * Returns 1 for anything that is not a JPEG or has no orientation tag.
	 */
	private static function exifOrientation( string $file ): int {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$head = file_get_contents( $file, false, null, 0, 65536 );
		if ( false === $head || ! str_starts_with( $head, "\xFF\xD8" ) ) {
			return 1;
		}
		$pos = 2;
		$len = strlen( $head );
		while ( $pos + 4 <= $len && "\xFF" === $head[ $pos ] ) {
			$marker = ord( $head[ $pos + 1 ] );
			$size   = unpack( 'n', $head, $pos + 2 )[1];
			if ( 0xE1 === $marker && substr( $head, $pos + 4, 6 ) === "Exif\0\0" ) {
				return self::tiffOrientation( substr( $head, $pos + 10, max( 0, $size - 8 ) ) );
			}
			if ( 0xDA === $marker ) {
				break;
			}
			$pos += 2 + $size;
		}
		return 1;
	}

	private static function tiffOrientation( string $tiff ): int {
		if ( strlen( $tiff ) < 14 ) {
			return 1;
		}
		$little = str_starts_with( $tiff, 'II' );
		if ( ! $little && ! str_starts_with( $tiff, 'MM' ) ) {
			return 1;
		}
		$short = $little ? 'v' : 'n';
		$long  = $little ? 'V' : 'N';
		$ifd   = unpack( $long, $tiff, 4 )[1];
		if ( $ifd + 2 > strlen( $tiff ) ) {
			return 1;
		}
		$count = unpack( $short, $tiff, $ifd )[1];
		for ( $i = 0; $i < $count; $i++ ) {
			$entry = $ifd + 2 + $i * 12;
			if ( $entry + 12 > strlen( $tiff ) ) {
				break;
			}
			if ( 0x0112 === unpack( $short, $tiff, $entry )[1] ) {
				$value = unpack( $short, $tiff, $entry + 8 )[1];
				return $value >= 1 && $value <= 8 ? $value : 1;
			}
		}
		return 1;
	}
}
