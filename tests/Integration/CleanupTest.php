<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Integration;

use Image2WebP\Admin\Notices;
use Image2WebP\Cleanup;
use Image2WebP\Conversion\Record;
use Image2WebP\Delivery\CachePurger;
use Image2WebP\Queue\Queue;
use Image2WebP\Queue\Runner;
use Image2WebP\Sizing\ExtraSizes;
use WP_UnitTestCase;

final class CleanupTest extends WP_UnitTestCase {

	private string $work;

	/** @var list<int> */
	private array $uploaded = [];

	public function set_up(): void {
		parent::set_up();
		add_filter( 'pre_http_request', '__return_true' );
		$this->work = sys_get_temp_dir() . '/i2w-cleanup-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->work );
		ExtraSizes::$updating = false;
	}

	public function tear_down(): void {
		remove_image_size( 'theme-450' );
		foreach ( $this->uploaded as $id ) {
			$dir = dirname( (string) get_attached_file( $id ) );
			foreach ( glob( $dir . '/*.{webp,avif}', GLOB_BRACE ) ?: [] as $f ) {
				unlink( $f );
			}
			wp_delete_attachment( $id, true );
		}
		foreach ( glob( $this->work . '/*' ) ?: [] as $f ) {
			unlink( $f );
		}
		rmdir( $this->work );
		$this->rmtree( wp_get_upload_dir()['basedir'] . '/image2webp' );
		parent::tear_down();
	}

	private function rmtree( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( scandir( $dir ) ?: [] as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = $dir . '/' . $entry;
			is_dir( $path ) && ! is_link( $path ) ? $this->rmtree( $path ) : unlink( $path );
		}
		rmdir( $dir );
	}

	/** Uploads a 1600x1200 JPEG; core makes every registered size, the i2w-* ones included. */
	private function upload( string $name = 'photo' ): int {
		$path = $this->work . '/' . $name . '.jpg';
		$im   = imagecreatetruecolor( 1600, 1200 );
		imagefilledrectangle( $im, 0, 0, 800, 1200, imagecolorallocate( $im, 200, 40, 40 ) );
		imagejpeg( $im, $path, 80 );
		$id               = self::factory()->attachment->create_upload_object( $path );
		$this->uploaded[] = $id;
		return $id;
	}

	/**
	 * Writes a WebP sibling for the original and every size, and records them, as a conversion would.
	 *
	 * @return string The attachment's folder.
	 */
	private function convert( int $id ): string {
		$dir   = dirname( (string) get_attached_file( $id ) );
		$meta  = wp_get_attachment_metadata( $id );
		$names = [ basename( (string) $meta['file'] ) ];
		foreach ( (array) $meta['sizes'] as $size ) {
			$names[] = (string) $size['file'];
		}
		$r             = Record::load( $id );
		$r->state      = 'done';
		$r->sourceFile = basename( (string) $meta['file'] );
		foreach ( array_unique( $names ) as $file ) {
			file_put_contents( $dir . '/' . $file . '.webp', 'webp' );
			$r->files[ $file ] = [
				'webp' => [
					'state'        => 'converted',
					'bytes'        => 4,
					'source_bytes' => 10,
				],
			];
		}
		$r->save();
		return $dir;
	}

	public function test_cleanup_deletes_only_our_files(): void {
		$id   = $this->upload();
		$dir  = $this->convert( $id );
		$file = basename( (string) get_attached_file( $id ) );
		file_put_contents( $dir . '/' . $file . '.avif', 'another plugin' ); // Not in our record.
		$thumb = $dir . '/' . wp_get_attachment_metadata( $id )['sizes']['thumbnail']['file'];

		$this->assertTrue( Cleanup::run( PHP_INT_MAX ) );

		$this->assertFileDoesNotExist( $dir . '/' . $file . '.webp' );
		$this->assertFileDoesNotExist( $thumb . '.webp' );
		$this->assertFileExists( $dir . '/' . $file . '.avif', 'Not ours.' );
		$this->assertFileExists( $dir . '/' . $file, 'The original.' );
		$this->assertFileExists( $thumb, 'A core size.' );
	}

