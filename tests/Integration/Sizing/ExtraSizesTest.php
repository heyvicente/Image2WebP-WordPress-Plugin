<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Integration\Sizing;

use Image2WebP\Conversion\Converter;
use Image2WebP\Conversion\Record;
use Image2WebP\Encoder\Capabilities;
use Image2WebP\Encoder\EncoderFactory;
use Image2WebP\Sizing\ExtraSizes;
use WP_UnitTestCase;

final class ExtraSizesTest extends WP_UnitTestCase {

	private string $work;

	/** @var list<int> */
	private array $uploaded = [];

	public function set_up(): void {
		parent::set_up();
		$this->work = sys_get_temp_dir() . '/i2w-extra-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->work );
	}

	public function tear_down(): void {
		ExtraSizes::register();
		foreach ( $this->uploaded as $id ) {
			$dir = dirname( (string) get_attached_file( $id ) );
			foreach ( glob( $dir . '/*.webp' ) ?: [] as $f ) {
				unlink( $f );
			}
			wp_delete_attachment( $id, true );
		}
		foreach ( glob( $this->work . '/*' ) ?: [] as $f ) {
			unlink( $f );
		}
		rmdir( $this->work );
		parent::tear_down();
	}

	private function upload( int $width, string $ext = 'jpg' ): int {
		$path = $this->work . '/pic' . $width . '-' . bin2hex( random_bytes( 3 ) ) . '.' . $ext;
		$src  = imagecreatefromjpeg( dirname( __DIR__, 2 ) . '/fixtures/calibration/photo-large-33772.jpg' );
		imagejpeg( imagescale( $src, $width, (int) round( $width * 2 / 3 ) ), $path, 85 );
		$id               = self::factory()->attachment->create_upload_object( $path );
		$this->uploaded[] = $id;
		return $id;
	}

	private function unregister(): void {
		foreach ( array_keys( ExtraSizes::SIZES ) as $name ) {
			remove_image_size( $name );
		}
	}

	/** @return array<string,mixed> */
	private function sizes( int $id ): array {
		return (array) ( wp_get_attachment_metadata( $id )['sizes'] ?? [] );
	}

	public function test_new_uploads_get_extra_sizes(): void {
		$sizes = $this->sizes( $this->upload( 2000 ) );
		foreach ( array_keys( ExtraSizes::SIZES ) as $name ) {
			$this->assertArrayHasKey( $name, $sizes );
		}
	}

	public function test_existing_attachment_backfilled_once(): void {
		$this->unregister();
		$id = $this->upload( 2000 );
		$this->assertArrayNotHasKey( 'i2w-640', $this->sizes( $id ) );

		ExtraSizes::register();
		$made = ExtraSizes::ensureFor( $id );
		sort( $made );
		$this->assertSame( [ 'i2w-1280', 'i2w-450', 'i2w-640' ], $made );

		$dir = dirname( (string) get_attached_file( $id ) );
		foreach ( $made as $name ) {
			$this->assertFileExists( $dir . '/' . $this->sizes( $id )[ $name ]['file'] );
		}
		$this->assertSame( [], ExtraSizes::ensureFor( $id ) );
	}

	public function test_skips_sizes_wider_than_source(): void {
		$this->unregister();
		$id = $this->upload( 600 );
		ExtraSizes::register();
		$this->assertSame( [ 'i2w-450' ], ExtraSizes::ensureFor( $id ) );
	}

	public function test_own_metadata_write_sets_and_resets_guard(): void {
		$this->unregister();
		$id = $this->upload( 2000 );
		ExtraSizes::register();
		$seen = null;
		add_filter(
			'wp_update_attachment_metadata',
			static function ( $data ) use ( &$seen ) {
				$seen = ExtraSizes::$updating;
				return $data;
			}
		);
		ExtraSizes::ensureFor( $id );
		$this->assertTrue( $seen );
		$this->assertFalse( ExtraSizes::$updating );
	}

