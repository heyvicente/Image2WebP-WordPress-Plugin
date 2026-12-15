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

	/** @var list<string> Files a test wrote next to its images (copies, foreign files), removed in tear_down. */
	private array $made = [];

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
			$file = get_attached_file( $id );
			if ( is_string( $file ) && '' !== $file ) {
				array_push( $this->made, ...Record::load( $id )->ourFiles( dirname( $file ) ) );
			}
			wp_delete_attachment( $id, true );
		}
		foreach ( array_unique( $this->made ) as $f ) {
			if ( is_file( $f ) ) {
				unlink( $f );
			}
		}
		$this->made = [];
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
			$this->made[] = $dir . '/' . $file . '.webp';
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
		$this->made[] = $dir . '/' . $file . '.avif';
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

	public function test_cleanup_purges_page_caches_after_the_data_is_gone(): void {
		$id = $this->upload();
		$this->convert( $id );
		update_option( 'i2w_generation', 3, true );
		global $wpdb;
		$ran     = 0;
		$records = null;
		add_filter(
			'i2w_cache_purgers',
			static function () use ( &$ran, &$records, $wpdb ): array {
				return [
					'spy' => static function () use ( &$ran, &$records, $wpdb ): void {
						++$ran;
						$records = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", Record::META ) );
					},
				];
			}
		);
		$done = 0;
		add_action(
			'i2w_purge_caches_done',
			static function () use ( &$done ): void {
				++$done;
			}
		);

		$this->assertTrue( Cleanup::run( PHP_INT_MAX ) );

		$this->assertSame( 1, $ran, 'Cached pages still point at the deleted extra sizes and copies.' );
		$this->assertSame( 1, $done );
		$this->assertSame( 0, $records, 'Purged once the files and records are gone.' );
		wp_cache_delete( 'alloptions', 'options' );
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'i2w\\_%'" ), 'No generation or last-purge row comes back.' );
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
		$this->made[] = $dir . '/' . $meta['original_image'] . '.webp';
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
		array_push( $this->made, $foreign, $dir . '/' . $stem . '-notes.txt' );

		$this->assertSame( 'done', \Image2WebP\Plugin::make_converter()->convert( $id )->state );
		$this->assertFileExists( $file . '.webp' );
		if ( $avif ) {
			$this->assertFileExists( $file . '.avif' );
		}
		$ours = Record::load( $id )->ourFiles( $dir );
		array_push( $this->made, ...$ours );
		$this->assertContains( $dir . '/' . wp_get_attachment_metadata( $id )['sizes']['i2w-450']['file'] . '.webp', $ours, 'Extra sizes have copies too.' );

		global $wpdb;
		$before = $wpdb->num_queries;
		Cleanup::onDeleteAttachment( $id );
		$this->assertSame( 1, $wpdb->num_queries - $before, 'Meta WordPress already holds, plus the shared-file check.' );
		foreach ( $ours as $path ) {
			$this->assertFileDoesNotExist( $path );
		}
		$this->assertFileExists( $file, 'Core deletes the original, not the plugin.' );

		$this->assertNotFalse( wp_delete_attachment( $id, true ) );
		$this->uploaded = [];
		$this->assertSame( [ basename( $foreign ), $stem . '-notes.txt' ], self::filesOf( $dir, $stem ), 'Only files that are not ours are left.' );
	}

	public function test_deleting_an_image_without_a_record_deletes_nothing_extra(): void {
		$stem = 'norec-' . bin2hex( random_bytes( 3 ) );
		$id   = $this->upload( $stem );
		$file = (string) get_attached_file( $id );
		delete_post_meta( $id, Record::META );
		file_put_contents( $file . '.webp', 'another plugin' );
		$this->made[] = $file . '.webp';

		$this->assertNotFalse( wp_delete_attachment( $id, true ) );
		$this->uploaded = [];
		$this->assertSame( [ basename( $file ) . '.webp' ], self::filesOf( dirname( $file ), $stem ) );

		Cleanup::onDeleteAttachment( 0 ); // Nonsense input never throws.
		Cleanup::onDeleteAttachment( 999999 );
	}

	public function test_edited_image_keeps_old_copies_recorded_and_deleting_removes_all(): void {
		$stem = 'edit-' . bin2hex( random_bytes( 3 ) );
		$id   = $this->upload( $stem );
		$old  = (string) get_attached_file( $id );
		$dir  = dirname( $old );
		$this->assertSame( 'done', \Image2WebP\Plugin::make_converter()->convert( $id )->state );
		$oldCopies = Record::load( $id )->ourFiles( $dir );
		array_push( $this->made, ...$oldCopies );

		self::rotateInEditor( $id );
		$new = (string) get_attached_file( $id );
		$this->assertMatchesRegularExpression( '~-e\d+\.jpg$~', $new );
		$this->assertSame( 'pending', get_post_meta( $id, Record::STATE_META, true ), 'The edit queues the image again.' );

		$this->assertSame( 'done', \Image2WebP\Plugin::make_converter()->convert( $id )->state );
		$this->assertFileExists( $new . '.webp' );
		$ours = Record::load( $id )->ourFiles( $dir );
		array_push( $this->made, ...$ours );
		foreach ( $oldCopies as $path ) {
			$this->assertContains( $path, $ours, 'The copies of the replaced files stay in the record.' );
			$this->assertFileExists( $path );
		}

		$this->assertNotFalse( wp_delete_attachment( $id, true ) );
		$this->uploaded = [];
		$this->assertSame( [], self::filesOf( $dir, $stem ), 'Old and new copies, originals and backups: all gone.' );
	}

	/** What the image editor's "Rotate" then "Save" sends, for every size. */
	private static function rotateInEditor( int $id ): void {
		require_once ABSPATH . 'wp-admin/includes/image-edit.php';
		$_REQUEST = [ 'action' => 'image-editor', 'context' => 'edit-attachment', 'postid' => $id, 'target' => 'all', 'do' => 'save', 'history' => '[{"r":90}]' ];
		try {
			$saved = wp_save_image( $id );
		} finally {
			$_REQUEST = [];
		}
		self::assertFalse( isset( $saved->error ), (string) ( $saved->error ?? '' ) );
	}

	public function test_cleanup_after_restore_original_deletes_extra_sizes_and_their_backups(): void {
		require_once ABSPATH . 'wp-admin/includes/image-edit.php';
		$stem = 'rest-' . bin2hex( random_bytes( 3 ) );
		$id   = $this->upload( $stem );
		$dir  = dirname( (string) get_attached_file( $id ) );
		$this->assertSame( 'done', \Image2WebP\Plugin::make_converter()->convert( $id )->state );
		array_push( $this->made, ...Record::load( $id )->ourFiles( $dir ) );
		self::rotateInEditor( $id );
		$this->assertSame( 'done', \Image2WebP\Plugin::make_converter()->convert( $id )->state );
		array_push( $this->made, ...Record::load( $id )->ourFiles( $dir ) );
		$restored = wp_restore_image( $id ); // "Restore original image".
		$this->assertFalse( isset( $restored->error ), (string) ( $restored->error ?? '' ) );
		$this->assertSame( 'done', \Image2WebP\Plugin::make_converter()->convert( $id )->state );
		array_push( $this->made, ...Record::load( $id )->ourFiles( $dir ) );

		$meta    = wp_get_attachment_metadata( $id );
		$extra   = [];
		$theirs  = [ $dir . '/' . basename( (string) $meta['file'] ) ];
		foreach ( $meta['sizes'] as $name => $size ) {
			if ( isset( ExtraSizes::SIZES[ $name ] ) ) {
				$extra[] = $dir . '/' . $size['file'];
			} else {
				$theirs[] = $dir . '/' . $size['file'];
			}
		}
		$backups = (array) get_post_meta( $id, '_wp_attachment_backup_sizes', true );
		$this->assertNotEmpty( array_filter( array_keys( $backups ), static fn( $k ) => str_starts_with( (string) $k, 'i2w-' ) ), 'The editor kept backups of our sizes.' );
		foreach ( $backups as $key => $backup ) {
			if ( ! str_starts_with( (string) $key, 'i2w-' ) ) {
				$theirs[] = $dir . '/' . $backup['file'];
			}
		}
		$this->assertNotEmpty( $extra );

		$this->assertTrue( Cleanup::run( PHP_INT_MAX ) );

		foreach ( $extra as $file ) {
			$this->assertFileDoesNotExist( $file );
		}
		foreach ( array_unique( $theirs ) as $file ) {
			$this->assertFileExists( $file, 'WordPress\'s own files and backups stay.' );
		}
		$left = (array) get_post_meta( $id, '_wp_attachment_backup_sizes', true );
		$this->assertSame( [], array_values( array_filter( array_keys( $left ), static fn( $k ) => str_starts_with( (string) $k, 'i2w-' ) ) ), 'No backup entry points at a deleted file.' );
		$this->assertNotEmpty( $left, 'Core\'s own backup entries stay.' );
		$this->assertSame( [], glob( $dir . '/' . $stem . '*.{webp,avif}', GLOB_BRACE ) );
	}

	public function test_deleting_one_of_two_attachments_sharing_a_file_keeps_the_copies(): void {
		$stem = 'share-' . bin2hex( random_bytes( 3 ) );
		$id   = $this->upload( $stem );
		$file = (string) get_attached_file( $id );
		$this->assertSame( 'done', \Image2WebP\Plugin::make_converter()->convert( $id )->state );
		$ours = Record::load( $id )->ourFiles( dirname( $file ) );
		array_push( $this->made, ...$ours );

		// A media translation (WPML, Polylang): a second attachment for the same file, with its own record.
		$twin = self::factory()->attachment->create( [ 'post_mime_type' => 'image/jpeg', 'post_status' => 'inherit' ] );
		update_post_meta( $twin, '_wp_attached_file', get_post_meta( $id, '_wp_attached_file', true ) );
		update_post_meta( $twin, '_wp_attachment_metadata', wp_get_attachment_metadata( $id ) );
		update_post_meta( $twin, Record::META, get_post_meta( $id, Record::META, true ) );

		Cleanup::onDeleteAttachment( $twin );
		foreach ( $ours as $path ) {
			$this->assertFileExists( $path, 'The other attachment still shows this copy.' );
		}

		Cleanup::onDeleteAttachment( $id );
		$this->assertFileExists( $ours[0], 'Still shared with the twin.' );
		delete_post_meta( $twin, '_wp_attached_file' );
		Cleanup::onDeleteAttachment( $id );
		foreach ( $ours as $path ) {
			$this->assertFileDoesNotExist( $path, 'The last one deleted takes the copies with it.' );
		}
	}

	/** A media translation (WPML, Polylang): a second attachment for the same file. */
	private function twinOf( int $id ): int {
		$twin = self::factory()->attachment->create( [ 'post_mime_type' => 'image/jpeg', 'post_status' => 'inherit' ] );
		update_post_meta( $twin, '_wp_attached_file', get_post_meta( $id, '_wp_attached_file', true ) );
		update_post_meta( $twin, '_wp_attachment_metadata', wp_get_attachment_metadata( $id ) );
		return $twin;
	}

	/** What core does after `delete_attachment`: the deleted image's meta is gone. */
	private static function forgetAttachment( int $id ): void {
		foreach ( [ Record::META, Record::STATE_META, '_wp_attached_file', '_wp_attachment_metadata' ] as $key ) {
			delete_post_meta( $id, $key );
		}
	}

	public function test_deleting_a_shared_image_hands_its_copies_to_a_twin_without_a_record(): void {
		$stem = 'hand-' . bin2hex( random_bytes( 3 ) );
		$id   = $this->upload( $stem );
		$file = (string) get_attached_file( $id );
		$this->assertSame( 'done', \Image2WebP\Plugin::make_converter()->convert( $id )->state );
		$ours = Record::load( $id )->ourFiles( dirname( $file ) );
		array_push( $this->made, ...$ours );
		$this->assertNotEmpty( $ours );
		$twin = $this->twinOf( $id );
		delete_post_meta( $twin, Record::META );
		$state = get_post_meta( $twin, Record::STATE_META );

		Cleanup::onDeleteAttachment( $id );
		self::forgetAttachment( $id );

		foreach ( $ours as $path ) {
			$this->assertFileExists( $path, 'The twin still shows this copy.' );
		}
		$this->assertEqualsCanonicalizing( $ours, Record::load( $twin )->ourFiles( dirname( $file ) ), 'The twin now owns the copies.' );
		$this->assertSame( $state, get_post_meta( $twin, Record::STATE_META ), 'The twin\'s queue state is left alone.' );

		Cleanup::onDeleteAttachment( $twin );
		foreach ( $ours as $path ) {
			$this->assertFileDoesNotExist( $path, 'Deleting the last owner removes the copies.' );
		}
	}

	public function test_deleting_a_shared_image_hands_its_copies_over_entries_the_twin_saw_as_foreign(): void {
		$stem = 'handf-' . bin2hex( random_bytes( 3 ) );
		$id   = $this->upload( $stem );
		$file = (string) get_attached_file( $id );
		$this->assertSame( 'done', \Image2WebP\Plugin::make_converter()->convert( $id )->state );
		$a    = Record::load( $id );
		$ours = $a->ourFiles( dirname( $file ) );
		array_push( $this->made, ...$ours );
		$main = basename( $file );

		// The twin was converted after the image: it found the image's copies and recorded them as foreign.
		$twin = $this->twinOf( $id );
		$b    = Record::load( $twin );
		foreach ( $a->files as $name => $formats ) {
			foreach ( array_keys( $formats ) as $value ) {
				$b->files[ $name ][ $value ] = [ 'state' => 'foreign', 'bytes' => 1, 'source_bytes' => 2 ];
			}
		}
		$b->files[ $main ]['webp'] = [ 'state' => 'converted', 'bytes' => 99, 'source_bytes' => 100 ]; // Its own.
		$b->state                  = 'done';
		$b->save();

		Cleanup::onDeleteAttachment( $id );
		self::forgetAttachment( $id );

		$after = Record::load( $twin );
		$this->assertSame( 'done', $after->state );
		$this->assertSame( 99, $after->files[ $main ]['webp']['bytes'], 'A converted entry of the twin is never replaced.' );
		foreach ( $a->files as $name => $formats ) {
			foreach ( $formats as $value => $entry ) {
				$this->assertSame( 'converted', $after->files[ $name ][ $value ]['state'], $name . '.' . $value );
			}
		}

		Cleanup::onDeleteAttachment( $twin );
		foreach ( $ours as $path ) {
			$this->assertFileDoesNotExist( $path, 'Deleting the twin removes the copies.' );
		}
	}

	public function test_temp_files_of_a_crashed_encode_are_removed(): void {
		$stem  = 'tmp-' . bin2hex( random_bytes( 3 ) );
		$id    = $this->upload( $stem );
		$dir   = $this->convert( $id );
		$file  = (string) get_attached_file( $id );
		$thumb = $dir . '/' . wp_get_attachment_metadata( $id )['sizes']['thumbnail']['file'];
		$gone  = [ $file . '.webp.i2w-lossy-0a1b2c3d', $thumb . '.avif.i2w-lossless-0a1b2c3d.tmp-9f8e7d6c' ];
		$kept  = [ $dir . '/' . $stem . '-other.jpg.webp.i2w-lossy-0a1b2c3d', $file . '.png.i2w-lossy-0a1b2c3d' ];
		foreach ( array_merge( $gone, $kept ) as $path ) {
			file_put_contents( $path, 'partial' );
			$this->made[] = $path;
		}

		$this->assertTrue( Cleanup::run( PHP_INT_MAX ) );

		foreach ( $gone as $path ) {
			$this->assertFileDoesNotExist( $path );
		}
		foreach ( $kept as $path ) {
			$this->assertFileExists( $path, 'Not a temp file of this image\'s copies.' );
		}
	}

	public function test_deleting_an_image_removes_temp_files_of_a_crashed_encode(): void {
		$stem = 'tmpd-' . bin2hex( random_bytes( 3 ) );
		$id   = $this->upload( $stem );
		$this->convert( $id );
		$file = (string) get_attached_file( $id );
		$temp = $file . '.webp.i2w-lossy-0a1b2c3d';
		file_put_contents( $temp, 'partial' );
		$this->made[] = $temp;

		Cleanup::onDeleteAttachment( $id );

		$this->assertFileDoesNotExist( $temp );
	}
}
