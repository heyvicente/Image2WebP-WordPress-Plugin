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

	private function upload( int $width ): int {
		$path = $this->work . '/pic' . $width . '.jpg';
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
			$this->assertSame( $r->files[ $file ]['webp']['state'] === 'converted', is_file( $dir . '/' . $file . '.webp' ) );
		}
		$this->assertSame( $r->extraSizes, Record::load( $id )->extraSizes );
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
