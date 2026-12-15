<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Integration\Conversion;

use Image2WebP\Conversion\Converter;
use Image2WebP\Conversion\QualityTuner;
use Image2WebP\Conversion\Record;
use Image2WebP\Conversion\Stats;
use Image2WebP\Conversion\Tuning;
use Image2WebP\Encoder\Capabilities;
use Image2WebP\Encoder\EncodeException;
use Image2WebP\Encoder\Encoder;
use Image2WebP\Encoder\EncoderFactory;
use Image2WebP\Format;
use Image2WebP\Settings;
use WP_UnitTestCase;

final class ConverterTest extends WP_UnitTestCase {

	private string $work;
	private Capabilities $caps;
	private SpyEncoder $spy;

	/** @var list<int> */
	private array $uploaded = [];

	public function set_up(): void {
		parent::set_up();
		$this->work = sys_get_temp_dir() . '/i2w-conv-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->work );
		$this->caps = Capabilities::detect();
		$this->spy  = new SpyEncoder( EncoderFactory::make( $this->caps ) );
		delete_option( Settings::AVIF );
		( new Stats() )->reset();
	}

	public function tear_down(): void {
		foreach ( $this->uploaded as $id ) {
			foreach ( $this->siblings( $id, '*.{webp,avif}' ) as $f ) {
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

	private function converter( bool $tuned = true ): Converter {
		$tuner = $tuned ? new QualityTuner( $this->spy, sys_get_temp_dir() ) : null;
		return new Converter( $this->spy, $this->caps, $tuner );
	}

	private function fixtures(): string {
		return dirname( __DIR__, 2 ) . '/fixtures/calibration';
	}

	/** Builds a file in the work dir and uploads it to the Media Library. */
	private function upload( string $name ): int {
		$path = $this->work . '/' . $name;
		switch ( $name ) {
			case 'photo.jpg': // 1200x800: core makes 150, 300, 768 and 1024 wide sizes.
				$src = imagecreatefromjpeg( $this->fixtures() . '/photo-large-33772.jpg' );
				imagejpeg( imagescale( $src, 1200, 800 ), $path, 90 );
				break;
			case 'tiny-optimised.png':
				// A smooth truecolour gradient: PNG filters shrink it to ~160 bytes, lossy WebP needs more.
				$im = imagecreatetruecolor( 64, 64 );
				for ( $y = 0; $y < 64; $y++ ) {
					for ( $x = 0; $x < 64; $x++ ) {
						imagesetpixel( $im, $x, $y, ( ( $x * 2 % 256 ) << 16 ) | ( ( $y * 2 % 256 ) << 8 ) | ( ( $x + $y ) % 256 ) );
					}
				}
				imagepng( $im, $path, 9 );
				break;
			case 'animated.png':
				$im = imagecreatetruecolor( 40, 40 );
				imagepng( $im, $path );
				$bytes = (string) file_get_contents( $path );
				$data  = pack( 'NN', 2, 0 );
				$actl  = pack( 'N', 8 ) . 'acTL' . $data . pack( 'N', crc32( 'acTL' . $data ) );
				$at    = 8 + 8 + 13 + 4;
				file_put_contents( $path, substr( $bytes, 0, $at ) . $actl . substr( $bytes, $at ) );
				break;
			case 'flat.png':
				copy( $this->fixtures() . '/screenshot-ui.png', $path );
				break;
			case 'anim.gif':
				copy( ABSPATH . '../vendor/wp-phpunit/wp-phpunit/data/images/test-image.gif', $path );
				break;
			default:
				$this->fail( "Unknown fixture $name" );
		}
		$id               = self::factory()->attachment->create_upload_object( $path );
		$this->uploaded[] = $id;
		return $id;
	}

	/** @return list<string> Files in the attachment's folder named after its main file. */
	private function siblings( int $id, string $pattern ): array {
		$stem = pathinfo( (string) get_attached_file( $id ), PATHINFO_FILENAME );
		return glob( $this->dir( $id ) . '/' . $stem . $pattern, GLOB_BRACE ) ?: [];
	}

	private function dir( int $id ): string {
		return dirname( (string) get_attached_file( $id ) );
	}

	/** @return list<string> */
	private function allFilenames( int $id ): array {
		$meta  = wp_get_attachment_metadata( $id );
		$names = [ basename( (string) get_attached_file( $id ) ) ];
		foreach ( $meta['sizes'] as $size ) {
			$names[] = $size['file'];
		}
		return array_values( array_unique( $names ) );
	}

	public function test_converts_main_file_and_every_size(): void {
		$id = $this->upload( 'photo.jpg' );
		$r  = $this->converter()->convert( $id );

		$this->assertSame( 'done', $r->state );
		$this->assertGreaterThanOrEqual( 4, count( $this->allFilenames( $id ) ) );
		foreach ( $this->allFilenames( $id ) as $f ) {
			$this->assertFileExists( $this->dir( $id ) . "/$f.webp" );
			$this->assertSame( 'converted', $r->files[ $f ]['webp']['state'] );
		}
		$this->assertSame( 'done', get_post_meta( $id, Record::STATE_META, true ) );
		$this->assertSame( 'done', Record::load( $id )->state );
		$this->assertGreaterThanOrEqual( Tuning::WEBP_MIN, $r->quality['webp'] );
		$this->assertLessThanOrEqual( Tuning::WEBP_MAX, $r->quality['webp'] );
	}

	public function test_sweeps_old_orphan_temp_files_but_not_fresh_ones(): void {
		$id    = $this->upload( 'photo.jpg' );
		$main  = (string) get_attached_file( $id );
		$old   = $main . '.webp.i2w-lossy-deadbeef';
		$fresh = $main . '.webp.i2w-lossy-cafef00d';
		file_put_contents( $old, 'x' );
		file_put_contents( $fresh, 'x' );
		touch( $old, time() - 3600 );

		$this->converter()->convert( $id );

		$this->assertFileDoesNotExist( $old );
		$this->assertFileExists( $fresh );
		unlink( $fresh );
	}

	public function test_original_files_untouched(): void {
		$id     = $this->upload( 'photo.jpg' );
		$before = [];
		foreach ( $this->allFilenames( $id ) as $f ) {
			$before[ $f ] = md5_file( $this->dir( $id ) . '/' . $f );
		}
		$this->converter()->convert( $id );
		foreach ( $before as $f => $md5 ) {
			$this->assertSame( $md5, md5_file( $this->dir( $id ) . '/' . $f ), $f );
		}
	}

	public function test_fires_converted_action(): void {
		$seen = null;
		add_action(
			'i2w_attachment_converted',
			static function ( int $id, Record $r ) use ( &$seen ): void {
				$seen = [ $id, $r->state ];
			},
			10,
			2
		);
		$id = $this->upload( 'photo.jpg' );
		$this->converter( false )->convert( $id );
		$this->assertSame( [ $id, 'done' ], $seen );
	}

	public function test_never_worse_keeps_original(): void {
		$id = $this->upload( 'tiny-optimised.png' );
		$r  = $this->converter( false )->convert( $id );
		$f  = basename( (string) get_attached_file( $id ) );

		$this->assertSame( 'done', $r->state );
		$this->assertSame( 'kept-original', $r->files[ $f ]['webp']['state'] );
		$this->assertFileDoesNotExist( $this->dir( $id ) . "/$f.webp" );
		$this->assertSame( [], $this->siblings( $id, '*.i2w-*' ) );
		$this->assertSame( [], $r->ourFiles( $this->dir( $id ) ) );
	}

	public function test_flat_png_uses_smaller_of_lossless_and_lossy(): void {
		$id   = $this->upload( 'flat.png' );
		$r    = $this->converter( false )->convert( $id );
		$main = basename( (string) get_attached_file( $id ) );
		$src  = $this->dir( $id ) . '/' . $main;

		$this->assertSame( 'converted', $r->files[ $main ]['webp']['state'] );
		$enc   = EncoderFactory::make( $this->caps );
		$lossy = $enc->encode( $src, $this->work . '/lossy.webp', Format::Webp, Tuning::WEBP_FIXED );
		$ll    = $enc->encode( $src, $this->work . '/ll.webp', Format::Webp, Tuning::WEBP_FIXED, true );
		$this->assertSame( min( $lossy, $ll ), $r->files[ $main ]['webp']['bytes'] );
		$this->assertSame( min( $lossy, $ll ), filesize( $src . '.webp' ) );
		$this->assertContains( true, array_column( $this->spy->calls, 'lossless' ) );
	}

	public function test_skips_animated_png(): void {
		$id = $this->upload( 'animated.png' );
		$r  = $this->converter()->convert( $id );
		$this->assertSame( 'done', $r->state );
		$this->assertSame( [], $r->files );
		$this->assertSame( [], $this->siblings( $id, '*.webp' ) );
		$this->assertSame( [], $this->spy->calls );
	}

	public function test_skips_non_jpeg_png(): void {
		$id = $this->upload( 'anim.gif' );
		$r  = $this->converter()->convert( $id );
		$this->assertSame( 'done', $r->state );
		$this->assertSame( [], $r->files );
		$this->assertSame( [], $this->spy->calls );
	}

	public function test_second_run_does_nothing(): void {
		$id = $this->upload( 'photo.jpg' );
		$this->converter()->convert( $id );
		$mtimes = $this->mtimes( $id );
		$calls  = count( $this->spy->calls );

		$this->converter()->convert( $id );

		$this->assertSame( $calls, count( $this->spy->calls ) );
		$this->assertSame( $mtimes, $this->mtimes( $id ) );
	}

	/** @return array<string,int> */
	private function mtimes( int $id ): array {
		clearstatcache();
		$out = [];
		foreach ( $this->siblings( $id, '*.{webp,avif}' ) as $f ) {
			$out[ basename( $f ) ] = (int) filemtime( $f );
		}
		ksort( $out );
		return $out;
	}

	public function test_force_reencodes(): void {
		$id = $this->upload( 'photo.jpg' );
		$this->converter( false )->convert( $id );
		$one = $this->dir( $id ) . '/' . basename( (string) get_attached_file( $id ) ) . '.webp';
		touch( $one, time() - 1000 );
		$calls = count( $this->spy->calls );

		$r        = Record::load( $id );
		$r->force = true;
		$r->save();
		$r = $this->converter( false )->convert( $id );

		$this->assertGreaterThan( $calls, count( $this->spy->calls ) );
		clearstatcache();
		$this->assertGreaterThan( time() - 100, filemtime( $one ) );
		$this->assertFalse( $r->force );
		$this->assertFalse( Record::load( $id )->force );
		$this->assertSame( 'done', $r->state );
	}

	public function test_avif_only_fills_missing_format(): void {
		if ( ! $this->caps->supports( Format::Avif ) ) {
			$this->markTestSkipped( 'No AVIF encoder.' );
		}
		$id = $this->upload( 'photo.jpg' );
		$this->converter( false )->convert( $id );
		$webp = $this->mtimes( $id );
		foreach ( $this->siblings( $id, '*.webp' ) as $f ) {
			touch( $f, time() - 1000 );
		}
		$webp = $this->mtimes( $id );

		( new Settings() )->setAvif( true );
		$r = $this->converter( false )->convert( $id );

		$this->assertSame( $webp, array_intersect_key( $this->mtimes( $id ), $webp ) );
		foreach ( $this->allFilenames( $id ) as $f ) {
			$this->assertFileExists( $this->dir( $id ) . "/$f.avif" );
			$this->assertSame( 'converted', $r->files[ $f ]['avif']['state'] );
		}
		$this->assertSame( Tuning::AVIF_FIXED, $r->quality['avif'] );
	}

	public function test_small_sizes_get_quality_bump(): void {
		$id = $this->upload( 'photo.jpg' );
		$this->converter( false )->convert( $id );
		$meta = wp_get_attachment_metadata( $id );
		$seen = 0;
		foreach ( $this->spy->calls as $call ) {
			$width = $call['source'] === basename( (string) get_attached_file( $id ) ) ? $meta['width'] : null;
			foreach ( $meta['sizes'] as $size ) {
				if ( $size['file'] === $call['source'] ) {
					$width = $size['width'];
				}
			}
			$expected = $width <= Tuning::SMALL_WIDTH ? Tuning::WEBP_FIXED + Tuning::SMALL_BUMP : Tuning::WEBP_FIXED;
			$this->assertSame( $expected, $call['quality'], $call['source'] );
			$seen += $width <= Tuning::SMALL_WIDTH ? 1 : 0;
		}
		$this->assertGreaterThanOrEqual( 2, $seen );
	}

	public function test_uses_fixed_quality_without_tuner(): void {
		$r = $this->converter( false )->convert( $this->upload( 'photo.jpg' ) );
		$this->assertSame( Tuning::WEBP_FIXED, $r->quality['webp'] );
	}

	public function test_tuner_failure_falls_back_to_fixed_quality(): void {
		$broken = new class( $this->spy ) implements Encoder {
			public function __construct( private readonly Encoder $inner ) {}
			public function encode( string $source, string $dest, Format $format, int $quality, bool $lossless = false ): int {
				return $this->inner->encode( $source, $dest, $format, $quality, $lossless );
			}
			public function luma( string $file, int $width ): array {
				throw new \InvalidArgumentException( 'dimension mismatch' );
			}
			public function dimensions( string $file ): array {
				return $this->inner->dimensions( $file );
			}
		};
		$conv = new Converter( $this->spy, $this->caps, new QualityTuner( $broken, sys_get_temp_dir() ) );
		$r    = $conv->convert( $this->upload( 'photo.jpg' ) );
		$this->assertSame( 'done', $r->state );
		$this->assertSame( Tuning::WEBP_FIXED, $r->quality['webp'] );
	}

	public function test_huge_image_fails_gracefully(): void {
		add_filter( 'i2w_available_memory', static fn() => 1000 );
		$id = $this->upload( 'photo.jpg' );

		$r = $this->converter()->convert( $id );
		$this->assertSame( 'pending', $r->state );
		$this->assertSame( 1, $r->attempts );
		$this->assertSame( 'not enough memory', $r->error );
		$this->assertSame( [], $this->spy->calls );

		$this->converter()->convert( $id );
		$r = $this->converter()->convert( $id );
		$this->assertSame( 'failed', $r->state );
		$this->assertSame( Record::MAX_ATTEMPTS, $r->attempts );
		$this->assertSame( 'failed', get_post_meta( $id, Record::STATE_META, true ) );
	}

	public function test_encode_failure_retries_then_fails(): void {
		$id   = $this->upload( 'photo.jpg' );
		$meta = wp_get_attachment_metadata( $id );
		$bad  = $meta['sizes']['medium']['file'];
		file_put_contents( $this->dir( $id ) . '/' . $bad, 'not an image' );

		$r = $this->converter( false )->convert( $id );
		$this->assertSame( 'pending', $r->state );
		$this->assertSame( 1, $r->attempts );
		$this->assertNotEmpty( $r->error );
		$this->assertSame( 'failed', $r->files[ $bad ]['webp']['state'] );
		$this->assertFileDoesNotExist( $this->dir( $id ) . "/$bad.webp" );
		$main = basename( (string) get_attached_file( $id ) );
		$this->assertSame( 'converted', $r->files[ $main ]['webp']['state'] );

		$this->converter( false )->convert( $id );
		$r = $this->converter( false )->convert( $id );
		$this->assertSame( 'failed', $r->state );
		$this->assertSame( Record::MAX_ATTEMPTS, $r->attempts );
	}

	public function test_stats_accumulate(): void {
		$id = $this->upload( 'photo.jpg' );
		$r  = $this->converter( false )->convert( $id );

		$saved = 0;
		$count = 0;
		foreach ( $r->files as $formats ) {
			foreach ( $formats as $e ) {
				if ( 'converted' === $e['state'] ) {
					++$count;
					$saved += $e['source_bytes'] - $e['bytes'];
				}
			}
		}
		$this->assertGreaterThan( 0, $count );
		$this->assertSame( [ 'converted' => $count, 'bytes_saved' => $saved ], ( new Stats() )->get() );
	}

	public function test_foreign_sibling_left_alone(): void {
		$id      = $this->upload( 'photo.jpg' );
		$main    = basename( (string) get_attached_file( $id ) );
		$foreign = $this->dir( $id ) . "/$main.webp";
		file_put_contents( $foreign, 'made by another optimiser' );
		$md5 = md5_file( $foreign );

		$r = $this->converter( false )->convert( $id );

		$this->assertSame( $md5, md5_file( $foreign ) );
		$this->assertSame( 'foreign', $r->files[ $main ]['webp']['state'] );
		$this->assertNotContains( $foreign, $r->ourFiles( $this->dir( $id ) ) );
		$this->assertFalse( $r->hasOutput( $main, Format::Webp ) );
		$this->assertSame( 'done', $r->state );
		// The other sizes are still ours.
		$other = array_values( array_diff( $this->allFilenames( $id ), [ $main ] ) )[0];
		$this->assertTrue( $r->hasOutput( $other, Format::Webp ) );
	}

	public function test_failed_forced_reencode_keeps_ownership(): void {
		$id   = $this->upload( 'photo.jpg' );
		$main = basename( (string) get_attached_file( $id ) );
		$this->converter( false )->convert( $id );

		$r        = Record::load( $id );
		$r->force = true;
		$r->save();
		$throwing = new class( $this->spy ) implements Encoder {
			public function __construct( private readonly Encoder $inner ) {}
			public function encode( string $source, string $dest, Format $format, int $quality, bool $lossless = false ): int {
				throw new EncodeException( 'boom' );
			}
			public function luma( string $file, int $width ): array {
				return $this->inner->luma( $file, $width );
			}
			public function dimensions( string $file ): array {
				return $this->inner->dimensions( $file );
			}
		};
		$r = ( new Converter( $throwing, $this->caps, null ) )->convert( $id );

		$this->assertSame( 'pending', $r->state );
		$this->assertSame( 'converted', $r->files[ $main ]['webp']['state'] );
		$this->assertContains( $this->dir( $id ) . "/$main.webp", $r->ourFiles( $this->dir( $id ) ) );
		$r = $this->converter( false )->convert( $id );
		$this->assertSame( 'converted', $r->files[ $main ]['webp']['state'] );
	}

	public function test_attempt_is_saved_before_encoding(): void {
		$id    = $this->upload( 'photo.jpg' );
		$seen  = [];
		$probe = new class( $this->spy, $seen ) implements Encoder {
			public function __construct( private readonly Encoder $inner, public array &$seen ) {}
			public function encode( string $source, string $dest, Format $format, int $quality, bool $lossless = false ): int {
				$this->seen[] = (int) ( get_post_meta( $GLOBALS['i2w_probe_id'], Record::META, true )['attempts'] ?? -1 );
				return $this->inner->encode( $source, $dest, $format, $quality, $lossless );
			}
			public function luma( string $file, int $width ): array {
				return $this->inner->luma( $file, $width );
			}
			public function dimensions( string $file ): array {
				return $this->inner->dimensions( $file );
			}
		};
		$GLOBALS['i2w_probe_id'] = $id;
		( new Converter( $probe, $this->caps, null ) )->convert( $id );
		$this->assertSame( 1, $seen[0] );
		$this->assertSame( 0, Record::load( $id )->attempts, 'Reset on success.' );
	}

	public function test_fully_converted_image_is_not_failed_for_memory(): void {
		$id = $this->upload( 'photo.jpg' );
		$this->converter( false )->convert( $id );
		add_filter( 'i2w_available_memory', static fn() => 1000 );
		$r = $this->converter( false )->convert( $id );
		$this->assertSame( 'done', $r->state );
		$this->assertNull( $r->error );
	}

	/** Converts the image with another optimiser's copy of its main file in place, then that copy goes. */
	private function foreignThatDisappears(): array {
		$id      = $this->upload( 'photo.jpg' );
		$main    = basename( (string) get_attached_file( $id ) );
		$foreign = $this->dir( $id ) . "/$main.webp";
		file_put_contents( $foreign, 'made by another optimiser' );
		$this->assertSame( 'foreign', $this->converter( false )->convert( $id )->files[ $main ]['webp']['state'] );
		unlink( $foreign ); // The other optimiser was turned off and removed its copies.
		return [ $id, $main, $foreign ];
	}

	public function test_forced_run_converts_a_foreign_copy_that_disappeared(): void {
		[ $id, $main, $foreign ] = $this->foreignThatDisappears();
		$r        = Record::load( $id );
		$r->force = true;
		$r->save();

		$r = $this->converter( false )->convert( $id );

		$this->assertSame( 'converted', $r->files[ $main ]['webp']['state'] );
		$this->assertFileExists( $foreign );
		$this->assertContains( $foreign, $r->ourFiles( $this->dir( $id ) ) );
	}

	public function test_pending_run_converts_a_foreign_copy_that_disappeared(): void {
		[ $id, $main, $foreign ] = $this->foreignThatDisappears();
		$r        = Record::load( $id );
		$r->state = 'pending';
		$r->save();

		$r = $this->converter( false )->convert( $id );

		$this->assertSame( 'converted', $r->files[ $main ]['webp']['state'] );
		$this->assertFileExists( $foreign );
	}

	public function test_foreign_copy_still_in_place_stays_foreign_on_a_forced_run(): void {
		$id      = $this->upload( 'photo.jpg' );
		$main    = basename( (string) get_attached_file( $id ) );
		$foreign = $this->dir( $id ) . "/$main.webp";
		file_put_contents( $foreign, 'made by another optimiser' );
		$this->converter( false )->convert( $id );
		$r        = Record::load( $id );
		$r->force = true;
		$r->save();

		$r = $this->converter( false )->convert( $id );

		$this->assertSame( 'foreign', $r->files[ $main ]['webp']['state'] );
		$this->assertSame( 'made by another optimiser', file_get_contents( $foreign ) );
	}

	public function test_forced_reencode_that_keeps_the_original_purges_page_caches_once(): void {
		$id   = $this->upload( 'photo.jpg' );
		$main = basename( (string) get_attached_file( $id ) );
		$this->converter( false )->convert( $id );
		$this->assertFileExists( $this->dir( $id ) . "/$main.webp" );
		update_option( \Image2WebP\Delivery\CachePurger::OPTION, time(), false ); // Just purged: a throttled purge would wait.
		$purged = 0;
		add_action(
			'i2w_purge_caches_done',
			static function () use ( &$purged ): void {
				++$purged;
			}
		);
		$r        = Record::load( $id );
		$r->force = true;
		$r->save();
		$bigger = new class( $this->spy ) implements Encoder {
			public function __construct( private readonly Encoder $inner ) {}
			public function encode( string $source, string $dest, Format $format, int $quality, bool $lossless = false ): int {
				$this->inner->encode( $source, $dest, $format, $quality, $lossless );
				return PHP_INT_MAX; // Larger than the original: the original is kept.
			}
			public function luma( string $file, int $width ): array {
				return $this->inner->luma( $file, $width );
			}
			public function dimensions( string $file ): array {
				return $this->inner->dimensions( $file );
			}
		};

		$r = ( new Converter( $bigger, $this->caps, null ) )->convert( $id );

		$this->assertSame( 'kept-original', $r->files[ $main ]['webp']['state'] );
		$this->assertFileDoesNotExist( $this->dir( $id ) . "/$main.webp" );
		$this->assertSame( 1, $purged, 'Cached pages served the deleted copy: purged at once, and once per image.' );
		remove_all_actions( 'i2w_purge_caches_done' );
	}

	public function test_first_run_that_keeps_the_original_does_not_purge(): void {
		$purged = 0;
		add_action(
			'i2w_purge_caches_done',
			static function () use ( &$purged ): void {
				++$purged;
			}
		);
		$this->converter( false )->convert( $this->upload( 'tiny-optimised.png' ) );
		$this->assertSame( 0, $purged, 'Nothing was served before, so nothing to purge.' );
		remove_all_actions( 'i2w_purge_caches_done' );
	}
}