	public function test_cleanup_never_deletes_outside_uploads(): void {
		$id      = $this->upload();
		$outside = $this->work . '/outside.jpg';
		file_put_contents( $outside . '.webp', 'keep' );
		$r                                   = Record::load( $id );
		$r->files['../../../../../../../../' . ltrim( $outside, '/' ) ] = [ 'webp' => [ 'state' => 'converted', 'bytes' => 1, 'source_bytes' => 1 ] ];
		$r->save();

		$this->assertTrue( Cleanup::run( PHP_INT_MAX ) );

		$this->assertFileExists( $outside . '.webp' );
		unlink( $outside . '.webp' );
	}

	public function test_cleanup_removes_extra_sizes_from_metadata(): void {
		$id    = $this->upload();
		$dir   = $this->convert( $id );
		$sizes = wp_get_attachment_metadata( $id )['sizes'];
		$this->assertArrayHasKey( 'i2w-640', $sizes );
		$extra = $dir . '/' . $sizes['i2w-640']['file'];
		$this->assertFileExists( $extra );

		Cleanup::run( PHP_INT_MAX );

		$after = wp_get_attachment_metadata( $id )['sizes'];
		foreach ( array_keys( ExtraSizes::SIZES ) as $name ) {
			$this->assertArrayNotHasKey( $name, $after );
		}
		$this->assertArrayHasKey( 'medium', $after );
		$this->assertFileDoesNotExist( $extra );
		$this->assertFileDoesNotExist( $extra . '.webp' );
		$this->assertFileExists( $dir . '/' . $after['medium']['file'] );
	}

	public function test_cleanup_removes_extra_sizes_of_never_converted_image(): void {
		$id    = $this->upload();
		$dir   = dirname( (string) get_attached_file( $id ) );
		$extra = $dir . '/' . wp_get_attachment_metadata( $id )['sizes']['i2w-450']['file'];
		$this->forgetRecord( $id );
		$this->assertSame( 0, Cleanup::remaining() );

		$this->assertTrue( Cleanup::run( PHP_INT_MAX ) );

		$this->assertArrayNotHasKey( 'i2w-450', wp_get_attachment_metadata( $id )['sizes'] );
		$this->assertFileDoesNotExist( $extra );
	}

	public function test_cleanup_keeps_size_file_shared_with_other_size(): void {
		add_image_size( 'theme-450', 450, 0, false ); // Same pixels as i2w-450, so core writes one file for both.
		$id    = $this->upload();
		$dir   = $this->convert( $id );
		$sizes = wp_get_attachment_metadata( $id )['sizes'];
		$this->assertSame( $sizes['theme-450']['file'], $sizes['i2w-450']['file'] );
		$shared = $dir . '/' . $sizes['i2w-450']['file'];

		Cleanup::run( PHP_INT_MAX );

		$after = wp_get_attachment_metadata( $id )['sizes'];
		$this->assertArrayNotHasKey( 'i2w-450', $after );
		$this->assertArrayHasKey( 'theme-450', $after );
		$this->assertFileExists( $shared );
		$this->assertFileDoesNotExist( $dir . '/' . $sizes['i2w-640']['file'] );
	}

