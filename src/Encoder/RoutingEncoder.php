<?php
/**
 * Sends each format to the engine that can write it.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Encoder;

use Image2WebP\Format;

final class RoutingEncoder implements Encoder {

	/**
	 * @param Encoder                $primary   Handles luma(), dimensions() and unrouted formats (the WebP engine).
	 * @param array<string, Encoder> $by_format Encoder per Format value.
	 */
	public function __construct(
		private readonly Encoder $primary,
		private readonly array $by_format
	) {
	}

	public function encode( string $source, string $dest, Format $format, int $quality, bool $lossless = false ): int {
		$encoder = $this->by_format[ $format->value ] ?? null;
		if ( null === $encoder ) {
			throw new EncodeException( 'This server cannot write that image format.' );
		}
		return $encoder->encode( $source, $dest, $format, $quality, $lossless );
	}

	public function luma( string $file, int $width ): array {
		return $this->primary->luma( $file, $width );
	}

	public function dimensions( string $file ): array {
		return $this->primary->dimensions( $file );
	}
}
