<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Integration;

use Image2WebP\Delivery\CachePurger;
use Image2WebP\Delivery\Generation;
use Image2WebP\Encoder\Capabilities;
use Image2WebP\Format;
use Image2WebP\Lifecycle;
use Image2WebP\Queue\Lock;
use Image2WebP\Queue\Runner;
use WP_UnitTestCase;

final class LifecycleTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		add_filter( 'pre_http_request', '__return_true' );
		wp_clear_scheduled_hook( Runner::HOOK );
		wp_clear_scheduled_hook( CachePurger::EVENT );
		delete_option( Capabilities::OPTION );
		delete_option( Lock::OPTION );
	}

	public function tear_down(): void {
		delete_option( Capabilities::OPTION );
		delete_option( Lock::OPTION );
		wp_clear_scheduled_hook( Runner::HOOK );
		parent::tear_down();
	}

	public function test_hooks_registered(): void {
		$file = plugin_basename( dirname( __DIR__, 2 ) . '/image2webp.php' );
		$this->assertNotFalse( has_action( 'activate_' . $file, [ 'Image2WebP\\Lifecycle', 'activate' ] ) );
		$this->assertNotFalse( has_action( 'deactivate_' . $file, [ 'Image2WebP\\Lifecycle', 'deactivate' ] ) );
	}

	public function test_activate_schedules_first_run(): void {
		Capabilities::cached( static fn() => new Capabilities( 'gd', [ Format::Webp ] ) );

		Lifecycle::activate();

		$this->assertNotFalse( wp_next_scheduled( Runner::HOOK ) );
	}

	public function test_activate_inert_without_encoder(): void {
		Capabilities::cached( static fn() => new Capabilities( null, [] ) );

		Lifecycle::activate();

		$this->assertFalse( wp_next_scheduled( Runner::HOOK ) );
	}

	public function test_deactivate_unschedules_and_purges(): void {
		wp_schedule_single_event( time() + 100, Runner::HOOK );
		wp_schedule_single_event( time() + 100, CachePurger::EVENT );
		( new Lock() )->acquire();
		$purged = 0;
		add_action(
			'i2w_purge_caches_done',
			static function () use ( &$purged ): void {
				++$purged;
			}
		);
		$generation = Generation::current();

		Lifecycle::deactivate();

		$this->assertFalse( wp_next_scheduled( Runner::HOOK ) );
		$this->assertFalse( wp_next_scheduled( CachePurger::EVENT ) );
		wp_cache_delete( Lock::OPTION, 'options' );
		$this->assertFalse( get_option( Lock::OPTION ), 'Lock removed.' );
		$this->assertSame( 1, $purged, 'purgeAll ran.' );
		$this->assertSame( $generation + 1, Generation::current() );
	}

	public function test_deactivate_keeps_converted_files(): void {
		$file = wp_get_upload_dir()['basedir'] . '/i2w-keep.jpg.webp';
		file_put_contents( $file, 'w' );

		Lifecycle::deactivate();

		$this->assertFileExists( $file );
		unlink( $file );
	}
}
