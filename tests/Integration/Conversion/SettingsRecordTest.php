<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Integration\Conversion;

use Image2WebP\Conversion\Record;
use Image2WebP\Encoder\Capabilities;
use Image2WebP\Format;
use Image2WebP\Settings;
use WP_UnitTestCase;

final class SettingsRecordTest extends WP_UnitTestCase {

	public function test_settings_defaults_and_setters(): void {
		$s = new Settings();
		$this->assertSame( 'normal', $s->mode() );
		$this->assertFalse( $s->avif() );
		$this->assertFalse( $s->paused() );

		$s->setMode( 'gentle' );
		$s->setAvif( true );
		$s->setPaused( true );
		$this->assertSame( 'gentle', $s->mode() );
		$this->assertTrue( $s->avif() );
		$this->assertTrue( $s->paused() );

		$s->setMode( 'bogus' );
		$s->setAvif( false );
		$this->assertSame( 'normal', $s->mode() );
		$this->assertFalse( $s->avif() );
	}

	public function test_enabled_formats_follow_switch_and_support(): void {
		$s    = new Settings();
		$caps = new Capabilities( 'imagick', [ Format::Webp, Format::Avif ] );
		$this->assertSame( [ Format::Webp ], $s->enabledFormats( $caps ) );
		$s->setAvif( true );
		$this->assertSame( [ Format::Webp, Format::Avif ], $s->enabledFormats( $caps ) );
		$this->assertSame( [ Format::Webp ], $s->enabledFormats( new Capabilities( 'gd', [ Format::Webp ] ) ) );
	}

	public function test_record_round_trip_and_our_files(): void {
		$id            = self::factory()->post->create();
		$r             = Record::load( $id );
		$this->assertSame( 'pending', $r->state );
		$r->state                      = 'done';
		$r->attempts                   = 2;
		$r->quality                    = [ 'webp' => 77 ];
		$r->files['a.jpg']['webp']     = [ 'state' => 'converted', 'bytes' => 5, 'source_bytes' => 9 ];
		$r->files['a.jpg']['avif']     = [ 'state' => 'foreign', 'bytes' => 5, 'source_bytes' => 9 ];
		$r->files['b.jpg']['webp']     = [ 'state' => 'kept-original', 'bytes' => 9, 'source_bytes' => 9 ];
		$r->save();

		$again = Record::load( $id );
		$this->assertSame( 'done', $again->state );
		$this->assertSame( 2, $again->attempts );
		$this->assertSame( [ 'webp' => 77 ], $again->quality );
		$this->assertSame( 'done', get_post_meta( $id, Record::STATE_META, true ) );
		$this->assertTrue( $again->hasOutput( 'a.jpg', Format::Webp ) );
		$this->assertFalse( $again->hasOutput( 'a.jpg', Format::Avif ) );
		$this->assertSame( [ '/up/a.jpg.webp' ], $again->ourFiles( '/up/' ) );
	}
}
