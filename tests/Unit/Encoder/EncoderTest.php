<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Unit\Encoder;

use Image2WebP\Encoder\AtomicWriter;
use Image2WebP\Encoder\Capabilities;
use Image2WebP\Encoder\EncodeException;
use Image2WebP\Encoder\EncoderFactory;
use Image2WebP\Encoder\Encoder;
use Image2WebP\Encoder\GdEncoder;
use Image2WebP\Encoder\ImagickEncoder;
use Image2WebP\Format;
use PHPUnit\Framework\TestCase;

final class EncoderTest extends TestCase {
	private static string $dir;

	public static function setUpBeforeClass(): void {
		self::$dir = sys_get_temp_dir() . '/i2w-enc-' . bin2hex( random_bytes( 4 ) );
		mkdir( self::$dir . '/out', 0777, true );
		self::makeFixtures( self::$dir );
	}

	public static function tearDownAfterClass(): void {
		foreach ( glob( self::$dir . '/{,out/}*', GLOB_BRACE ) ?: [] as $f ) {
			if ( is_file( $f ) ) {
				unlink( $f );
			}
		}
		@rmdir( self::$dir . '/out' );
		@rmdir( self::$dir );
	}

	private static function makeFixtures( string $dir ): void {
		// photo.jpg: 1200x800 gradient with noise.
		$img = imagecreatetruecolor( 1200, 800 );
		mt_srand( 42 );
		for ( $y = 0; $y < 800; $y += 2 ) {
			for ( $x = 0; $x < 1200; $x += 2 ) {
				$n = mt_rand( 0, 40 );
				$c = imagecolorallocate( $img, min( 255, (int) ( $x / 1200 * 215 ) + $n ), min( 255, (int) ( $y / 800 * 215 ) + $n ), min( 255, 120 + $n ) );
				imagefilledrectangle( $img, $x, $y, $x + 1, $y + 1, $c );
			}
		}
		imagejpeg( $img, $dir . '/photo.jpg', 95 );

		// rotated.jpg: same stored 1200x800 with EXIF orientation 6.
		// Imagick does not write the tag, so splice a minimal EXIF APP1 segment in after SOI.
		$tiff = "MM\x00\x2A\x00\x00\x00\x08" . "\x00\x01" . "\x01\x12\x00\x03\x00\x00\x00\x01\x00\x06\x00\x00" . "\x00\x00\x00\x00";
		$app1 = "\xFF\xE1" . pack( 'n', 2 + 6 + strlen( $tiff ) ) . "Exif\0\0" . $tiff;
		$jpeg = (string) file_get_contents( $dir . '/photo.jpg' );
		file_put_contents( $dir . '/rotated.jpg', substr( $jpeg, 0, 2 ) . $app1 . substr( $jpeg, 2 ) );

		// alpha.png: 400x400, top-left corner fully transparent.
		$png = imagecreatetruecolor( 400, 400 );
		imagealphablending( $png, false );
		imagesavealpha( $png, true );
		imagefill( $png, 0, 0, imagecolorallocatealpha( $png, 0, 0, 0, 127 ) );
		imagefilledellipse( $png, 200, 200, 200, 200, imagecolorallocatealpha( $png, 200, 30, 30, 0 ) );
		imagepng( $png, $dir . '/alpha.png' );

		// profiled.png: (100,200,100) tagged with a wide-gamut Adobe RGB profile.
		$tagged = new \Imagick();
		$tagged->newImage( 8, 8, new \ImagickPixel( 'rgb(100,200,100)' ) );
		$tagged->setImageFormat( 'png' );
		$tagged->profileImage( 'icc', (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/AdobeCompat-v2.icc' ) );
		$tagged->writeImage( $dir . '/profiled.png' );

		file_put_contents( $dir . '/not-an-image.jpg', 'this is plain text, not an image' );
	}

	private function fx( string $name ): string {
		return self::$dir . '/' . $name;
	}

	private function tmp( string $name ): string {
		return self::$dir . '/out/' . $name;
	}

	/** @return array<string, array{0: class-string<Encoder>}> */
	public static function encoders(): array {
		return [
			'imagick' => [ ImagickEncoder::class ],
			'gd'      => [ GdEncoder::class ],
		];
	}

	private function make( string $class, ?Format $format = null ): Encoder {
		if ( ImagickEncoder::class === $class ) {
			if ( ! class_exists( \Imagick::class ) || ! in_array( 'WEBP', \Imagick::queryFormats(), true ) ) {
				$this->markTestSkipped( 'Imagick with WebP is not available.' );
			}
			if ( Format::Avif === $format && 'imagick' !== Capabilities::detect()->engineFor( Format::Avif ) ) {
				$this->markTestSkipped( 'Imagick lacks AVIF.' );
			}
		} else {
			if ( ! function_exists( 'imagewebp' ) || ! ( imagetypes() & IMG_WEBP ) ) {
				$this->markTestSkipped( 'GD lacks WebP.' );
			}
			if ( Format::Avif === $format && ! function_exists( 'imageavif' ) ) {
				$this->markTestSkipped( 'GD lacks AVIF.' );
			}
		}
		return new $class();
	}

	/** @dataProvider encoders */
	public function test_encodes_webp_smaller_than_jpeg( string $class ): void {
		$e     = $this->make( $class );
		$bytes = $e->encode( $this->fx( 'photo.jpg' ), $this->tmp( "out-$class.webp" ), Format::Webp, 75 );
		$this->assertSame( filesize( $this->tmp( "out-$class.webp" ) ), $bytes );
		$this->assertSame( 'image/webp', mime_content_type( $this->tmp( "out-$class.webp" ) ) );
		$this->assertLessThan( filesize( $this->fx( 'photo.jpg' ) ), $bytes );
	}

	/** @dataProvider encoders */
	public function test_encodes_avif( string $class ): void {
		$e     = $this->make( $class, Format::Avif );
		$bytes = $e->encode( $this->fx( 'photo.jpg' ), $this->tmp( "out-$class.avif" ), Format::Avif, 60 );
		$this->assertGreaterThan( 0, $bytes );
		$this->assertSame( 'image/avif', mime_content_type( $this->tmp( "out-$class.avif" ) ) );
	}

	/** @dataProvider encoders */
	public function test_lossless_webp( string $class ): void {
		$e = $this->make( $class );
		$e->encode( $this->fx( 'alpha.png' ), $this->tmp( "ll-$class.webp" ), Format::Webp, 75, true );
		$this->assertSame( 'image/webp', mime_content_type( $this->tmp( "ll-$class.webp" ) ) );
		$this->assertStringContainsString( 'VP8L', substr( (string) file_get_contents( $this->tmp( "ll-$class.webp" ) ), 0, 32 ) );
	}

	/** @dataProvider encoders */
	public function test_keeps_transparency( string $class ): void {
		$e = $this->make( $class );
		$e->encode( $this->fx( 'alpha.png' ), $this->tmp( "a-$class.webp" ), Format::Webp, 80 );
		$img = imagecreatefromwebp( $this->tmp( "a-$class.webp" ) );
		$this->assertNotFalse( $img );
		$corner = imagecolorsforindex( $img, imagecolorat( $img, 2, 2 ) );
		$centre = imagecolorsforindex( $img, imagecolorat( $img, 200, 200 ) );
		$this->assertSame( 127, $corner['alpha'] );
		$this->assertSame( 0, $centre['alpha'] );
	}

	/** @dataProvider encoders */
	public function test_applies_exif_orientation_and_strips_metadata( string $class ): void {
		$e = $this->make( $class );
		$e->encode( $this->fx( 'rotated.jpg' ), $this->tmp( "r-$class.webp" ), Format::Webp, 75 );
		[ $w, $h ] = $e->dimensions( $this->tmp( "r-$class.webp" ) );
		$this->assertSame( [ 800, 1200 ], [ $w, $h ] );
		$this->assertStringNotContainsString( 'Exif', (string) file_get_contents( $this->tmp( "r-$class.webp" ) ) );
	}

	public function test_fixture_is_stored_landscape_with_orientation_6(): void {
		$this->assertSame( [ 1200, 800 ], array_slice( getimagesize( $this->fx( 'rotated.jpg' ) ), 0, 2 ) );
		$this->assertSame( \Imagick::ORIENTATION_RIGHTTOP, ( new \Imagick( $this->fx( 'rotated.jpg' ) ) )->getImageOrientation() );
	}

	/** @dataProvider encoders */
	public function test_luma_returns_requested_width( string $class ): void {
		$e = $this->make( $class );
		[ $px, $w, $h ] = $e->luma( $this->fx( 'photo.jpg' ), 256 );
		$this->assertSame( [ 256, 171 ], [ $w, $h ] );
		$this->assertCount( 256 * 171, $px );
		$this->assertGreaterThanOrEqual( 0, min( $px ) );
		$this->assertLessThanOrEqual( 255, max( $px ) );
	}

	public function test_write_is_atomic(): void {
		try {
			AtomicWriter::write( $this->tmp( 'x.webp' ), static fn( $p ) => throw new EncodeException( 'boom' ) );
		} catch ( EncodeException ) {
			// Expected.
		}
		$this->assertFileDoesNotExist( $this->tmp( 'x.webp' ) );
		$this->assertSame( [], glob( $this->tmp( 'x.webp' ) . '.tmp-*' ) );
	}

	public function test_write_cleans_up_partial_temp_file(): void {
		try {
			AtomicWriter::write(
				$this->tmp( 'y.webp' ),
				static function ( $p ) {
					file_put_contents( $p, 'partial' );
					throw new \RuntimeException( 'died midway' );
				}
			);
			$this->fail( 'Expected an exception.' );
		} catch ( EncodeException ) {
			$this->assertSame( [], glob( $this->tmp( 'y.webp' ) . '.tmp-*' ) );
			$this->assertFileDoesNotExist( $this->tmp( 'y.webp' ) );
		}
	}

	/** @dataProvider encoders */
	public function test_bad_input_throws( string $class ): void {
		$e = $this->make( $class );
		$this->expectException( EncodeException::class );
		$e->encode( $this->fx( 'not-an-image.jpg' ), $this->tmp( 'o.webp' ), Format::Webp, 75 );
	}

	/** @dataProvider encoders */
	public function test_bad_input_leaves_no_files( string $class ): void {
		$e = $this->make( $class );
		try {
			$e->encode( $this->fx( 'not-an-image.jpg' ), $this->tmp( 'p.webp' ), Format::Webp, 75 );
		} catch ( EncodeException ) {
			// Expected.
		}
		$this->assertSame( [], glob( $this->tmp( 'p.webp*' ) ) );
	}

	public function test_imagick_converts_embedded_profile_to_srgb(): void {
		$e = $this->make( ImagickEncoder::class );
		$e->encode( $this->fx( 'profiled.png' ), $this->tmp( 'profiled.webp' ), Format::Webp, 100, true );

		$out = new \Imagick( $this->tmp( 'profiled.webp' ) );
		$this->assertSame( [], $out->getImageProfiles( '*', false ) );
		$px = $out->getImagePixelColor( 2, 2 )->getColor();
		// Raw values would be (100,200,100); converted to sRGB the red clips near 0 and blue drops.
		$this->assertLessThanOrEqual( 20, $px['r'] );
		$this->assertEqualsWithDelta( 201, $px['g'], 10 );
		$this->assertEqualsWithDelta( 92, $px['b'], 10 );
	}

	public function test_factory_routes_avif_to_gd_when_imagick_cannot(): void {
		$this->make( ImagickEncoder::class );
		$this->make( GdEncoder::class, Format::Avif );
		$caps = new Capabilities( 'imagick', [ Format::Webp, Format::Avif ], [ 'webp' => 'imagick', 'avif' => 'gd' ] );
		$e    = EncoderFactory::make( $caps );

		$e->encode( $this->fx( 'photo.jpg' ), $this->tmp( 'routed.avif' ), Format::Avif, 60 );
		$this->assertSame( 'image/avif', mime_content_type( $this->tmp( 'routed.avif' ) ) );
		$e->encode( $this->fx( 'photo.jpg' ), $this->tmp( 'routed.webp' ), Format::Webp, 60 );
		$this->assertSame( 'image/webp', mime_content_type( $this->tmp( 'routed.webp' ) ) );
		$this->assertSame( [ 1200, 800 ], $e->dimensions( $this->fx( 'photo.jpg' ) ) );
	}
}