	public function test_hidden_from_size_pickers(): void {
		$names = apply_filters( 'image_size_names_choose', [ 'thumbnail' => 'Thumbnail', 'i2w-640' => 'i2w-640' ] );
		$this->assertArrayNotHasKey( 'i2w-640', $names );
		$this->assertArrayHasKey( 'thumbnail', $names );
	}

	public function test_converter_converts_extra_sizes(): void {
		$this->unregister();
		$id = $this->upload( 2000 );
		ExtraSizes::register();

		$caps = Capabilities::detect();
		$r    = ( new Converter( EncoderFactory::make( $caps ), $caps, null ) )->convert( $id );

		$sizes = $this->sizes( $id );
		$this->assertSame( [ 'i2w-450', 'i2w-640', 'i2w-1280' ], $this->sorted( $r->extraSizes, array_keys( ExtraSizes::SIZES ) ) );
		$dir = dirname( (string) get_attached_file( $id ) );
		foreach ( $r->extraSizes as $name ) {
			$file = $sizes[ $name ]['file'];
			$this->assertArrayHasKey( $file, $r->files );
		}
		$stem = pathinfo( (string) get_attached_file( $id ), PATHINFO_FILENAME );
		$this->assertFileExists( $dir . '/' . $stem . '-640x427.jpg.webp' );
		$this->assertSame( $r->extraSizes, Record::load( $id )->extraSizes );
	}

	public function test_existing_size_file_without_metadata_is_not_overwritten(): void {
		$this->unregister();
		$id  = $this->upload( 2000 );
		$dir = dirname( (string) get_attached_file( $id ) );
		$stem   = pathinfo( (string) get_attached_file( $id ), PATHINFO_FILENAME );
		$target = $dir . '/' . $stem . '-640x427.jpg';
		file_put_contents( $target, 'KNOWN' );
		ExtraSizes::register();

		$made = ExtraSizes::ensureFor( $id );
		$this->assertNotContains( 'i2w-640', $made );
		$this->assertSame( 'KNOWN', file_get_contents( $target ) );
		unlink( $target );
	}

	public function test_big_images_use_the_original_not_the_scaled_copy(): void {
		$this->unregister();
		$id = $this->upload( 3000 );
		$this->assertStringContainsString( '-scaled', (string) get_attached_file( $id ) );
		ExtraSizes::register();

		$this->assertContains( 'i2w-640', ExtraSizes::ensureFor( $id ) );
		$file = $this->sizes( $id )['i2w-640']['file'];
		$this->assertSame( str_replace( '-scaled.jpg', '-640x427.jpg', basename( (string) get_attached_file( $id ) ) ), $file );
	}

	public function test_memory_failure_creates_no_extra_files_and_counts_attempt(): void {
		$this->unregister();
		$id = $this->upload( 2000 );
		ExtraSizes::register();
		add_filter( 'i2w_available_memory', static fn() => 1000 );

		$caps = Capabilities::detect();
		$r    = ( new Converter( EncoderFactory::make( $caps ), $caps, null ) )->convert( $id );

		$this->assertSame( 'not enough memory', $r->error );
		$this->assertSame( 1, $r->attempts );
		$this->assertArrayNotHasKey( 'i2w-640', $this->sizes( $id ) );
		$stem = pathinfo( (string) get_attached_file( $id ), PATHINFO_FILENAME );
		$this->assertSame( [], glob( dirname( (string) get_attached_file( $id ) ) . '/' . $stem . '-640x*' ) ?: [] );
	}

	public function test_uppercase_extension_orphan_is_not_overwritten(): void {
		$this->unregister();
		$id     = $this->upload( 2000, 'JPG' );
		$dir    = dirname( (string) get_attached_file( $id ) );
		$stem   = pathinfo( (string) get_attached_file( $id ), PATHINFO_FILENAME );
		$target = $dir . '/' . $stem . '-640x427.jpg';
		file_put_contents( $target, 'KNOWN' );
		ExtraSizes::register();

		$this->assertNotContains( 'i2w-640', ExtraSizes::ensureFor( $id ) );
		$this->assertSame( 'KNOWN', file_get_contents( $target ) );
		unlink( $target );
	}

