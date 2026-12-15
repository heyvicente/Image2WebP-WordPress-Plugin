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

	public const OPTION = 'i2w_capabilities';

	/**
	 * @param 'imagick'|'gd'|null          $engine  Engine for WebP (and for tuning), or null when none can write WebP.
	 * @param list<Format>                 $formats Every format some engine can write.
	 * @param array<string, 'imagick'|'gd'> $engines Engine per Format value; defaults to $engine for every format.
	 */
	public function __construct(
		public readonly ?string $engine,
		public readonly array $formats,
		public readonly array $engines = []
	) {
	}

	/**
	 * Detection result stored in an option, so the probe only runs when the server changes.
	 *
	 * @param (callable():self)|null $detector Replaces detect(); for tests.
	 */
	public static function cached( ?callable $detector = null ): self {
		$fingerprint = self::fingerprint();
		$stored      = get_option( self::OPTION );

		if ( is_array( $stored ) && ( $stored['fingerprint'] ?? null ) === $fingerprint ) {
			$formats = [];
			foreach ( (array) ( $stored['engines'] ?? [] ) as $value => $engine ) {
				$format = Format::tryFrom( (string) $value );
				if ( null !== $format ) {
					$formats[] = $format;
				}
			}
			return new self( $stored['engine'] ?? null, $formats, (array) ( $stored['engines'] ?? [] ) );
		}

		$found = null === $detector ? self::detect() : $detector();
		update_option(
			self::OPTION,
			[
				'fingerprint' => $fingerprint,
				'engine'      => $found->engine,
				'engines'     => $found->engines(),
			],
			true
		);
		return $found;
	}

	private static function fingerprint(): string {
		$imagick = class_exists( \Imagick::class ) ? (string) ( \Imagick::getVersion()['versionString'] ?? '' ) : '';
		$gd      = function_exists( 'gd_info' ) ? wp_json_encode( gd_info() ) : '';
		return md5( PHP_VERSION . '|' . $imagick . '|' . $gd );
	}

	/**
	 * @return array<string, string> Engine per Format value.
	 */
	public function engines(): array {
		$map = [];
		foreach ( $this->formats as $format ) {
			$engine = $this->engineFor( $format );
			if ( null !== $engine ) {
				$map[ $format->value ] = $engine;
			}
		}
		return $map;
	}

	public function engineFor( Format $f ): ?string {
		if ( [] === $this->engines ) {
			return in_array( $f, $this->formats, true ) ? $this->engine : null;
		}
		return $this->engines[ $f->value ] ?? null;
	}

	public static function detect(): self {
		$imagick = self::imagickFormats();
		$gd      = self::gdFormats();

		$engines = [];
		foreach ( Format::cases() as $format ) {
			if ( in_array( $format, $imagick, true ) ) {
				$engines[ $format->value ] = 'imagick';
			} elseif ( in_array( $format, $gd, true ) ) {
				$engines[ $format->value ] = 'gd';
			}
		}

		$formats = [];
		foreach ( array_keys( $engines ) as $value ) {
			$formats[] = Format::from( $value );
		}

		return new self( $engines[ Format::Webp->value ] ?? null, $formats, $engines );
	}

	/** @return list<Format> */
	private static function imagickFormats(): array {
		if ( ! class_exists( \Imagick::class ) ) {
			return [];
		}
		try {
			$list = array_map( 'strtoupper', \Imagick::queryFormats() );
		} catch ( \Throwable ) {
			return [];
		}
		$formats = [];
		if ( in_array( 'WEBP', $list, true ) ) {
			$formats[] = Format::Webp;
		}
		if ( in_array( 'AVIF', $list, true ) && self::imagickWritesAvif() ) {
			$formats[] = Format::Avif;
		}
		return $formats;
	}

	/** @return list<Format> */
	private static function gdFormats(): array {
		if ( ! function_exists( 'imagetypes' ) ) {
			return [];
		}
		$formats = [];
		if ( imagetypes() & IMG_WEBP ) {
			$formats[] = Format::Webp;
		}
		if ( function_exists( 'imageavif' ) && defined( 'IMG_AVIF' ) && ( imagetypes() & IMG_AVIF ) ) {
			$formats[] = Format::Avif;
		}
		return $formats;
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
		return null !== $this->engineFor( $f );
	}

	public function canTune(): bool {
		return 'imagick' === $this->engine;
	}
}