	public function test_cleanup_removes_meta_options_shadow_dir(): void {
		$id = $this->upload();
		$this->convert( $id );
		$pending = $this->upload( 'waiting' ); // Only has the "uploading" state meta.
		update_post_meta( $pending, Queue::UPLOADING_SINCE, (string) time() );
		foreach ( Cleanup::OPTIONS as $option ) {
			update_option( $option, '1' );
		}
		set_transient( 'i2w_probe', 'x' );
		$user = self::factory()->user->create();
		update_user_meta( $user, Notices::DISMISSED_META, [ 'x' ] );
		$shadow = wp_get_upload_dir()['basedir'] . '/image2webp/css';
		wp_mkdir_p( $shadow . '/sub' );
		file_put_contents( $shadow . '/a.css', 'a' );
		file_put_contents( $shadow . '/sub/b.css', 'b' );
		wp_schedule_single_event( time() + 100, Runner::HOOK );
		wp_schedule_single_event( time() + 100, CachePurger::EVENT );

		$this->assertTrue( Cleanup::run( PHP_INT_MAX ) );

		global $wpdb;
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_i2w%'" ) );
		foreach ( Cleanup::OPTIONS as $option ) {
			wp_cache_delete( $option, 'options' );
			$this->assertFalse( get_option( $option ), $option );
		}
		foreach ( [ 'i2w_mode', 'i2w_avif', 'i2w_paused', 'i2w_stats', 'i2w_generation', 'i2w_last_purge', 'i2w_lock', 'i2w_capabilities', 'i2w_first_run' ] as $option ) {
			$this->assertContains( $option, Cleanup::OPTIONS );
		}
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%i2w\\_%'" ) );
		$this->assertSame( [], get_user_meta( $user, Notices::DISMISSED_META ) );
		$this->assertDirectoryDoesNotExist( wp_get_upload_dir()['basedir'] . '/image2webp' );
		$this->assertFalse( wp_next_scheduled( Runner::HOOK ) );
		$this->assertFalse( wp_next_scheduled( CachePurger::EVENT ) );
	}

	public function test_cleanup_does_not_follow_symlink_out_of_shadow_dir(): void {
		$base = wp_get_upload_dir()['basedir'] . '/image2webp';
		wp_mkdir_p( $base . '/css' );
		file_put_contents( $this->work . '/precious.css', 'keep' );
		symlink( $this->work, $base . '/css/link' );

		$this->assertTrue( Cleanup::run( PHP_INT_MAX ) );

		$this->assertDirectoryDoesNotExist( $base );
		$this->assertFileExists( $this->work . '/precious.css' );
	}

	public function test_cleanup_resumable_with_budget(): void {
		$a   = $this->upload( 'a' );
		$b   = $this->upload( 'b' );
		$dir = $this->convert( $a );
		$this->convert( $b );
		update_option( 'i2w_stats', [ 'converted' => 2 ] );

		$this->assertFalse( Cleanup::run( 0 ) );
		$left = array_filter( [ $a, $b ], static fn( $id ) => '' !== get_post_meta( $id, Record::META, true ) );
		$this->assertCount( 1, $left, 'One image cleaned, one left.' );
		$this->assertNotFalse( get_option( 'i2w_stats' ), 'Options go only after every image.' );
		$this->assertSame( 1, Cleanup::remaining() );

		for ( $runs = 0; $runs < 10 && ! Cleanup::run( 0 ); $runs++ ) {
			wp_cache_flush_runtime(); // As between real requests: nothing must rely on the runtime cache.
		}
		$this->assertLessThan( 10, $runs );

		$this->assertSame( 0, Cleanup::remaining() );
		$this->assertFalse( get_option( 'i2w_stats' ) );
		$this->assertSame( [], glob( $dir . '/*.webp' ) );
	}

	/** An upload as the plugin left it before any conversion: no record, but core made the extra sizes. */
	private function forgetRecord( int $id ): void {
		delete_post_meta( $id, Record::META );
		delete_post_meta( $id, Record::STATE_META );
		delete_post_meta( $id, Queue::UPLOADING_SINCE );
	}

