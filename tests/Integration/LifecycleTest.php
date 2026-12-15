<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Integration;

use Image2WebP\Delivery\CachePurger;
use Image2WebP\Delivery\Generation;
use Image2WebP\Encoder\Capabilities;
use Image2WebP\Format;
use Image2WebP\Lifecycle;
use Image2WebP\Plugin;
use Image2WebP\Queue\LoadMonitor;
use Image2WebP\Queue\Lock;
use Image2WebP\Queue\Runner;
use Image2WebP\Settings;
use WP_UnitTestCase;

final class LifecycleTest extends WP_UnitTestCase {

	/** @var list<int> */
	private array $uploaded = [];

	public function set_up(): void {
		parent::set_up();
		add_filter( 'pre_http_request', '__return_true' );
		wp_clear_scheduled_hook( Runner::HOOK );
		wp_clear_scheduled_hook( CachePurger::EVENT );
		delete_option( Capabilities::OPTION );
		delete_option( Lock::OPTION );
	}

	public function tear_down(): void {
		delete_option( Lifecycle::FIRST_RUN );
		foreach ( $this->uploaded as $id ) {
			wp_delete_attachment( $id, true );
		}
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
		$this->assertSame( '1', wp_load_alloptions()[ Lifecycle::FIRST_RUN ] ?? null, 'Autoloaded first-run flag.' );
	}

	public function test_activate_inert_without_encoder(): void {
		Capabilities::cached( static fn() => new Capabilities( null, [] ) );

		Lifecycle::activate();

		$this->assertFalse( wp_next_scheduled( Runner::HOOK ) );
		$this->assertFalse( get_option( Lifecycle::FIRST_RUN ) );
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

	/** A real JPEG upload, waiting to be converted. */
	private function waitingImage(): int {
		$path = get_temp_dir() . 'i2w-heal-' . bin2hex( random_bytes( 3 ) ) . '.jpg';
		imagejpeg( imagecreatetruecolor( 40, 30 ), $path );
		$id = self::factory()->attachment->create_upload_object( $path );
		unlink( $path );
		$this->uploaded[] = $id;
		wp_clear_scheduled_hook( Runner::HOOK ); // The upload scheduled a run; the tests start without one.
		return $id;
	}

	public function test_self_heal_registered_on_admin_init(): void {
		$this->assertNotFalse( has_action( 'admin_init', [ Lifecycle::class, 'self_heal' ] ) );
	}

	private function setFlag(): void {
		update_option( Lifecycle::FIRST_RUN, '1', true );
	}

	public function test_self_heal_steady_state_costs_no_query(): void {
		$this->waitingImage();
		wp_load_alloptions();
		global $wpdb;
		$before = $wpdb->num_queries;

		Lifecycle::self_heal();

		$this->assertSame( $before, $wpdb->num_queries );
		$this->assertFalse( wp_next_scheduled( Runner::HOOK ), 'No flag: the job is finished or was never started.' );
	}

	public function test_self_heal_reschedules_lost_first_run(): void {
		$this->setFlag();

		Lifecycle::self_heal();

		$this->assertNotFalse( wp_next_scheduled( Runner::HOOK ) );
	}

	public function test_self_heal_leaves_existing_event(): void {
		$this->setFlag();
		wp_schedule_single_event( time() + 500, Runner::HOOK );

		Lifecycle::self_heal();

		$this->assertSame( time() + 500, wp_next_scheduled( Runner::HOOK ) );
	}

	public function test_self_heal_respects_pause(): void {
		$this->setFlag();
		( new Settings() )->setPaused( true );

		Lifecycle::self_heal();

		$this->assertFalse( wp_next_scheduled( Runner::HOOK ) );
		delete_option( Settings::PAUSED );
	}

	public function test_self_heal_skips_ajax(): void {
		$this->setFlag();
		add_filter( 'wp_doing_ajax', '__return_true' );

		Lifecycle::self_heal();

		remove_filter( 'wp_doing_ajax', '__return_true' );
		$this->assertFalse( wp_next_scheduled( Runner::HOOK ) );
	}

	public function test_runner_run_clears_first_run_flag(): void {
		$this->setFlag();
		$runner = new Runner( Plugin::make_converter(), new LoadMonitor( fn() => false, 4 ) );

		$runner->run();

		$this->assertArrayNotHasKey( Lifecycle::FIRST_RUN, wp_load_alloptions() );
		$this->assertFalse( get_option( Lifecycle::FIRST_RUN ) );
	}

	/**
	 * @group ms-required
	 */
	public function test_network_activate_and_deactivate(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite.' );
		}
		$sites  = [ get_current_blog_id(), self::factory()->blog->create() ];
		$spawns = 0;
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( &$spawns ) {
				if ( str_contains( (string) $url, 'wp-cron.php' ) ) {
					++$spawns;
				}
				return true;
			},
			5,
			3
		);
		foreach ( $sites as $site ) {
			switch_to_blog( $site );
			Capabilities::cached( static fn() => new Capabilities( 'gd', [ Format::Webp ] ) );
			wp_clear_scheduled_hook( Runner::HOOK );
			restore_current_blog();
		}

		Lifecycle::activate( true );

		$this->assertSame( 0, $spawns, 'No cron request per site.' );
		foreach ( $sites as $site ) {
			switch_to_blog( $site );
			$next = wp_next_scheduled( Runner::HOOK );
			restore_current_blog();
			$this->assertNotFalse( $next, 'Site ' . $site );
			$this->assertGreaterThanOrEqual( time() + Lifecycle::NETWORK_DELAY - 5, $next );
			switch_to_blog( $site );
			$this->assertSame( '1', get_option( Lifecycle::FIRST_RUN ), 'Site ' . $site );
			restore_current_blog();
		}

		$generations = [];
		foreach ( $sites as $site ) {
			switch_to_blog( $site );
			update_option( Lock::OPTION, time() . ':x' );
			$generations[ $site ] = Generation::current();
			restore_current_blog();
		}
		$purged = [];
		add_action(
			'i2w_purge_caches_done',
			static function () use ( &$purged ): void {
				$purged[] = get_current_blog_id();
			}
		);

		Lifecycle::deactivate( true );

		$this->assertEqualsCanonicalizing( $sites, $purged, 'Every site\'s pages point at the copies: one purge per site.' );
		foreach ( $sites as $site ) {
			switch_to_blog( $site );
			$this->assertSame( $generations[ $site ] + 1, Generation::current(), 'Site ' . $site );
			$this->assertFalse( wp_next_scheduled( CachePurger::EVENT ), 'Site ' . $site );
			$this->assertFalse( wp_next_scheduled( Runner::HOOK ), 'Site ' . $site );
			wp_cache_delete( Lock::OPTION, 'options' );
			$this->assertFalse( get_option( Lock::OPTION ), 'Site ' . $site );
			restore_current_blog();
		}
	}

	/**
	 * @group ms-required
	 */
	public function test_network_activate_skips_large_network(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite.' );
		}
		$other = self::factory()->blog->create();
		add_filter( 'wp_is_large_network', '__return_true' );

		Lifecycle::activate( true );

		switch_to_blog( $other );
		$this->assertFalse( wp_next_scheduled( Runner::HOOK ) );
		$this->assertFalse( get_option( Lifecycle::FIRST_RUN ) );
		restore_current_blog();
		$this->assertFalse( wp_next_scheduled( Runner::HOOK ) );
		$this->assertFalse( get_option( Lifecycle::FIRST_RUN ) );
	}
}
