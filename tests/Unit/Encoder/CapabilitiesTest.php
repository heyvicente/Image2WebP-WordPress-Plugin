<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Unit\Encoder;

use Image2WebP\Encoder\Capabilities;
use Image2WebP\Encoder\EncodeException;
use Image2WebP\Encoder\EncoderFactory;
use Image2WebP\Encoder\GdEncoder;
use Image2WebP\Encoder\ImagickEncoder;
use Image2WebP\Format;
use PHPUnit\Framework\TestCase;

final class CapabilitiesTest extends TestCase {
	public function test_supports_and_can_tune(): void {
		$c = new Capabilities( 'imagick', [ Format::Webp ] );
		$this->assertTrue( $c->supports( Format::Webp ) );
		$this->assertFalse( $c->supports( Format::Avif ) );
		$this->assertTrue( $c->canTune() );
		$this->assertFalse( ( new Capabilities( 'gd', [ Format::Webp ] ) )->canTune() );
		$this->assertFalse( ( new Capabilities( null, [] ) )->canTune() );
	}

	public function test_detect_matches_the_runtime(): void {
		$c = Capabilities::detect();
		$this->assertContains( $c->engine, [ 'imagick', 'gd', null ] );
		if ( null !== $c->engine ) {
			$this->assertTrue( $c->supports( Format::Webp ) );
		}
		if ( class_exists( \Imagick::class ) && in_array( 'WEBP', \Imagick::queryFormats(), true ) ) {
			$this->assertSame( 'imagick', $c->engine );
		}
	}

	public function test_format_extension_and_mime(): void {
		$this->assertSame( 'webp', Format::Webp->extension() );
		$this->assertSame( 'image/avif', Format::Avif->mime() );
	}

	public function test_factory_picks_engine(): void {
		$this->assertInstanceOf( ImagickEncoder::class, EncoderFactory::make( new Capabilities( 'imagick', [ Format::Webp ] ) ) );
		$this->assertInstanceOf( GdEncoder::class, EncoderFactory::make( new Capabilities( 'gd', [ Format::Webp ] ) ) );
	}

	public function test_factory_throws_without_engine(): void {
		$this->expectException( EncodeException::class );
		EncoderFactory::make( new Capabilities( null, [] ) );
	}
}
