<?php
/**
 * Reads just enough of a PNG to choose how to convert it.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Conversion;

final class PngInspector {

	private const SIGNATURE = "\x89PNG\r\n\x1a\n";

	/** Largest truecolor image we will decode to count colours. */
	private const MAX_COUNT_PIXELS = 4000000;

	/** An animation control chunk (acTL) appears before the first IDAT. */
	public static function isAnimated( string $path ): bool {
		foreach ( self::chunks( $path ) as [ $type ] ) {
			if ( 'acTL' === $type ) {
				return true;
			}
			if ( 'IDAT' === $type ) {
				return false;
			}
		}
		return false;
	}

	/** Has transparency, or no more than 256 colours: logos, icons, screenshots. */
	public static function isFlatGraphic( string $path ): bool {
		$colorType = null;
		$bitDepth  = 8;
		$width     = 0;
		$height    = 0;
		foreach ( self::chunks( $path ) as [ $type, $data ] ) {
			if ( 'IHDR' === $type && 13 === strlen( $data ) ) {
				$u         = unpack( 'Nw/Nh/Cdepth/Ctype', $data );
				$width     = (int) $u['w'];
				$height    = (int) $u['h'];
				$bitDepth  = (int) $u['depth'];
				$colorType = (int) $u['type'];
			} elseif ( 'tRNS' === $type ) {
				return true;
			} elseif ( 'IDAT' === $type ) {
				break;
			}
		}
		if ( null === $colorType ) {
			return false;
		}
		if ( in_array( $colorType, [ 3, 4, 6 ], true ) ) {
			return true;
		}
		if ( 0 === $colorType ) {
			return $bitDepth <= 8;
		}
		return $width * $height <= self::MAX_COUNT_PIXELS && self::fewColours( $path, $width, $height );
	}

	private static function fewColours( string $path, int $width, int $height ): bool {
		if ( ! function_exists( 'imagecreatefrompng' ) ) {
			return false;
		}
		$im = @imagecreatefrompng( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $im ) {
			return false;
		}
		$seen = [];
		for ( $y = 0; $y < $height; $y++ ) {
			for ( $x = 0; $x < $width; $x++ ) {
				$seen[ imagecolorat( $im, $x, $y ) ] = true;
				if ( count( $seen ) > 256 ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Yields [type, data] per chunk until IDAT (data is empty for IDAT and for large chunks).
	 *
	 * @return \Generator<int, array{0:string,1:string}>
	 */
	private static function chunks( string $path ): \Generator {
		$h = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $h ) {
			return;
		}
		try {
			if ( fread( $h, 8 ) !== self::SIGNATURE ) {
				return;
			}
			while ( true ) {
				$head = fread( $h, 8 );
				if ( false === $head || 8 !== strlen( $head ) ) {
					return;
				}
				$u    = unpack( 'Nlen/a4type', $head );
				$len  = (int) $u['len'];
				$type = (string) $u['type'];
				if ( 'IDAT' === $type ) {
					yield [ $type, '' ];
					return;
				}
				if ( $len > 65536 ) {
					fseek( $h, $len + 4, SEEK_CUR );
					yield [ $type, '' ];
					continue;
				}
				$data = $len > 0 ? (string) fread( $h, $len ) : '';
				fseek( $h, 4, SEEK_CUR ); // CRC.
				yield [ $type, $data ];
			}
		} finally {
			fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
	}
}
