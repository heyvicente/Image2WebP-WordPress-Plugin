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

	private const MIMES = [ 'image/jpeg', 'image/png' ];

	/**
	 * Newest first. Only attachments whose metadata is complete, so core's sub-size writes are never raced.
	 *
	 * @return list<int>
	 */
	public function next( int $limit ): array {
		if ( $limit < 1 ) {
			return [];
		}
		return $this->ids( $limit, true );
	}

	public function markPending( int $id ): void {
		$r        = Record::load( $id );
		$r->state = 'pending';
		if ( [] !== $r->files ) {
			$r->force = true; // Existing copies may be stale: re-encode them.
		}
		$r->save();
	}

	/** Sets every finished record back to pending (and forces a re-encode when asked). Returns how many. */
	public function requeueAll( bool $force ): int {
		global $wpdb;

		$ids = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", Record::STATE_META, 'done' )
			)
		);
		if ( [] === $ids ) {
			return 0;
		}

		if ( $force ) {
			foreach ( array_chunk( $ids, 200 ) as $chunk ) {
				foreach ( $chunk as $id ) {
					$r        = Record::load( $id );
					$r->force = true;
					$r->state = 'pending';
					$r->save();
				}
			}
			return count( $ids );
		}

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_key = %s AND meta_value = %s",
				'pending',
				Record::STATE_META,
				'done'
			)
		);
		foreach ( $ids as $id ) {
			wp_cache_delete( $id, 'post_meta' );
		}
		return count( $ids );
	}

	public function remaining(): int {
		return count( $this->ids( -1, true ) );
	}

	/** Every JPEG/PNG attachment, whatever its state. */
	public function total(): int {
		$q = new \WP_Query(
			[
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => self::MIMES,
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => false,
			]
		);
		return (int) $q->found_posts;
	}

	/** @return list<int> */
	private function ids( int $limit, bool $ready ): array {
		$meta = [
			'relation' => 'AND',
			[
				'relation' => 'OR',
				[
					'key'     => Record::STATE_META,
					'compare' => 'NOT EXISTS',
				],
				[
					'key'   => Record::STATE_META,
					'value' => 'pending',
				],
			],
		];
		if ( $ready ) {
			$meta[] = [
				'key'     => '_wp_attachment_metadata',
				'compare' => 'EXISTS',
			];
		}
		$q = new \WP_Query(
			[
				'post_type'              => 'attachment',
				'post_status'            => 'inherit',
				'post_mime_type'         => self::MIMES,
				'posts_per_page'         => $limit,
				'fields'                 => 'ids',
				'orderby'                => 'ID',
				'order'                  => 'DESC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'cache_results'          => false,
				'suppress_filters'       => true,
				'meta_query'             => $meta, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			]
		);
		return array_values( array_map( 'intval', $q->posts ) );
	}
}
