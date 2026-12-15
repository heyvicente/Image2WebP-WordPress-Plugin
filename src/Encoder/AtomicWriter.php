<?php
/**
 * Atomic file writes: temp file, then rename.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages are stored as plain text, never echoed raw.

namespace Image2WebP\Encoder;

final class AtomicWriter {

	/**
	 * Lets $write_to_path write to a temp path, then moves it onto $dest.
	 *
	 * @param callable(string):mixed $write_to_path Receives the temp path.
	 * @return int Size of the written file in bytes.
	 * @throws EncodeException On any failure; no temp or dest file is left behind.
	 */
	public static function write( string $dest, callable $write_to_path ): int {
		$tmp = $dest . '.tmp-' . bin2hex( random_bytes( 4 ) );

		try {
			$write_to_path( $tmp );
			clearstatcache( true, $tmp );
			$size = is_file( $tmp ) ? filesize( $tmp ) : false;
			if ( false === $size || 0 === $size ) {
				throw new EncodeException( 'The encoder produced no output.' );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			if ( ! @rename( $tmp, $dest ) ) {
				throw new EncodeException( 'Could not move the finished image into place.' );
			}
			return $size;
		} catch ( \Throwable $e ) {
			if ( is_file( $tmp ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				@unlink( $tmp );
			}
			if ( $e instanceof EncodeException ) {
				throw $e;
			}
			throw new EncodeException( $e->getMessage(), 0, $e );
		}
	}
}