	public function test_cleanup_resumes_unrecorded_extra_sizes_under_small_budget(): void {
		$ids = [];
		foreach ( [ 'p', 'q', 'r' ] as $name ) {
			$id = $this->upload( $name );
			$this->forgetRecord( $id );
			$ids[] = $id;
		}
		$withExtras = static fn(): int => count(
			array_filter( $ids, static fn( $id ) => isset( wp_get_attachment_metadata( $id )['sizes']['i2w-450'] ) )
		);
		$this->assertSame( 3, $withExtras() );

		$this->assertFalse( Cleanup::run( 0 ) );
		$this->assertSame( 2, $withExtras(), 'One image per run.' );
		$this->assertSame( min( $ids ), (int) get_option( Cleanup::CURSOR ) );

		wp_cache_flush_runtime();
		$this->assertFalse( Cleanup::run( 0 ) );
		$this->assertSame( 1, $withExtras() );

		for ( $runs = 0; $runs < 5 && ! Cleanup::run( 0 ); $runs++ ) {
			wp_cache_flush_runtime();
		}
		$this->assertLessThan( 5, $runs );
		$this->assertSame( 0, $withExtras() );
		$this->assertFalse( get_option( Cleanup::CURSOR ) );
	}

	public function test_cleanup_reports_unfinished_when_record_cannot_be_deleted(): void {
		$id = $this->upload();
		$this->convert( $id );
		update_option( 'i2w_stats', [ 'converted' => 1 ] );
		$block = static fn( $check, $object, $key ) => Record::META === $key ? false : $check;
		add_filter( 'delete_post_metadata', $block, 10, 3 );

		$this->assertFalse( Cleanup::run( PHP_INT_MAX ) );
		$this->assertFalse( Cleanup::run( 0 ) );
		$this->assertSame( 1, Cleanup::remaining() );
		$this->assertNotFalse( get_option( 'i2w_stats' ), 'Site-wide data stays until every record is gone.' );

		remove_filter( 'delete_post_metadata', $block, 10 );
		$this->assertTrue( Cleanup::run( PHP_INT_MAX ) );
	}

	public function test_cleanup_keeps_originals_of_scaled_image(): void {
		$path = $this->work . '/bigpic.jpg';
		imagejpeg( imagecreatetruecolor( 3000, 2000 ), $path, 70 );
		$id               = self::factory()->attachment->create_upload_object( $path );
		$this->uploaded[] = $id;
		$meta             = wp_get_attachment_metadata( $id );
		$this->assertArrayHasKey( 'original_image', $meta );
		$dir = $this->convert( $id );
		// Also a copy of the pre-scaling original, as the converter makes.
		file_put_contents( $dir . '/' . $meta['original_image'] . '.webp', 'w' );
		$r                                    = Record::load( $id );
		$r->files[ $meta['original_image'] ] = [ 'webp' => [ 'state' => 'converted', 'bytes' => 1, 'source_bytes' => 2 ] ];
		$r->save();
		$keep = [ basename( (string) $meta['file'] ), $meta['original_image'] ];
		foreach ( $meta['sizes'] as $name => $size ) {
			if ( ! isset( ExtraSizes::SIZES[ $name ] ) ) {
				$keep[] = $size['file'];
			}
		}

		$this->assertTrue( Cleanup::run( PHP_INT_MAX ) );

		foreach ( $keep as $file ) {
			$this->assertFileExists( $dir . '/' . $file, $file );
		}
		$this->assertSame( [], glob( $dir . '/bigpic*.webp' ) );
	}

	public function test_cleanup_removes_extra_size_keys_even_when_files_are_unreachable(): void {
		$id    = $this->upload();
		$dir   = dirname( (string) get_attached_file( $id ) );
		$extra = [];
		foreach ( array_keys( ExtraSizes::SIZES ) as $name ) {
			$extra[] = $dir . '/' . wp_get_attachment_metadata( $id )['sizes'][ $name ]['file'];
		}
		$gone = static fn( $u ) => array_merge( $u, [ 'basedir' => '/nonexistent-i2w-uploads' ] );
		add_filter( 'upload_dir', $gone );

		$this->assertTrue( Cleanup::run( PHP_INT_MAX ) );

		remove_filter( 'upload_dir', $gone );
		$this->assertArrayNotHasKey( 'i2w-450', wp_get_attachment_metadata( $id )['sizes'] );
		$this->assertSame( '', get_post_meta( $id, Record::META, true ) );
		foreach ( $extra as $file ) {
			$this->assertFileExists( $file, 'Unreachable, so not deleted.' );
			unlink( $file );
		}
	}

