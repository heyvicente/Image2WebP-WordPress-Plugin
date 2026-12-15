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

	public function test_requeue_all_force_retries_failed_images_from_the_start(): void {
		$a           = $this->attachment();
		$r           = new Record( $a );
		$r->state    = 'failed';
		$r->attempts = Record::MAX_ATTEMPTS;
		$r->error    = 'boom';
		$r->save();

		$this->assertSame( 1, ( new Queue() )->requeueAll( true ) );

		$after = Record::load( $a );
		$this->assertSame( 'pending', $after->state );
		$this->assertTrue( $after->force );
		$this->assertSame( 0, $after->attempts );
		$this->assertNull( $after->error );
		$this->assertContains( $a, ( new Queue() )->next( 10 ) );
	}

	public function test_requeue_all_without_force_leaves_failed_images(): void {
		$a = $this->attachment();
		update_post_meta( $a, Record::STATE_META, 'failed' );

		$this->assertSame( 0, ( new Queue() )->requeueAll( false ) );
		$this->assertSame( 'failed', Record::load( $a )->state );
	}

	public function test_new_image_upload_waits_until_core_finishes_sizes(): void {
		$id = self::factory()->attachment->create( [ 'post_mime_type' => 'image/jpeg' ] );
		update_post_meta( $id, '_wp_attachment_metadata', [ 'width' => 10, 'height' => 10, 'file' => 'x.jpg', 'sizes' => [] ] );

		$this->assertSame( Queue::UPLOADING, get_post_meta( $id, Record::STATE_META, true ) );
		$this->assertNotContains( $id, ( new Queue() )->next( 10 ) );
		$this->assertSame( 0, ( new Queue() )->remaining() );
	}

	public function test_non_images_are_not_marked_uploading(): void {
		$id = self::factory()->attachment->create( [ 'post_mime_type' => 'application/pdf' ] );
		$this->assertSame( '', get_post_meta( $id, Record::STATE_META, true ) );
	}

	public function test_old_post_date_does_not_make_a_fresh_upload_stale(): void {
		$id = self::factory()->attachment->create( [ 'post_mime_type' => 'image/jpeg', 'post_date' => '2019-01-01 00:00:00', 'post_date_gmt' => '2019-01-01 00:00:00' ] );
		update_post_meta( $id, '_wp_attachment_metadata', [ 'width' => 10, 'height' => 10, 'file' => 'x.jpg', 'sizes' => [] ] );
		( new Queue() )->markUploading( $id );

		$this->assertNotContains( $id, ( new Queue() )->next( 10 ) );
		$this->assertSame( 0, ( new Queue() )->remaining() );
	}

	public function test_stuck_upload_is_picked_up_an_hour_after_our_own_stamp(): void {
		$id = self::factory()->attachment->create( [ 'post_mime_type' => 'image/jpeg' ] );
		update_post_meta( $id, '_wp_attachment_metadata', [ 'width' => 10, 'height' => 10, 'file' => 'x.jpg', 'sizes' => [] ] );
		update_post_meta( $id, Queue::UPLOADING_SINCE, (string) ( time() - 7200 ) );

		$this->assertContains( $id, ( new Queue() )->next( 10 ) );
		$this->assertSame( 1, ( new Queue() )->remaining() );
	}

	public function test_marking_pending_removes_the_stamp(): void {
		$id = self::factory()->attachment->create( [ 'post_mime_type' => 'image/jpeg' ] );
		$this->assertNotSame( '', get_post_meta( $id, Queue::UPLOADING_SINCE, true ) );
		( new Queue() )->markPending( $id );
		$this->assertSame( '', get_post_meta( $id, Queue::UPLOADING_SINCE, true ) );
	}

	public function test_library_images_from_before_the_plugin_still_match(): void {
		$id = $this->attachment(); // No state meta at all.
		$this->assertSame( '', get_post_meta( $id, Record::STATE_META, true ) );
		$this->assertContains( $id, ( new Queue() )->next( 10 ) );
	}

	public function test_total_leaves_out_fresh_uploads(): void {
		$base = ( new Queue() )->total();
		$this->attachment();
		$fresh = self::factory()->attachment->create( [ 'post_mime_type' => 'image/png' ] );
		$this->assertSame( Queue::UPLOADING, get_post_meta( $fresh, Record::STATE_META, true ) );
		$this->assertSame( $base + 1, ( new Queue() )->total() );
	}

	public function test_requeue_all_force_works_in_chunks(): void {
		$ids = [];
		for ( $i = 0; $i < 3; $i++ ) {
			$ids[] = $a = $this->attachment();
			$r        = new Record( $a );
			$r->state = 'done';
			$r->save();
		}
		$this->assertSame( 3, ( new Queue() )->requeueAll( true ) );
		foreach ( $ids as $id ) {
			$this->assertTrue( Record::load( $id )->force );
			$this->assertSame( 'pending', get_post_meta( $id, Record::STATE_META, true ) );
		}
	}
}
