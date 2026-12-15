<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Integration\Admin;

use Image2WebP\Admin\MediaColumn;
use Image2WebP\Conversion\Record;
use WP_UnitTestCase;

final class MediaColumnTest extends WP_UnitTestCase {

	private function attachment( string $mime = 'image/jpeg' ): int {
		return self::factory()->attachment->create( [ 'post_mime_type' => $mime, 'post_status' => 'inherit' ] );
	}

	private function cell( int $id ): string {
		ob_start();
		MediaColumn::render( 'i2w', $id );
		return (string) ob_get_clean();
	}

	private function record( int $id, string $state, array $files, ?string $error = null ): void {
		$r        = new Record( $id );
		$r->state = $state;
		$r->files = $files;
		$r->error = $error;
		$r->save();
	}

	public function test_column_is_added(): void {
		$cols = MediaColumn::add_column( [ 'title' => 'File' ] );
		$this->assertArrayHasKey( 'i2w', $cols );
	}

	public function test_media_column_shows_saving(): void {
		$id = $this->attachment();
		$this->record(
			$id,
			'done',
			[
				'a.jpg'       => [ 'webp' => [ 'state' => 'converted', 'bytes' => 300, 'source_bytes' => 1000 ] ],
				'a-150.jpg'   => [ 'webp' => [ 'state' => 'converted', 'bytes' => 50, 'source_bytes' => 200 ], 'avif' => [ 'state' => 'converted', 'bytes' => 10, 'source_bytes' => 200 ] ],
			]
		);
		// WebP only: (1000+200) source vs (300+50) output = 70.8% saved.
		$this->assertSame( '−71%', trim( wp_strip_all_tags( $this->cell( $id ) ) ) );
	}

	public function test_waiting_and_not_started(): void {
		$id = $this->attachment();
		$this->record( $id, 'pending', [] );
		$this->assertStringContainsString( 'Waiting', $this->cell( $id ) );
		$plain = $this->attachment();
		$this->assertStringContainsString( 'Waiting', $this->cell( $plain ) );
	}

	public function test_all_kept_original_is_already_small(): void {
		$id = $this->attachment();
		$this->record( $id, 'done', [ 'a.jpg' => [ 'webp' => [ 'state' => 'kept-original', 'bytes' => 900, 'source_bytes' => 800 ] ] ] );
		$this->assertStringContainsString( 'Already small', $this->cell( $id ) );
	}

	public function test_failed_shows_escaped_reason(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$id = $this->attachment();
		$this->record( $id, 'failed', [], 'not enough <i>memory</i>' );
		$html = $this->cell( $id );
		$this->assertStringContainsString( 'Failed: not enough &lt;i&gt;memory&lt;/i&gt;', $html );
		$this->assertStringNotContainsString( '<i>', $html );
	}

	public function test_failure_reason_is_for_admins_only(): void {
		$id = $this->attachment();
		$this->record( $id, 'failed', [], 'cannot write /var/www/secret' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertSame( 'Failed', trim( $this->cell( $id ) ) );
	}

	public function test_row_action_hidden_without_webp(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		delete_option( \Image2WebP\Encoder\Capabilities::OPTION );
		\Image2WebP\Encoder\Capabilities::cached( static fn() => new \Image2WebP\Encoder\Capabilities( null, [] ) );
		$this->assertSame( [], MediaColumn::row_actions( [], get_post( $this->attachment() ) ) );
	}

	public function test_non_image_shows_dash(): void {
		$id = $this->attachment( 'application/pdf' );
		$this->assertSame( '—', trim( wp_strip_all_tags( $this->cell( $id ) ) ) );
	}

	public function test_other_columns_are_left_alone(): void {
		ob_start();
		MediaColumn::render( 'title', 1 );
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_twenty_rows_add_no_queries_per_row(): void {
		global $wpdb;
		$ids = [];
		for ( $i = 0; $i < 20; $i++ ) {
			$ids[] = $id = $this->attachment();
			$this->record( $id, 'done', [ 'a.jpg' => [ 'webp' => [ 'state' => 'converted', 'bytes' => 300, 'source_bytes' => 1000 ] ] ] );
		}
		// What the list table does before rendering rows: it loads the posts and primes their meta in one go.
		clean_post_cache( $ids[0] );
		get_posts( [ 'include' => $ids, 'post_type' => 'attachment', 'post_status' => 'inherit', 'posts_per_page' => 20 ] );
		update_meta_cache( 'post', $ids );

		$before = $wpdb->num_queries;
		foreach ( $ids as $id ) {
			$this->cell( $id );
		}
		$this->assertSame( 0, $wpdb->num_queries - $before );
	}

	public function test_row_action_for_admins_only(): void {
		$id   = $this->attachment();
		$post = get_post( $id );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$actions = MediaColumn::row_actions( [], $post );
		$this->assertArrayHasKey( 'i2w_convert', $actions );
		$this->assertStringContainsString( 'action=i2w_convert_one', $actions['i2w_convert'] );
		$this->assertStringContainsString( '_wpnonce=', $actions['i2w_convert'] );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertSame( [], MediaColumn::row_actions( [], $post ) );
	}

	public function test_row_action_skips_done_images_and_non_images(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$pdf = get_post( $this->attachment( 'application/pdf' ) );
		$this->assertSame( [], MediaColumn::row_actions( [], $pdf ) );
		$done = $this->attachment();
		$this->record( $done, 'done', [] );
		$this->assertSame( [], MediaColumn::row_actions( [], get_post( $done ) ) );
	}
}
