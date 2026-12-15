<?php
/**
 * Logic shared by the Imagick and GD encoders.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Encoder;

trait EncoderSupport {

	/**
	 * @return array{0:int,1:int} Width and height.
	 * @throws EncodeException When the file cannot be read.
	 */
	public function dimensions( string $file ): array {
		$size = @getimagesize( $file );
		if ( false === $size ) {
			throw new EncodeException( 'Could not read the image size.' );
		}
		return [ $size[0], $size[1] ];
	}

	private static function requireFile( string $file ): void {
		if ( ! is_file( $file ) ) {
			throw new EncodeException( 'The source image does not exist.' );
		}
	}

	private static function scaledHeight( int $width, int $height, int $target_width ): int {
		return max( 1, (int) round( $height * $target_width / max( 1, $width ) ) );
	}
}
