<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Integration\Conversion;

use Image2WebP\Encoder\Encoder;
use Image2WebP\Format;

/** Wraps a real encoder and records every encode() call. */
final class SpyEncoder implements Encoder {

	/** @var list<array{source:string, format:string, quality:int, lossless:bool}> */
	public array $calls = [];

	public function __construct( private readonly Encoder $inner ) {}

	public function encode( string $source, string $dest, Format $format, int $quality, bool $lossless = false ): int {
		$this->calls[] = [
			'source'   => basename( $source ),
			'format'   => $format->value,
			'quality'  => $quality,
			'lossless' => $lossless,
		];
		return $this->inner->encode( $source, $dest, $format, $quality, $lossless );
	}

	public function luma( string $file, int $width ): array {
		return $this->inner->luma( $file, $width );
	}

	public function dimensions( string $file ): array {
		return $this->inner->dimensions( $file );
	}
}
