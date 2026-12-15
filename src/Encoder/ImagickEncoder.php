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

	public function encode( string $source, string $dest, Format $format, int $quality, bool $lossless = false ): int {
		return AtomicWriter::write(
			$dest,
			function ( string $tmp ) use ( $source, $format, $quality, $lossless ): void {
				$im = $this->open( $source );
				try {
					$im->autoOrient();
					if ( [] !== $im->getImageProfiles( 'icc', false ) ) {
						$im->transformImageColorspace( \Imagick::COLORSPACE_SRGB );
					}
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
			$height = max( 1, (int) round( $im->getImageHeight() * $width / max( 1, $im->getImageWidth() ) ) );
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

	public function dimensions( string $file ): array {
		$size = @getimagesize( $file );
		if ( false === $size ) {
			throw new EncodeException( 'Could not read the image size.' );
		}
		return [ $size[0], $size[1] ];
	}

	private function open( string $file ): \Imagick {
		if ( ! is_file( $file ) ) {
			throw new EncodeException( 'The source image does not exist.' );
		}
		try {
			$im = new \Imagick();
			$im->readImage( $file );
			return $im;
		} catch ( \ImagickException $e ) {
			throw new EncodeException( 'Could not read the image: ' . $e->getMessage(), 0, $e );
		}
	}
}