	public function test_uninstall_single_site(): void {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single-site path.' );
		}
		$id   = $this->upload();
		$dir  = $this->convert( $id );
		$file = basename( (string) get_attached_file( $id ) );
		update_option( 'i2w_mode', 'gentle' );

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'image2webp/image2webp.php' );
		}
		require dirname( __DIR__, 2 ) . '/uninstall.php';

		$this->assertFileDoesNotExist( $dir . '/' . $file . '.webp' );
		$this->assertFileExists( $dir . '/' . $file );
		$this->assertFalse( get_option( 'i2w_mode' ) );
		$this->assertSame( 0, Cleanup::remaining() );
	}

	/**
	 * @group ms-required
	 */
	public function test_uninstall_multisite_cleans_every_site(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite: WP_TESTS_MULTISITE=1.' );
		}
		$sites = [ get_current_blog_id(), self::factory()->blog->create() ];
		$dirs  = [];
		foreach ( $sites as $site ) {
			switch_to_blog( $site );
			$id = $this->upload( 'site' . $site );
			$this->convert( $id );
			$dirs[ $site ] = dirname( (string) get_attached_file( $id ) ) . '/site' . $site . '.jpg';
			update_option( 'i2w_mode', 'gentle' );
			restore_current_blog();
		}
		set_site_transient( 'i2w_probe', 1 );

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'image2webp/image2webp.php' );
		}
		require dirname( __DIR__, 2 ) . '/uninstall.php';

		foreach ( $sites as $site ) {
			switch_to_blog( $site );
			wp_cache_delete( 'i2w_mode', 'options' );
			$this->assertFalse( get_option( 'i2w_mode' ), 'Site ' . $site );
			$this->assertFileDoesNotExist( $dirs[ $site ] . '.webp' );
			$this->assertFileExists( $dirs[ $site ] );
			foreach ( get_posts( [ 'post_type' => 'attachment', 'post_status' => 'any', 'fields' => 'ids', 'numberposts' => -1 ] ) as $att ) {
				wp_delete_attachment( (int) $att, true );
			}
			restore_current_blog();
		}
		$this->uploaded = [];
		$this->assertFalse( get_site_transient( 'i2w_probe' ) );
	}

	// ---------- deleting one image ----------

	/** Every file in the image's folder whose name starts like the image's. */
	private static function filesOf( string $dir, string $stem ): array {
		$found = glob( $dir . '/' . $stem . '*' ) ?: [];
		sort( $found );
		return array_map( 'basename', $found );
	}

	public function test_deleting_an_image_removes_its_webp_and_avif_copies(): void {
		$avif = \Image2WebP\Encoder\Capabilities::cached()->supports( \Image2WebP\Format::Avif );
		( new \Image2WebP\Settings() )->setAvif( $avif );
		$stem    = 'del-' . bin2hex( random_bytes( 3 ) );
		$id      = $this->upload( $stem );
		$file    = (string) get_attached_file( $id );
		$dir     = dirname( $file );
		$thumb   = $dir . '/' . wp_get_attachment_metadata( $id )['sizes']['thumbnail']['file'];
		$foreign = $thumb . '.webp';
		file_put_contents( $foreign, 'made by another plugin' ); // Recorded as foreign by the conversion.
		file_put_contents( $dir . '/' . $stem . '-notes.txt', 'not an image of ours' );

		$this->assertSame( 'done', \Image2WebP\Plugin::make_converter()->convert( $id )->state );
		$this->assertFileExists( $file . '.webp' );
		if ( $avif ) {
			$this->assertFileExists( $file . '.avif' );
		}
		$ours = Record::load( $id )->ourFiles( $dir );
		$this->assertContains( $dir . '/' . wp_get_attachment_metadata( $id )['sizes']['i2w-450']['file'] . '.webp', $ours, 'Extra sizes have copies too.' );

		global $wpdb;
		$before = $wpdb->num_queries;
		Cleanup::onDeleteAttachment( $id );
		$this->assertSame( 0, $wpdb->num_queries - $before, 'Only meta WordPress already holds is read.' );
		foreach ( $ours as $path ) {
			$this->assertFileDoesNotExist( $path );
		}
		$this->assertFileExists( $file, 'Core deletes the original, not the plugin.' );

		$this->assertNotFalse( wp_delete_attachment( $id, true ) );
		$this->uploaded = [];
		$this->assertSame( [ basename( $foreign ), $stem . '-notes.txt' ], self::filesOf( $dir, $stem ), 'Only files that are not ours are left.' );
		unlink( $foreign );
		unlink( $dir . '/' . $stem . '-notes.txt' );
	}

	public function test_deleting_an_image_without_a_record_deletes_nothing_extra(): void {
		$stem = 'norec-' . bin2hex( random_bytes( 3 ) );
		$id   = $this->upload( $stem );
		$file = (string) get_attached_file( $id );
		delete_post_meta( $id, Record::META );
		file_put_contents( $file . '.webp', 'another plugin' );

		$this->assertNotFalse( wp_delete_attachment( $id, true ) );
		$this->uploaded = [];
		$this->assertSame( [ basename( $file ) . '.webp' ], self::filesOf( dirname( $file ), $stem ) );
		unlink( $file . '.webp' );

		Cleanup::onDeleteAttachment( 0 ); // Nonsense input never throws.
		Cleanup::onDeleteAttachment( 999999 );
	}

	public function test_edited_image_keeps_old_copies_recorded_and_deleting_removes_all(): void {
		require_once ABSPATH . 'wp-admin/includes/image-edit.php';
		$stem = 'edit-' . bin2hex( random_bytes( 3 ) );
		$id   = $this->upload( $stem );
		$old  = (string) get_attached_file( $id );
		$dir  = dirname( $old );
		$this->assertSame( 'done', \Image2WebP\Plugin::make_converter()->convert( $id )->state );
		$oldCopies = Record::load( $id )->ourFiles( $dir );

		// What the image editor's "Rotate" then "Save" sends.
		$_REQUEST = [ 'action' => 'image-editor', 'context' => 'edit-attachment', 'postid' => $id, 'target' => 'all', 'do' => 'save', 'history' => '[{"r":90}]' ];
		$saved    = wp_save_image( $id );
		$_REQUEST = [];
		$this->assertFalse( isset( $saved->error ), (string) ( $saved->error ?? '' ) );
		$new = (string) get_attached_file( $id );
		$this->assertMatchesRegularExpression( '~-e\d+\.jpg$~', $new );
		$this->assertSame( 'pending', get_post_meta( $id, Record::STATE_META, true ), 'The edit queues the image again.' );

		$this->assertSame( 'done', \Image2WebP\Plugin::make_converter()->convert( $id )->state );
		$this->assertFileExists( $new . '.webp' );
		$ours = Record::load( $id )->ourFiles( $dir );
		foreach ( $oldCopies as $path ) {
			$this->assertContains( $path, $ours, 'The copies of the replaced files stay in the record.' );
			$this->assertFileExists( $path );
		}

		$this->assertNotFalse( wp_delete_attachment( $id, true ) );
		$this->uploaded = [];
		$this->assertSame( [], self::filesOf( $dir, $stem ), 'Old and new copies, originals and backups: all gone.' );
	}
}
