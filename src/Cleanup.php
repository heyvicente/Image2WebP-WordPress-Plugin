<?php
/**
 * Removes everything the plugin made on this site: copies, extra sizes, the shadow folder, meta, options, events.
 *
 * Originals and WordPress's own size files are never touched. Resumable: each call works for about the
 * budget, an image's `_i2w` record is deleted last (so an interrupted image is picked up again), and the
 * site-wide data goes only after every image is done.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP;

use Image2WebP\Admin\Notices;
use Image2WebP\Conversion\Record;
use Image2WebP\Delivery\CachePurger;
use Image2WebP\Queue\Queue;
use Image2WebP\Queue\Runner;
use Image2WebP\Sizing\ExtraSizes;

final class Cleanup {

	/** Every option the plugin writes. */
	public const OPTIONS = [
		'i2w_mode',
		'i2w_avif',
		'i2w_paused',
		'i2w_stats',
		'i2w_generation',
		'i2w_last_purge',
		'i2w_lock',
		'i2w_capabilities',
		Lifecycle::FIRST_RUN,
		self::CURSOR,
	];

	/** Last attachment ID scanned for extra sizes on images without a record (resume point). */
	public const CURSOR = 'i2w_cleanup_cursor';

	/** Folder under uploads holding the stylesheet shadow copies. */
	public const DIR = 'image2webp';

	private const BATCH = 200;

	/** Size-name prefix of the plugin's extra sizes, as a serialized array key ("i2w-450" => array). */
	private const SIZE_LIKE = '%:"i2w-%";a:%';

	/**
	 * @param int $budgetSeconds Seconds to work; at least one image is handled per call.
	 * @return bool True when everything is gone.
	 */
	public static function run( int $budgetSeconds ): bool {
		$start = microtime( true );
		$out   = static fn(): bool => microtime( true ) - $start >= $budgetSeconds;

		wp_clear_scheduled_hook( Runner::HOOK );
		wp_clear_scheduled_hook( CachePurger::EVENT );

		$base = self::basedir();

		// Images with a record: their copies, extra sizes, then the record.
		$seen = [];
		do {
			$ids = array_values( array_diff( self::recorded( self::BATCH + count( $seen ) ), $seen ) );
			$ids = array_slice( $ids, 0, self::BATCH );
			foreach ( $ids as $id ) {
				$seen[] = $id; // A record that will not go away must not loop forever; finishRest() then reports it.
				self::cleanAttachment( $id, $base );
				if ( $out() ) {
					self::flushRuntime();
					return [] === self::recorded( 1 ) && self::finishRest( $start, $budgetSeconds, $base );
				}
			}
			self::flushRuntime(); // Each image fills the object cache.
		} while ( [] !== $ids );

		return self::finishRest( $start, $budgetSeconds, $base );
	}

	/** Images that still have a record to clean up. */
	public static function remaining(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = %s", Record::META ) );
	}

	/** Extra sizes on images without a record (e.g. never converted), then the site-wide data. */
	private static function finishRest( float $start, int $budgetSeconds, ?string $base ): bool {
		global $wpdb;

		$like = self::SIZE_LIKE;
		do {
			$cursor = (int) get_option( self::CURSOR, 0 );
			$ids    = array_map(
				'intval',
				(array) $wpdb->get_col(
					$wpdb->prepare(
						"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attachment_metadata' AND post_id > %d AND meta_value LIKE %s ORDER BY post_id ASC LIMIT %d",
						$cursor,
						$like,
						self::BATCH
					)
				)
			);
			foreach ( $ids as $id ) {
				self::cleanAttachment( $id, $base );
				$cursor = $id;
				if ( microtime( true ) - $start >= $budgetSeconds ) {
					update_option( self::CURSOR, $cursor, false );
					self::flushRuntime();
					return false;
				}
			}
			if ( [] !== $ids ) {
				update_option( self::CURSOR, $cursor, false ); // Once per batch.
			}
			self::flushRuntime();
		} while ( [] !== $ids );

		if ( self::remaining() > 0 ) {
			return false; // A record survived: keep the site-wide data so a later run can finish the job.
		}
		foreach ( [ Record::STATE_META, Queue::UPLOADING_SINCE ] as $key ) {
			delete_metadata( 'post', 0, $key, '', true );
		}
		delete_metadata( 'user', 0, Notices::DISMISSED_META, '', true );

		if ( null !== $base ) {
			self::removeTree( $base . '/' . self::DIR, $base );
		}

		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		foreach ( [ '_transient_i2w_', '_transient_timeout_i2w_', '_site_transient_i2w_', '_site_transient_timeout_i2w_' ] as $prefix ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
		}
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		wp_clear_scheduled_hook( Runner::HOOK );
		wp_clear_scheduled_hook( CachePurger::EVENT );

		// Cached pages still point at the deleted copies and extra sizes (core's srcset lists them too).
		CachePurger::purgeCaches();
		return true;
	}

	/** @return list<int> */
	private static function recorded( int $limit = self::BATCH ): array {
		global $wpdb;
		return array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY post_id ASC LIMIT %d", Record::META, $limit )
			)
		);
	}

	/** Deletes one image's recorded copies and extra sizes, then its meta (the record last). */
	private static function cleanAttachment( int $id, ?string $base ): void {
		$meta  = wp_get_attachment_metadata( $id, true );
		$meta  = is_array( $meta ) ? $meta : [];
		$file  = get_attached_file( $id, true );
		$dir   = is_string( $file ) && '' !== $file ? dirname( $file ) : null;
		$sizes = is_array( $meta['sizes'] ?? null ) ? $meta['sizes'] : [];

		if ( null !== $base && null !== $dir ) {
			self::deleteOurFiles( $id, $base, $dir, (string) $file, $meta, true );
		}

		// The extra sizes leave the metadata even when their files could not be reached.
		$changed = false;
		foreach ( array_keys( $sizes ) as $name ) {
			if ( self::isExtra( (string) $name ) ) {
				unset( $meta['sizes'][ $name ] );
				$changed = true;
			}
		}
		if ( $changed ) {
			$was                  = ExtraSizes::$updating;
			ExtraSizes::$updating = true; // Our own write: the plugin must not requeue the image.
			try {
				wp_update_attachment_metadata( $id, $meta );
			} finally {
				ExtraSizes::$updating = $was;
			}
		}

		// Their image-editor backups go too, so a later "Restore original" never points at a deleted file.
		$backups = get_post_meta( $id, '_wp_attachment_backup_sizes', true );
		if ( is_array( $backups ) ) {
			$kept = array_filter( $backups, static fn( $key ): bool => ! self::isExtraBackup( (string) $key ), ARRAY_FILTER_USE_KEY );
			if ( count( $kept ) !== count( $backups ) ) {
				[] === $kept ? delete_post_meta( $id, '_wp_attachment_backup_sizes' ) : update_post_meta( $id, '_wp_attachment_backup_sizes', $kept );
			}
		}

		delete_post_meta( $id, Record::STATE_META );
		delete_post_meta( $id, Queue::UPLOADING_SINCE );
		delete_post_meta( $id, Record::META );
	}

	/**
	 * `delete_attachment` (before core deletes the meta and WordPress's own files): deletes the image's WebP and
	 * AVIF copies and the temp files of a crashed encode. The extra size files themselves are left to core,
	 * which deletes every size in the metadata and every edit backup. Reads meta WordPress has already loaded
	 * for the deletion, plus one query when the image has a record: an attachment sharing the same file (a WPML
	 * or Polylang media translation) still shows those copies, so they stay and that attachment's record takes
	 * them over, so deleting it later removes them. Never throws.
	 */
	public static function onDeleteAttachment( $id ): void {
		global $wpdb;
		try {
			$id   = (int) $id;
			$base = self::basedir();
			$file = get_attached_file( $id, true );
			if ( $id <= 0 || null === $base || ! is_string( $file ) || '' === $file || ! metadata_exists( 'post', $id, Record::META ) ) {
				return;
			}
			$stored = (string) get_post_meta( $id, '_wp_attached_file', true );
			$twin   = '' === $stored ? null : $wpdb->get_var(
				$wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s AND post_id <> %d LIMIT 1", $stored, $id )
			);
			if ( null !== $twin ) {
				self::handOver( Record::load( $id ), (int) $twin );
				return;
			}
			$meta = wp_get_attachment_metadata( $id, true );
			self::deleteOurFiles( $id, $base, dirname( $file ), $file, is_array( $meta ) ? $meta : [], false );
		} catch ( \Throwable ) {
			return; // Deleting an image must always work; at worst a copy stays behind.
		}
	}

	/**
	 * Gives the copies a deleted image made to an attachment that shares its file, so they keep an owner.
	 * Writes every converted entry over one the twin has not converted itself (none, foreign, failed, ...);
	 * the twin's own converted entries and its queue state stay as they are.
	 */
	private static function handOver( Record $from, int $twin ): void {
		$to      = Record::load( $twin );
		$changed = false;
		foreach ( $from->files as $filename => $formats ) {
			foreach ( is_array( $formats ) ? $formats : [] as $value => $entry ) {
				if ( 'converted' === ( $entry['state'] ?? null ) && 'converted' !== ( $to->files[ $filename ][ $value ]['state'] ?? null ) ) {
					$to->files[ $filename ][ $value ] = $entry;
					$changed                         = true;
				}
			}
		}
		if ( $changed ) {
			$to->saveData();
		}
	}

	/**
	 * Deletes the copies listed in an image's record and, with $extraSizeFiles, the files of its extra sizes
	 * (current ones and those kept as image-editor backups). WordPress's own files (the original, the scaled
	 * copy, every size that is not ours and every backup that is not ours) are never deleted, even when a
	 * record or one of our sizes names them.
	 *
	 * @param array<string,mixed> $meta
	 */
	private static function deleteOurFiles( int $id, string $base, string $dir, string $file, array $meta, bool $extraSizeFiles ): void {
		$sizes     = is_array( $meta['sizes'] ?? null ) ? $meta['sizes'] : [];
		$protected = [ basename( $file ) ];
		$extra     = [];
		foreach ( [ $meta['file'] ?? '', $meta['original_image'] ?? '' ] as $name ) {
			if ( is_string( $name ) && '' !== $name ) {
				$protected[] = basename( $name );
			}
		}
		foreach ( $sizes as $name => $size ) {
			if ( is_array( $size ) && isset( $size['file'] ) ) {
				if ( self::isExtra( (string) $name ) ) {
					$extra[] = basename( (string) $size['file'] );
				} else {
					$protected[] = basename( (string) $size['file'] );
				}
			}
		}
		$backups = get_post_meta( $id, '_wp_attachment_backup_sizes', true );
		foreach ( is_array( $backups ) ? $backups : [] as $key => $size ) {
			if ( is_array( $size ) && isset( $size['file'] ) ) {
				if ( self::isExtraBackup( (string) $key ) ) {
					$extra[] = basename( (string) $size['file'] );
				} else {
					$protected[] = basename( (string) $size['file'] );
				}
			}
		}

		$record = Record::load( $id );
		foreach ( $record->ourFiles( $dir ) as $path ) {
			if ( ! in_array( basename( $path ), $protected, true ) ) {
				self::deleteFile( $path, $base );
			}
		}
		self::deleteTempFiles( $dir, $base, array_merge( array_map( 'strval', array_keys( $record->files ) ), $protected, $extra ) );

		if ( ! $extraSizeFiles ) {
			return;
		}
		foreach ( array_unique( $extra ) as $sizeFile ) {
			if ( '' !== $sizeFile && ! in_array( $sizeFile, $protected, true ) ) {
				self::deleteFile( $dir . '/' . $sizeFile, $base );
			}
		}
	}

	/**
	 * Deletes the temp files a fatal error or timeout mid-encode left next to these files: "<file>.webp.i2w-*"
	 * and "<file>.avif.i2w-*" (the encoder's own ".tmp-*" files sit behind those names too). One folder scan.
	 *
	 * @param list<string> $names Basenames of the image's files.
	 */
	private static function deleteTempFiles( string $dir, string $base, array $names ): void {
		$names = array_values( array_unique( array_filter( $names, static fn( string $n ): bool => '' !== $n && ! str_contains( $n, '/' ) && ! str_contains( $n, '\\' ) ) ) );
		if ( [] === $names ) {
			return;
		}
		$prefix = $names[0];
		foreach ( $names as $name ) {
			while ( '' !== $prefix && ! str_starts_with( $name, $prefix ) ) {
				$prefix = substr( $prefix, 0, -1 );
			}
		}
		$names = array_flip( $names );
		foreach ( glob( addcslashes( $dir . '/' . $prefix, '*?[]{}\\' ) . '*.i2w-*' ) ?: [] as $path ) {
			if ( 1 === preg_match( '~^(.+)\.([a-z]+)\.i2w-~', basename( $path ), $m ) && isset( $names[ $m[1] ] ) && null !== Format::tryFrom( $m[2] ) ) {
				self::deleteFile( $path, $base );
			}
		}
	}

	/**
	 * An image-editor backup entry of one of our extra sizes. Core names them "i2w-450-orig" on the first edit,
	 * "i2w-450-e1700000000000" on later ones, and "i2w-450-1700000000" when "Restore original" moves them aside.
	 */
	private static function isExtraBackup( string $key ): bool {
		return self::isExtra( $key ) || ( 1 === preg_match( '~^(.+)-(?:orig|e?\d+)$~', $key, $m ) && self::isExtra( $m[1] ) );
	}

	/** Keeps memory flat on huge libraries; only where the object cache can flush its runtime part. */
	private static function flushRuntime(): void {
		if ( wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}

	private static function isExtra( string $name ): bool {
		return isset( ExtraSizes::SIZES[ $name ] );
	}

	/** Real path of the uploads folder, or null when it cannot be resolved (then no file is deleted). */
	private static function basedir(): ?string {
		$uploads = wp_get_upload_dir();
		$real    = realpath( (string) $uploads['basedir'] );
		return false === $real ? null : rtrim( $real, '/\\' );
	}

	/** Deletes a regular file only when it really lives inside the uploads folder. */
	private static function deleteFile( string $path, string $base ): void {
		if ( is_link( $path ) || ! is_file( $path ) ) {
			return;
		}
		$real = realpath( $path );
		if ( false !== $real && str_starts_with( $real, $base . DIRECTORY_SEPARATOR ) ) {
			wp_delete_file( $real );
		}
	}

	/** Recursive delete of our own folder. Symlinks are removed as links, never followed. */
	private static function removeTree( string $dir, string $base ): void {
		if ( is_link( $dir ) ) {
			unlink( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- removes the link itself.
			return;
		}
		$real = realpath( $dir );
		if ( false === $real || ! is_dir( $real ) || ! str_starts_with( $real, $base . DIRECTORY_SEPARATOR ) ) {
			return;
		}
		foreach ( scandir( $real ) ?: [] as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = $real . '/' . $entry;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				self::removeTree( $path, $base );
			} else {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a plain file or a link, never its target.
			}
		}
		rmdir( $real ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- WP_Filesystem is not available in cron or uninstall.
	}
}