	public function test_unaffordable_original_skips_only_the_backfill(): void {
		$this->unregister();
		$id = $this->upload( 5000 );
		ExtraSizes::register();
		// The 2560px scaled copy fits in 100 MB, the 5000px original does not.
		add_filter( 'i2w_available_memory', static fn() => 100000000 );

		$caps = Capabilities::detect();
		$conv = new Converter( EncoderFactory::make( $caps ), $caps, null );
		$r    = $conv->convert( $id );

		$this->assertSame( 'done', $r->state );
		$this->assertNull( $r->error );
		$this->assertSame( 0, $r->attempts );
		$this->assertArrayNotHasKey( 'i2w-640', $this->sizes( $id ) );
		$this->assertSame( [], $r->extraSizesTried );
		$main = basename( (string) get_attached_file( $id ) );
		$this->assertFileExists( dirname( (string) get_attached_file( $id ) ) . '/' . $main . '.webp' );

		// A settled attachment whose only missing work is the unaffordable backfill stays done.
		$again = $conv->convert( $id );
		$this->assertSame( 'done', $again->state );
		$this->assertSame( 0, $again->attempts );
	}

	public function test_backfill_follows_exif_orientation(): void {
		$path = $this->work . '/oriented.jpg';
		$src  = imagecreatefromjpeg( dirname( __DIR__, 2 ) . '/fixtures/calibration/photo-large-33772.jpg' );
		imagejpeg( imagescale( $src, 2000, 1333 ), $path, 85 );
		// This PHP has no EXIF extension, so report orientation 6 through core's own metadata filter
		// (our cheap size check reads it there) and the editor's own hook.
		add_filter(
			'wp_read_image_metadata',
			static function ( $meta, $file ) use ( $path ) {
				if ( str_contains( (string) $file, basename( $path, '.jpg' ) ) ) {
					$meta['orientation'] = 6;
				}
				return $meta;
			},
			10,
			2
		);
		add_filter(
			'wp_image_maybe_exif_rotate',
			static fn( $orientation, $file ) => str_contains( (string) $file, basename( $path, '.jpg' ) ) ? 6 : $orientation,
			10,
			2
		);
		$this->assertSame( 6, (int) ( wp_read_image_metadata( $path )['orientation'] ?? 0 ) );

		$this->unregister();
		$id               = self::factory()->attachment->create_upload_object( $path );
		$this->uploaded[] = $id;
		ExtraSizes::register();

		$this->assertContains( 'i2w-640', ExtraSizes::ensureFor( $id ) );
		$meta = wp_get_attachment_metadata( $id );
		$size = $meta['sizes']['i2w-640'];
		$this->assertGreaterThan( $size['width'], $size['height'] );
		$this->assertEqualsWithDelta( $meta['width'] / $meta['height'], $size['width'] / $size['height'], 0.01 );
	}

	public function test_backfill_that_cannot_succeed_is_tried_once(): void {
		$this->unregister();
		$id = $this->upload( 2000 );
		ExtraSizes::register();
		add_filter( 'wp_image_editors', '__return_empty_array' );

		$caps = Capabilities::detect();
		$r    = ( new Converter( EncoderFactory::make( $caps ), $caps, null ) )->convert( $id );
		remove_all_filters( 'wp_image_editors' );

		$this->assertSame( [], $r->extraSizes );
		$this->assertEqualsCanonicalizing( array_keys( ExtraSizes::SIZES ), $r->extraSizesTried );
		$this->assertSame( $r->extraSizesTried, Record::load( $id )->extraSizesTried );
		$this->assertSame( [], ExtraSizes::missing( $id, $r->extraSizesTried ) );
	}

	/**
	 * @param list<string> $names
	 * @param list<string> $order
	 * @return list<string>
	 */
	private function sorted( array $names, array $order ): array {
		return array_values( array_intersect( $order, $names ) );
	}
}
