<?php
/**
 * Encoder contract.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Encoder;

use Image2WebP\Format;

interface Encoder {

	/**
	 * Encodes $source into $dest atomically.
	 *
	 * @return int Bytes written.
	 * @throws EncodeException When the source cannot be read or encoded.
	 */
	public function encode( string $source, string $dest, Format $format, int $quality, bool $lossless = false ): int;

	/**
	 * Grayscale pixels (0-255) of the image resized to $width.
	 *
	 * @return array{0: list<int>, 1: int, 2: int} Pixels, width, height.
	 * @throws EncodeException When the file cannot be read.
	 */
	public function luma( string $file, int $width ): array;

	/**
	 * @return array{0:int,1:int} Width and height.
	 * @throws EncodeException When the file cannot be read.
	 */
	public function dimensions( string $file ): array;
}
