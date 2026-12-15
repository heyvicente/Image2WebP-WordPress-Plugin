<?php
/**
 * What this server can encode.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Encoder;

use Image2WebP\Format;

final class Capabilities {

	/**
	 * @param 'imagick'|'gd'|null $engine  Chosen engine, or null when none can write WebP.
	 * @param list<Format>        $formats Formats that engine can write.
	 */
	public function __construct(
		public readonly ?string $engine,
		public readonly array $formats
	) {
	}

	public static function detect(): self {
		if ( class_exists( \Imagick::class ) ) {
			try {
				$list = array_map( 'strtoupper', \Imagick::queryFormats() );
			} catch ( \Throwable ) {
				$list = [];
			}
			if ( in_array( 'WEBP', $list, true ) ) {
				$formats = [ Format::Webp ];
				if ( in_array( 'AVIF', $list, true ) && self::imagickWritesAvif() ) {
					$formats[] = Format::Avif;
				}
				return new self( 'imagick', $formats );
			}
		}

		if ( function_exists( 'imagetypes' ) && ( imagetypes() & IMG_WEBP ) ) {
			$formats = [ Format::Webp ];
			if ( function_exists( 'imageavif' ) && defined( 'IMG_AVIF' ) && ( imagetypes() & IMG_AVIF ) ) {
				$formats[] = Format::Avif;
			}
			return new self( 'gd', $formats );
		}

		return new self( null, [] );
	}

	/**
	 * Imagick can list AVIF as a format while lacking an encoder for it, so try one pixel.
	 */
	private static function imagickWritesAvif(): bool {
		try {
			$im = new \Imagick();
			$im->newImage( 1, 1, 'white' );
			$im->setImageFormat( 'avif' );
			return '' !== $im->getImageBlob();
		} catch ( \Throwable ) {
			return false;
		}
	}

	public function supports( Format $f ): bool {
		return in_array( $f, $this->formats, true );
	}

	public function canTune(): bool {
		return 'imagick' === $this->engine;
	}
}
