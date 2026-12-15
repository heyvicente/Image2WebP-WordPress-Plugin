<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Integration\Queue;

use Image2WebP\Conversion\Record;
use Image2WebP\Queue\Queue;
use WP_UnitTestCase;

final class QueueTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		add_filter( 'pre_http_request', '__return_true' ); // No loopback requests from spawn_cron().
	}

	/** An attachment with complete metadata. */
	private function attachment( string $mime = 'image/jpeg' ): int {
		$id = self::factory()->attachment->create( [ 'post_mime_type' => $mime ] );
		update_post_meta( $id, '_wp_attachment_metadata', [ 'width' => 10, 'height' => 10, 'file' => 'x.jpg', 'sizes' => [] ] );
		delete_post_meta( $id, Record::STATE_META );
		return $id;
	}

	public function test_next_returns_unprocessed_images_newest_first(): void {
		$a   = $this->attachment();
		$b   = $this->attachment( 'image/png' );
		$c   = $this->attachment();
		$gif = $this->attachment( 'image/gif' );

		$ids = ( new Queue() )->next( 10 );

		$this->assertSame( [ $c, $b, $a ], $ids );
		$this->assertNotContains( $gif, $ids );
		$this->assertSame( [ $c ], ( new Queue() )->next( 1 ) );
	}

	public function test_pending_is_included_and_done_and_failed_excluded(): void {
		$pending = $this->attachment();
		$done    = $this->attachment();
		$failed  = $this->attachment();
		update_post_meta( $pending, Record::STATE_META, 'pending' );
		update_post_meta( $done, Record::STATE_META, 'done' );
		update_post_meta( $failed, Record::STATE_META, 'failed' );

		$q = new Queue();
		$this->assertSame( [ $pending ], $q->next( 10 ) );
		$this->assertSame( 1, $q->remaining() );
		$this->assertGreaterThanOrEqual( 3, $q->total() );
	}

	public function test_attachment_without_complete_metadata_is_not_queued(): void {
		$id = self::factory()->attachment->create( [ 'post_mime_type' => 'image/jpeg' ] );
		delete_post_meta( $id, '_wp_attachment_metadata' );
		$this->assertNotContains( $id, ( new Queue() )->next( 10 ) );
	}

	public function test_requeue_all_without_force(): void {
		$a = $this->attachment();
		$b = $this->attachment();
		update_post_meta( $a, Record::STATE_META, 'done' );
		update_post_meta( $b, Record::STATE_META, 'done' );

		$this->assertSame( 2, ( new Queue() )->requeueAll( false ) );

		$this->assertSame( 'pending', Record::load( $a )->state );
		$this->assertFalse( Record::load( $a )->force );
		$this->assertContains( $b, ( new Queue() )->next( 10 ) );
	}

	public function test_requeue_all_force(): void {
		$a = $this->attachment();
		$r = new Record( $a );
		$r->state = 'done';
		$r->save();

		$this->assertSame( 1, ( new Queue() )->requeueAll( true ) );

		$after = Record::load( $a );
		$this->assertSame( 'pending', $after->state );
		$this->assertTrue( $after->force );
	}
}
