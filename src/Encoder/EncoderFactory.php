<?php
/**
 * Picks the encoder for the detected engines.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Encoder;

use Image2WebP\Format;

final class EncoderFactory {

	/**
	 * @throws EncodeException When the server has no usable engine.
	 */
	public static function make( Capabilities $c ): Encoder {
		$primary = self::engine( $c->engine );

		$by_format = [];
		foreach ( $c->formats as $format ) {
			$by_format[ $format->value ] = self::engine( $c->engineFor( $format ) );
		}

		foreach ( $by_format as $encoder ) {
			if ( $encoder::class !== $primary::class ) {
				return new RoutingEncoder( $primary, $by_format );
			}
		}
		return $primary;
	}

	private static function engine( ?string $name ): Encoder {
		return match ( $name ) {
			'imagick' => new ImagickEncoder(),
			'gd'      => new GdEncoder(),
			default   => throw new EncodeException( 'This server cannot create WebP images.' ),
		};
	}
}
