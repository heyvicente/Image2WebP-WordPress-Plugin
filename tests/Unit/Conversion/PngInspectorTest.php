<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Unit\Conversion;

use Image2WebP\Conversion\PngInspector;
use PHPUnit\Framework\TestCase;

final class PngInspectorTest extends TestCase {
	private string $dir;

	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/i2w-png-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir );
	}

	protected function tearDown(): void {
		foreach ( glob( $this->dir . '/*' ) ?: [] as $f ) {
			unlink( $f );
		}
		rmdir( $this->dir );
	}

	private function png( \GdImage $im, string $name ): string {
		$path = $this->dir . '/' . $name;
		imagepng( $im, $path );
		return $path;
	}

	private function chunk( string $type, string $data ): string {
		return pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
	}

	/** Inserts a chunk straight after IHDR. */
	private function withChunk( string $path, string $type, string $data ): string {
		$bytes = (string) file_get_contents( $path );
		$at    = 8 + 8 + 13 + 4;
		$out   = $this->dir . '/with-' . $type . '.png';
		file_put_contents( $out, substr( $bytes, 0, $at ) . $this->chunk( $type, $data ) . substr( $bytes, $at ) );
		return $out;
	}

	private function truecolor( int $colours ): \GdImage {
		$im = imagecreatetruecolor( 64, 64 );
		for ( $i = 0; $i < 64 * 64; $i++ ) {
			$c = $i % $colours;
			imagesetpixel( $im, $i % 64, intdiv( $i, 64 ), ( $c << 16 ) | ( ( $c * 7 ) % 256 ) << 8 | 3 );
		}
		return $im;
	}

	public function test_plain_png_is_not_animated(): void {
		$this->assertFalse( PngInspector::isAnimated( $this->png( $this->truecolor( 5 ), 'a.png' ) ) );
	}

	public function test_actl_chunk_before_idat_means_animated(): void {
		$path = $this->withChunk( $this->png( $this->truecolor( 5 ), 'a.png' ), 'acTL', pack( 'NN', 2, 0 ) );
		$this->assertTrue( PngInspector::isAnimated( $path ) );
	}

	public function test_missing_or_non_png_file_is_not_animated(): void {
		$this->assertFalse( PngInspector::isAnimated( $this->dir . '/nope.png' ) );
		file_put_contents( $this->dir . '/x.png', 'not a png' );
		$this->assertFalse( PngInspector::isAnimated( $this->dir . '/x.png' ) );
	}

	public function test_few_colours_is_flat(): void {
		$this->assertTrue( PngInspector::isFlatGraphic( $this->png( $this->truecolor( 5 ), 'flat.png' ) ) );
	}

	public function test_many_colours_is_not_flat(): void {
		$this->assertFalse( PngInspector::isFlatGraphic( $this->png( $this->truecolor( 300 ), 'photo.png' ) ) );
	}

	public function test_palette_png_is_flat(): void {
		$im = imagecreate( 8, 8 );
		imagecolorallocate( $im, 1, 2, 3 );
		$this->assertTrue( PngInspector::isFlatGraphic( $this->png( $im, 'pal.png' ) ) );
	}

	public function test_alpha_png_is_flat(): void {
		$im = imagecreatetruecolor( 64, 64 );
		imagealphablending( $im, false );
		imagesavealpha( $im, true );
		for ( $i = 0; $i < 64 * 64; $i++ ) {
			imagesetpixel( $im, $i % 64, intdiv( $i, 64 ), ( $i % 127 ) << 24 | ( $i % 251 ) << 8 | ( $i * 3 % 256 ) << 16 );
		}
		$this->assertTrue( PngInspector::isFlatGraphic( $this->png( $im, 'alpha.png' ) ) );
	}

	public function test_missing_file_is_not_flat(): void {
		$this->assertFalse( PngInspector::isFlatGraphic( $this->dir . '/nope.png' ) );
	}
}
