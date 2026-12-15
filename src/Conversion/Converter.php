<?php
/**
 * Converts one attachment (main file and every size) to WebP/AVIF siblings.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Conversion;

use Image2WebP\Delivery\CachePurger;
use Image2WebP\Encoder\Capabilities;
use Image2WebP\Encoder\EncodeException;
use Image2WebP\Encoder\Encoder;
use Image2WebP\Format;
use Image2WebP\Settings;
use Image2WebP\Sizing\ExtraSizes;

final class Converter {

	private const SETTLED = [ 'converted', 'kept-original', 'foreign' ];

	/** A forced re-encode deleted a copy that pages were serving: purge the page caches after this image. */
	private bool $deletedLive = false;

	public function __construct(
		private readonly Encoder $encoder,
		private readonly Capabilities $caps,
		private readonly ?QualityTuner $tuner,
		private readonly ?Settings $settings = null,
		private readonly ?Stats $stats = null
	) {}

	public function convert( int $attachmentId ): Record {
		$r = Record::load( $attachmentId );

		$force = $r->force;
		if ( 'failed' === $r->state && ! $force ) {
			return $r;
		}
		if ( $force ) {
			$r->attempts = 0;
		}
		$r->force          = false;
		$this->deletedLive = false;

		$mime = (string) get_post_mime_type( $attachmentId );
		$path = (string) get_attached_file( $attachmentId );
		if ( ! in_array( $mime, [ 'image/jpeg', 'image/png' ], true ) || '' === $path ) {
			return $this->finish( $r );
		}
		if ( 'image/png' === $mime && is_file( $path ) && PngInspector::isAnimated( $path ) ) {
			return $this->finish( $r );
		}

		/** @var array<string,mixed> $meta */
		$meta = wp_get_attachment_metadata( $attachmentId );
		$meta = is_array( $meta ) ? $meta : [];
		$dir  = dirname( $path );
		$work = $this->workList( $path, $meta );

		$r->sourceFile = basename( $path );
		$r->error      = null;

		$formats = ( $this->settings ?? new Settings() )->enabledFormats( $this->caps );
		$backfill = false;
		try {
			$backfill = [] !== ExtraSizes::missing( $attachmentId, $r->extraSizesTried );
		} catch ( \Throwable ) {
			$backfill = false;
		}
		wp_raise_memory_limit( 'image' );
		if ( $backfill ) {
			// An original too big to decode only skips the backfill, never the real conversion.
			$source = ExtraSizes::sourceInfo( $attachmentId );
			if ( null === $source || ! MemoryGuard::fits( $source[1], $source[2], MemoryGuard::available() ) ) {
				$backfill = false;
			}
		}
		if ( ! $backfill && ! $this->needsWork( $r, $work, $formats, $force, $dir ) ) {
			return $this->finish( $r );
		}
		foreach ( array_keys( $work ) as $filename ) {
			$dims = $this->dimensions( $meta, $filename, $path );
			if ( ! MemoryGuard::fits( $dims[0], $dims[1], MemoryGuard::available() ) ) {
				++$r->attempts;
				return $this->fail( $r, 'not enough memory' );
			}
		}

		// Count the attempt before encoding, so a fatal or timeout mid-encode still uses one up.
		++$r->attempts;
		$r->state = $r->attempts >= Record::MAX_ATTEMPTS ? 'failed' : 'pending';
		$r->save();

		if ( $backfill ) {
			// After the memory check and the counted attempt, so a fatal here cannot loop forever.
			try {
				// Recorded first, so a size that can never be made (or that crashes) is tried once only.
				$skip               = $r->extraSizesTried;
				$r->extraSizesTried = array_values( array_unique( array_merge( $skip, ExtraSizes::missing( $attachmentId, $skip ) ) ) );
				$r->save();
				$created            = ExtraSizes::ensureFor( $attachmentId, $skip );
				if ( [] !== $created ) {
					$r->extraSizes = array_values( array_unique( array_merge( $r->extraSizes, $created ) ) );
					$meta          = wp_get_attachment_metadata( $attachmentId );
					$meta          = is_array( $meta ) ? $meta : [];
					$work          = $this->workList( $path, $meta );
					$r->save();
				}
			} catch ( \Throwable ) {
				// A missing extra size must never stop the real conversion.
				unset( $created );
			}
		}

		$failures = [];
		$quality  = [];

		foreach ( $formats as $format ) {
			foreach ( $work as $filename => $width ) {
				$source = $dir . '/' . $filename;
				$dest   = $source . '.' . $format->extension();
				$entry  = $r->files[ $filename ][ $format->value ] ?? null;
				if ( $this->settled( $entry, $force, $dest ) ) {
					continue;
				}

				$sourceBytes = is_file( $source ) ? (int) filesize( $source ) : 0;
				if ( file_exists( $dest ) && ! $r->hasOutput( $filename, $format ) ) {
					$r->files[ $filename ][ $format->value ] = [
						'state'        => 'foreign',
						'bytes'        => (int) filesize( $dest ),
						'source_bytes' => $sourceBytes,
					];
					$r->save();
					continue;
				}

				try {
					$quality[ $format->value ] ??= $this->baseQuality( $r, $format, $work, $dir, $meta, $path, $force );
					$q    = min( 100, $quality[ $format->value ] + ( $width > 0 && $width <= Tuning::SMALL_WIDTH ? Tuning::SMALL_BUMP : 0 ) );
					$flat = Format::Webp === $format && 'image/png' === $mime && PngInspector::isFlatGraphic( $source );
					$this->convertFile( $r, $source, $dest, $filename, $format, $q, $flat, $sourceBytes );
				} catch ( \Throwable $e ) {
					$failures[] = $e->getMessage();
					if ( $r->hasOutput( $filename, $format ) && is_file( $dest ) ) {
						// A forced re-encode failed: the old output is still ours and still served.
						$r->files[ $filename ][ $format->value ] = $entry;
					} else {
						$r->files[ $filename ][ $format->value ] = [
							'state'        => 'failed',
							'bytes'        => 0,
							'source_bytes' => $sourceBytes,
						];
					}
				}
				$r->save();
			}
		}

		if ( $this->deletedLive ) {
			$this->deletedLive = false;
			CachePurger::maybePurge( true ); // Cached pages point at the deleted copy; once per image, not per file.
		}
		if ( [] !== $failures ) {
			return $this->fail( $r, $failures[0] );
		}
		return $this->finish( $r );
	}

	/**
	 * Whether a file needs no work in this run. Another optimiser's copy ("foreign") is left alone only while
	 * it is still there: once it is gone, the file gets our own copy (one stat, during conversion only).
	 *
	 * @param array{state:string, bytes:int, source_bytes:int}|null $entry
	 */
	private function settled( ?array $entry, bool $force, string $dest ): bool {
		$state = $entry['state'] ?? null;
		if ( 'foreign' === $state ) {
			return file_exists( $dest );
		}
		return in_array( $state, self::SETTLED, true ) && ! $force;
	}

	/**
	 * @param array<string,mixed> $meta
	 * @return array<string,int> Filename => width from metadata (0 when unknown).
	 */
	private function workList( string $path, array $meta ): array {
		$work                  = [];
		$work[ basename( $path ) ] = (int) ( $meta['width'] ?? 0 );
		foreach ( (array) ( $meta['sizes'] ?? [] ) as $size ) {
			$file = (string) ( $size['file'] ?? '' );
			if ( '' !== $file && ! isset( $work[ $file ] ) ) {
				$work[ $file ] = (int) ( $size['width'] ?? 0 );
			}
		}
		return $work;
	}

	/**
	 * @param array<string,mixed> $meta
	 * @return array{0:int,1:int}
	 */
	private function dimensions( array $meta, string $filename, string $mainPath ): array {
		if ( basename( $mainPath ) === $filename ) {
			return [ (int) ( $meta['width'] ?? 0 ), (int) ( $meta['height'] ?? 0 ) ];
		}
		foreach ( (array) ( $meta['sizes'] ?? [] ) as $size ) {
			if ( ( $size['file'] ?? null ) === $filename ) {
				return [ (int) ( $size['width'] ?? 0 ), (int) ( $size['height'] ?? 0 ) ];
			}
		}
		return [ 0, 0 ];
	}

	/**
	 * Tuned (or fixed) quality for a format, recorded once per attachment.
	 *
	 * @param array<string,int>   $work
	 * @param array<string,mixed> $meta
	 */
	private function baseQuality( Record $r, Format $format, array $work, string $dir, array $meta, string $mainPath, bool $force ): int {
		if ( isset( $r->quality[ $format->value ] ) && ! $force ) {
			return $r->quality[ $format->value ];
		}
		$fixed = Format::Webp === $format ? Tuning::WEBP_FIXED : Tuning::AVIF_FIXED;
		$q     = $fixed;
		if ( null !== $this->tuner ) {
			$best = null;
			$gap  = PHP_INT_MAX;
			foreach ( $work as $filename => $width ) {
				if ( $width > 0 && abs( $width - Tuning::REFERENCE_WIDTH ) < $gap ) {
					$gap  = abs( $width - Tuning::REFERENCE_WIDTH );
					$best = $filename;
				}
			}
			try {
				$q = $this->tuner->tune( $dir . '/' . ( $best ?? basename( $mainPath ) ), $format );
			} catch ( \Throwable ) {
				$q = $fixed;
			}
		}
		$r->quality[ $format->value ] = $q;
		return $q;
	}

	/** Deletes temp files a crashed encode left behind; the age limit keeps a live writer safe. */
	private function sweepOrphans( string $dest ): void {
		$pattern = addcslashes( $dest, '*?[]{}\\' ) . '.i2w-*';
		foreach ( glob( $pattern ) ?: [] as $orphan ) {
			if ( is_file( $orphan ) && filemtime( $orphan ) < time() - 600 ) {
				wp_delete_file( $orphan );
			}
		}
	}

	/**
	 * @throws EncodeException When encoding fails.
	 */
	private function convertFile( Record $r, string $source, string $dest, string $filename, Format $format, int $q, bool $flat, int $sourceBytes ): void {
		$wasOurs   = $r->hasOutput( $filename, $format );
		$candidate = [];
		$unique    = bin2hex( random_bytes( 4 ) ); // Two processes never share a temp file.
		$this->sweepOrphans( $dest );
		try {
			$lossy       = $dest . '.i2w-lossy-' . $unique;
			$candidate[] = $lossy;
			$best        = $lossy;
			$bytes       = $this->encoder->encode( $source, $lossy, $format, $q );

			if ( $flat ) {
				$lossless    = $dest . '.i2w-lossless-' . $unique;
				$candidate[] = $lossless;
				try {
					$llBytes = $this->encoder->encode( $source, $lossless, $format, $q, true );
					if ( $llBytes < $bytes ) {
						$best  = $lossless;
						$bytes = $llBytes;
					}
				} catch ( EncodeException ) {
					$best = $lossy; // Lossless failed; the lossy result stands.
				}
			}

			if ( $bytes >= $sourceBytes ) {
				if ( $wasOurs && is_file( $dest ) ) {
					wp_delete_file( $dest );
					$this->deletedLive = true;
				}
				$r->files[ $filename ][ $format->value ] = [
					'state'        => 'kept-original',
					'bytes'        => $bytes,
					'source_bytes' => $sourceBytes,
				];
				return;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			if ( ! @rename( $best, $dest ) ) {
				throw new EncodeException( 'Could not move the finished image into place.' );
			}
			$r->files[ $filename ][ $format->value ] = [
				'state'        => 'converted',
				'bytes'        => $bytes,
				'source_bytes' => $sourceBytes,
			];
			if ( ! $wasOurs ) {
				( $this->stats ?? new Stats() )->add( $sourceBytes, $bytes );
			}
		} finally {
			foreach ( $candidate as $file ) {
				if ( is_file( $file ) ) {
					wp_delete_file( $file );
				}
			}
		}
	}

	/**
	 * @param array<string,int> $work
	 * @param list<Format>      $formats
	 */
	private function needsWork( Record $r, array $work, array $formats, bool $force, string $dir ): bool {
		foreach ( $formats as $format ) {
			foreach ( array_keys( $work ) as $filename ) {
				$entry = $r->files[ $filename ][ $format->value ] ?? null;
				if ( ! $this->settled( $entry, $force, $dir . '/' . $filename . '.' . $format->extension() ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Records a failed run; the caller has already counted the attempt. */
	private function fail( Record $r, string $message ): Record {
		$r->error = $message;
		$r->state = $r->attempts >= Record::MAX_ATTEMPTS ? 'failed' : 'pending';
		$r->save();
		return $r;
	}

	private function finish( Record $r ): Record {
		$r->state    = 'done';
		$r->attempts = 0;
		$r->error    = null;
		$r->force = false;
		$r->save();
		do_action( 'i2w_attachment_converted', $r->id, $r );
		return $r;
	}
}
