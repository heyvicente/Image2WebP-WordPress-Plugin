<?php
/**
 * The to-do list: image attachments without a finished conversion record.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Queue;

use Image2WebP\Conversion\Record;

final class Queue {

	/** State of an upload whose sizes core is still making; not yet queued. */
	public const UPLOADING = 'uploading';

	/** Our own "marked uploading at" timestamp; post dates are unreliable (importers pass old ones). */
	public const UPLOADING_SINCE = '_i2w_uploading_since';

	/** An upload stuck in `uploading` this long is treated as pending (the upload was aborted). */
	private const STUCK_AFTER = 3600;

	private const MIMES = [ 'image/jpeg', 'image/png' ];

	/**
	 * Newest first. Only attachments whose metadata is complete, so core's sub-size writes are never raced.
	 *
	 * @return list<int>
	 */
	public function next( int $limit ): array {
		global $wpdb;

		if ( $limit < 1 ) {
			return [];
		}
		[ $from, $args ] = $this->todo();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $from is built from prepared fragments below.
		$sql = $wpdb->prepare( "SELECT p.ID $from ORDER BY p.ID DESC LIMIT %d", ...array_merge( $args, [ $limit ] ) );
		return array_values( array_map( 'intval', (array) $wpdb->get_col( $sql ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	public function markPending( int $id ): void {
		$r           = Record::load( $id );
		$r->state    = 'pending';
		$r->attempts = 0;
		$r->error    = null;
		delete_post_meta( $id, self::UPLOADING_SINCE );
		if ( [] !== $r->files ) {
			$r->force = true; // Existing copies may be stale: re-encode them.
		}
		$r->save();
	}

	/** Marks a brand-new image upload as not ready, until core has made all its sizes. */
	public function markUploading( int $id ): void {
		if ( in_array( (string) get_post_mime_type( $id ), self::MIMES, true ) ) {
			update_post_meta( $id, self::UPLOADING_SINCE, (string) time() );
			update_post_meta( $id, Record::STATE_META, self::UPLOADING );
		}
	}

	/**
	 * Sets every finished record back to pending. With $force the copies are re-encoded and failed images are
	 * retried too, with a fresh set of attempts ("Re-optimize all" starts every image from the beginning).
	 * Returns how many.
	 */
	public function requeueAll( bool $force ): int {
		global $wpdb;

		$ids = array_map(
			'intval',
			(array) $wpdb->get_col(
				$force
					? $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value IN (%s, %s)", Record::STATE_META, 'done', 'failed' )
					: $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", Record::STATE_META, 'done' )
			)
		);
		if ( [] === $ids ) {
			return 0;
		}

		if ( $force ) {
			// The force flag lives inside the serialized record, so go through Record, in bounded chunks.
			foreach ( array_chunk( $ids, 200 ) as $chunk ) {
				update_meta_cache( 'post', $chunk );
				foreach ( $chunk as $id ) {
					$r           = Record::load( $id );
					$r->force    = true;
					$r->state    = 'pending';
					$r->attempts = 0;
					$r->error    = null;
					$r->save();
				}
				$this->forget( $chunk );
			}
		} else {
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_key = %s AND meta_value = %s",
					'pending',
					Record::STATE_META,
					'done'
				)
			);
			$this->forget( $ids );
		}
		wp_cache_set_posts_last_changed();
		return count( $ids );
	}

	public function remaining(): int {
		global $wpdb;

		[ $from, $args ] = $this->todo();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		return (int) $wpdb->get_var( [] === $args ? "SELECT COUNT(*) $from" : $wpdb->prepare( "SELECT COUNT(*) $from", ...$args ) );
	}

	/** Every JPEG/PNG attachment that is past the upload stage, whatever its state. */
	public function total(): int {
		global $wpdb;

		$mimes = implode( ',', array_fill( 0, count( self::MIMES ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$sql = $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->posts} p
			LEFT JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = %s
			LEFT JOIN {$wpdb->postmeta} u ON u.post_id = p.ID AND u.meta_key = %s
			WHERE p.post_type = 'attachment' AND p.post_status = 'inherit' AND p.post_mime_type IN ($mimes)
			AND (s.meta_value IS NULL OR s.meta_value <> %s OR u.meta_value IS NULL OR CAST(u.meta_value AS UNSIGNED) < %d)",
			...array_merge( [ Record::STATE_META, self::UPLOADING_SINCE ], self::MIMES, [ self::UPLOADING, self::stuckBefore() ] )
		);
		return (int) $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** Image attachments whose conversion finished (whatever the outcome per file). */
	public function done(): int {
		global $wpdb;

		return (int) $wpdb->get_var( $this->stateQuery( 'done', null, false ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** Image attachments that gave up after repeated errors. */
	public function failedCount(): int {
		global $wpdb;

		return (int) $wpdb->get_var( $this->stateQuery( 'failed', null, false ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Newest failed attachments first. One query.
	 *
	 * @return list<int>
	 */
	public function failedIds( int $limit ): array {
		global $wpdb;

		if ( $limit < 1 ) {
			return [];
		}
		return array_values( array_map( 'intval', (array) $wpdb->get_col( $this->stateQuery( 'failed', $limit, true ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** Prepared SQL for attachments in one state: a COUNT(*) or, with $ids, a newest-first list of IDs. */
	private function stateQuery( string $state, ?int $limit, bool $ids ): string {
		global $wpdb;

		$mimes = implode( ',', array_fill( 0, count( self::MIMES ), '%s' ) );
		$args  = array_merge( [ Record::STATE_META, $state ], self::MIMES );
		$tail  = '';
		if ( $ids ) {
			$tail   = ' ORDER BY p.ID DESC LIMIT %d';
			$args[] = (int) $limit;
		}
		$select = $ids ? 'p.ID' : 'COUNT(*)';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders and table names are interpolated.
		return $wpdb->prepare(
			"SELECT $select FROM {$wpdb->posts} p
			INNER JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = %s AND s.meta_value = %s
			WHERE p.post_type = 'attachment' AND p.post_status = 'inherit' AND p.post_mime_type IN ($mimes)$tail",
			...$args
		);
	}

	/**
	 * FROM/WHERE for "needs converting": no state (library from before the plugin), pending,
	 * or an upload stuck in `uploading`; with complete metadata.
	 *
	 * @return array{0:string, 1:list<string|int>}
	 */
	private function todo(): array {
		global $wpdb;

		$mimes = implode( ',', array_fill( 0, count( self::MIMES ), '%s' ) );
		$from  = "FROM {$wpdb->posts} p
			LEFT JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = %s
			LEFT JOIN {$wpdb->postmeta} u ON u.post_id = p.ID AND u.meta_key = %s
			INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wp_attachment_metadata'
			WHERE p.post_type = 'attachment' AND p.post_status = 'inherit' AND p.post_mime_type IN ($mimes)
			AND (s.meta_value IS NULL OR s.meta_value = 'pending' OR (s.meta_value = %s AND (u.meta_value IS NULL OR CAST(u.meta_value AS UNSIGNED) < %d)))";
		return [ $from, array_merge( [ Record::STATE_META, self::UPLOADING_SINCE ], self::MIMES, [ self::UPLOADING, self::stuckBefore() ] ) ];
	}

	private static function stuckBefore(): int {
		return time() - self::STUCK_AFTER;
	}

	/** @param list<int> $ids */
	private function forget( array $ids ): void {
		foreach ( $ids as $id ) {
			wp_cache_delete( $id, 'post_meta' );
		}
	}
}
