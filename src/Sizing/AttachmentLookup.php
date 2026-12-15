<?php
/**
 * Finds the attachments behind uploads file paths in one database query.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Sizing;

/**
 * One query on wp_postmeta per uncached page: it finds the attachments by `_wp_attached_file` and, through
 * a self-join, returns their `_wp_attachment_metadata` in the same result, so building a srcset never
 * costs a query per image. The result is kept in the object cache (group `image2webp`, one hour) and
 * in memory for the rest of the request.
 *
 * The query returns every meta row of the attachments it finds, so their WordPress post_meta cache entries
 * are primed from it (wp_cache_add(), so a fuller entry is never overwritten): srcset filters and themes
 * reading those posts' meta afterwards cost no query either.
 */
class AttachmentLookup {

	public const GROUP  = 'image2webp';
	public const EXPIRY = 3600;
	/** Most distinct paths one lookup handles (one query, so no chunking). */
	public const MAX_PATHS = 200;

	/** @var array<string,array{ids:array<string,int>,meta:array<int,array<string,mixed>>}> */
	private array $memo = array();

	/** @var array<int,array<string,mixed>> Attachment id => metadata, from the latest lookups. */
	private array $meta = array();

	/**
	 * Relative uploads path (as in the page, e.g. `2026/12/photo-640x427.jpg`) => attachment id. Paths that
	 * are not attachments are left out. For a size file the full-size file and its `-scaled` form are
	 * looked up too.
	 *
	 * @param list<string> $relativePaths
	 * @return array<string,int>
	 */
	public function idsFor( array $relativePaths ): array {
		$paths = array_slice( array_values( array_unique( $relativePaths ) ), 0, self::MAX_PATHS );
		if ( array() === $paths ) {
			return array();
		}
		sort( $paths );
		$key = md5( wp_cache_get_last_changed( self::GROUP ) . "\n" . implode( "\n", $paths ) );
		if ( ! isset( $this->memo[ $key ] ) ) {
			$cached = wp_cache_get( $key, self::GROUP );
			if ( ! is_array( $cached ) || ! isset( $cached['ids'], $cached['meta'] ) ) {
				$cached = $this->query( $paths );
				wp_cache_set( $key, $cached, self::GROUP, self::EXPIRY );
			}
			$this->memo[ $key ] = $cached;
		}
		foreach ( $this->memo[ $key ]['meta'] as $id => $meta ) {
			$this->meta[ $id ] = $meta;
		}
		return $this->memo[ $key ]['ids'];
	}

	/**
	 * Trimmed attachment metadata for an id returned by idsFor(). Never queries: an attachment whose
	 * metadata was not usable in the joined query gets an empty array (and its images stay as they were).
	 */
	public function metaFor( int $id ): array {
		return $this->meta[ $id ] ?? array();
	}

	/** Makes every cached lookup stale (no database access); hooked to attachment meta changes and deletes. */
	public static function invalidate(): void {
		wp_cache_set_last_changed( self::GROUP );
	}

	/** Hook callback for added/updated/deleted_post_meta: the attachment keys only. */
	public static function on_meta_change( $a = null, $b = null, $metaKey = null ): void {
		if ( '_wp_attachment_metadata' === $metaKey || '_wp_attached_file' === $metaKey ) {
			self::invalidate();
		}
	}

	/** The paths worth looking up for one src path: itself, then (for a size file) the full-size and -scaled forms. */
	public static function candidates( string $path ): array {
		$list = array( $path );
		if ( 1 === preg_match( '~^(.*)-\d++x\d++(\.[A-Za-z0-9]++)$~s', $path, $m ) ) {
			$list[] = $m[1] . $m[2];
			$list[] = $m[1] . '-scaled' . $m[2];
		}
		return $list;
	}

	/**
	 * @param list<string> $paths
	 * @return array{ids:array<string,int>,meta:array<int,array<string,mixed>>}
	 */
	private function query( array $paths ): array {
		global $wpdb;
		$want = array();
		foreach ( $paths as $path ) {
			foreach ( self::candidates( $path ) as $c ) {
				$want[ $c ] = true;
			}
		}
		$files = array_keys( $want );
		$in    = implode( ',', array_fill( 0, count( $files ), '%s' ) );
		$sql  = $wpdb->prepare(
			"SELECT m.post_id, m.meta_key, m.meta_value FROM {$wpdb->postmeta} f INNER JOIN {$wpdb->postmeta} m ON m.post_id = f.post_id WHERE f.meta_key = '_wp_attached_file' AND f.meta_value IN ($in) ORDER BY m.meta_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$files
		);
		$rows = is_string( $sql ) ? $wpdb->get_results( $sql ) : null; // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
		$byFile = array();
		$meta   = array();
		$all    = array(); // Post id => meta_key => list of raw values, the shape update_meta_cache() stores.
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$id                                  = (int) $row->post_id;
			$all[ $id ][ (string) $row->meta_key ][] = $row->meta_value;
			if ( '_wp_attached_file' === $row->meta_key ) {
				$byFile[ (string) $row->meta_value ] = $id;
			} elseif ( '_wp_attachment_metadata' === $row->meta_key ) {
				$value = maybe_unserialize( $row->meta_value );
				if ( is_array( $value ) ) {
					$meta[ $id ] = self::trim( $value );
				}
			}
		}
		// The page's other code (srcset filters, themes) reads these posts' meta: give it the whole set, never overwriting a fuller entry.
		foreach ( $all as $id => $values ) {
			wp_cache_add( $id, $values, 'post_meta' );
		}
		$ids = array();
		foreach ( $paths as $path ) {
			foreach ( self::candidates( $path ) as $c ) {
				if ( isset( $byFile[ $c ] ) ) {
					$ids[ $path ] = $byFile[ $c ];
					break;
				}
			}
		}
		return array( 'ids' => $ids, 'meta' => array_intersect_key( $meta, array_flip( $ids ) ) );
	}

	/**
	 * Only what a srcset needs, so the cache entry stays small.
	 *
	 * @param array<string,mixed> $meta
	 * @return array<string,mixed>
	 */
	private static function trim( array $meta ): array {
		$out = array();
		foreach ( array( 'file', 'width', 'height', 'original_image' ) as $k ) {
			if ( isset( $meta[ $k ] ) ) {
				$out[ $k ] = $meta[ $k ];
			}
		}
		$out['sizes'] = array();
		foreach ( is_array( $meta['sizes'] ?? null ) ? $meta['sizes'] : array() as $name => $size ) {
			if ( is_array( $size ) ) {
				$out['sizes'][ $name ] = array_intersect_key( $size, array_flip( array( 'file', 'width', 'height', 'mime-type' ) ) );
			}
		}
		return $out;
	}
}
