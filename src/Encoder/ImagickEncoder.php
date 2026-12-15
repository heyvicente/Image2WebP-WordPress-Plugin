<?php
/**
 * Imagick encoder.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages are stored as plain text, never echoed raw.

namespace Image2WebP\Encoder;

use Image2WebP\Format;

final class ImagickEncoder implements Encoder {

	use EncoderSupport;

	public function encode( string $source, string $dest, Format $format, int $quality, bool $lossless = false ): int {
		return AtomicWriter::write(
			$dest,
			function ( string $tmp ) use ( $source, $format, $quality, $lossless ): void {
				$im = $this->open( $source );
				try {
					$im->autoOrient();
					$this->toSrgb( $im );
					$im->stripImage();
					$im->setImageFormat( $format->value );
					$im->setImageCompressionQuality( $quality );
					if ( $lossless && Format::Webp === $format ) {
						$im->setOption( 'webp:lossless', 'true' );
					}
					$im->writeImage( $format->value . ':' . $tmp );
				} catch ( \ImagickException $e ) {
					throw new EncodeException( $e->getMessage(), 0, $e );
				} finally {
					$im->clear();
				}
			}
		);
	}

	public function luma( string $file, int $width ): array {
		$im = $this->open( $file );
		try {
			$im->autoOrient();
			$height = self::scaledHeight( $im->getImageWidth(), $im->getImageHeight(), $width );
			$im->resizeImage( $width, $height, \Imagick::FILTER_TRIANGLE, 1 );
			$im->setImageType( \Imagick::IMGTYPE_GRAYSCALE );
			$pixels = $im->exportImagePixels( 0, 0, $width, $height, 'I', \Imagick::PIXEL_CHAR );
			return [ array_values( $pixels ), $width, $height ];
		} catch ( \ImagickException $e ) {
			throw new EncodeException( $e->getMessage(), 0, $e );
		} finally {
			$im->clear();
		}
	}

	/**
	 * Converts pixels to sRGB, using the embedded profile when there is one, so
	 * stripping the profile afterwards does not change how colours look.
	 */
	private function toSrgb( \Imagick $im ): void {
		$profiles = $im->getImageProfiles( 'icc', true );
		$icc      = $profiles['icc'] ?? '';

		if ( '' !== $icc && ! str_contains( substr( $icc, 0, 1024 ), 'sRGB' ) ) {
			$srgb = (string) file_get_contents( __DIR__ . '/srgb.icc' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$im->profileImage( 'icc', $srgb );
		} elseif ( \Imagick::COLORSPACE_CMYK === $im->getImageColorspace() ) {
			$im->transformImageColorspace( \Imagick::COLORSPACE_SRGB );
		}
	}

	private function open( string $file ): \Imagick {
		self::requireFile( $file );
		try {
			$im = new \Imagick();
			$im->readImage( $file );
			return $im;
		} catch ( \ImagickException $e ) {
			throw new EncodeException( 'Could not read the image: ' . $e->getMessage(), 0, $e );
		}
	}
}
