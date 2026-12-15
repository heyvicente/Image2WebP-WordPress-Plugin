<?php
/**
 * Picks the encoder for the detected engine.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Encoder;

final class EncoderFactory {

	/**
	 * @throws EncodeException When the server has no usable engine.
	 */
	public static function make( Capabilities $c ): Encoder {
		return match ( $c->engine ) {
			'imagick' => new ImagickEncoder(),
			'gd'      => new GdEncoder(),
			default   => throw new EncodeException( 'This server cannot create WebP images.' ),
		};
	}
}
