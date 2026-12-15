<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Integration\Cli;

use Image2WebP\Cleanup;
use Image2WebP\Cli\Command;
use Image2WebP\Conversion\Converter;
use Image2WebP\Conversion\QualityTuner;
use Image2WebP\Conversion\Record;
use Image2WebP\Delivery\Generation;
use Image2WebP\Encoder\Capabilities;
use Image2WebP\Encoder\EncoderFactory;
use Image2WebP\Lifecycle;
use Image2WebP\Queue\LoadMonitor;
use Image2WebP\Queue\Lock;
use Image2WebP\Queue\Queue;
use Image2WebP\Queue\Runner;
use Image2WebP\Settings;
use Image2WebP\Sizing\ExtraSizes;
use WP_CLI;
use WP_UnitTestCase;

require_once __DIR__ . '/wp-cli-stub.php';

final class CommandTest extends WP_UnitTestCase {

	private string $work;

	/** @var list<int> */
	private array $uploaded = [];

	/** @var list<int> */
	private array $sleeps = [];

	public function set_up(): void {
		parent::set_up();
		add_filter( 'pre_http_request', '__return_true' );
		$this->work = sys_get_temp_dir() . '/i2w-cli-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->work );
		delete_option( Lock::OPTION );
		delete_option( Settings::MODE );
		delete_option( Settings::PAUSED );
		delete_option( Settings::AVIF );
		delete_option( 'i2w_stats' );
		wp_clear_scheduled_hook( Runner::HOOK );
		ExtraSizes::$updating = false;
		WP_CLI::reset();
		$this->sleeps = [];
	}

	public function tear_down(): void {
		remove_all_filters( 'get_attached_file' );
		foreach ( $this->uploaded as $id ) {
			$dir = dirname( (string) get_attached_file( $id ) );
			foreach ( glob( $dir . '/*.{webp,avif}', GLOB_BRACE ) ?: [] as $f ) {
				unlink( $f );
			}
			wp_delete_attachment( $id, true );
		}
		foreach ( glob( $this->work . '/*' ) ?: [] as $f ) {
			unlink( $f );
		}
		rmdir( $this->work );
		delete_option( Lock::OPTION );
		parent::tear_down();
	}

	private function upload(): int {
		$path = $this->work . '/img-' . count( $this->uploaded ) . '.jpg';
		$im   = imagecreatetruecolor( 400, 300 );
		imagefilledrectangle( $im, 0, 0, 200, 300, imagecolorallocate( $im, 200, 40, 40 ) );
		imagejpeg( $im, $path, 90 );
		$id               = self::factory()->attachment->create_upload_object( $path );
		$this->uploaded[] = $id;
		return $id;
	}

	private function command( ?LoadMonitor $monitor = null, ?Capabilities $caps = null ): Command {
		$real      = Capabilities::detect();
		$encoder   = EncoderFactory::make( $real );
		$converter = new Converter( $encoder, $real, new QualityTuner( $encoder, sys_get_temp_dir() ) );
		$runner    = new Runner( $converter, $monitor ?? new LoadMonitor( fn() => false, 4 ) );
		return new Command(
			$runner,
			$monitor ?? new LoadMonitor( fn() => false, 4 ),
			function ( int $s ): void {
				$this->sleeps[] = $s;
			},
			$caps ?? $real
		);
	}

	private function states(): array {
		return array_map( fn( $id ) => Record::load( $id )->state, $this->uploaded );
	}

	public function test_convert_one_batch(): void {
		for ( $i = 0; $i < 12; $i++ ) {
			$this->upload();
		}
		$before = (int) did_action( 'i2w_batch_done' );
		$seen   = [];
		add_action(
			'i2w_batch_done',
			static function ( $c, $r ) use ( &$seen ): void {
				$seen[] = [ $c, $r ];
			},
			10,
			2
		);

		$this->command()->convert( [], [] );

		$this->assertSame( 10, count( array_keys( $this->states(), 'done', true ) ) );
		$this->assertSame( 2, ( new Queue() )->remaining() );
		$this->assertSame( $before + 1, did_action( 'i2w_batch_done' ) );
		$this->assertSame( [ [ 10, 2 ] ], $seen );
		$this->assertFalse( get_option( Lock::OPTION ), 'Lock released.' );
		$this->assertNotEmpty( WP_CLI::texts( 'success' ) );
	}

	public function test_convert_all(): void {
		for ( $i = 0; $i < 15; $i++ ) {
			$this->upload();
		}

		$this->command()->convert( [], [ 'all' => true ] );

		$this->assertSame( 0, ( new Queue() )->remaining() );
		$this->assertCount( 15, array_keys( $this->states(), 'done', true ) );
		$this->assertGreaterThanOrEqual( 2, count( WP_CLI::texts( 'log' ) ), 'A progress line per batch.' );
	}

	public function test_convert_all_ends_always_failing_image_as_failed(): void {
		$id = $this->upload();
		add_filter(
			'get_attached_file',
			static function () {
				throw new \RuntimeException( 'boom' );
			}
		);

		$this->command()->convert( [], [ 'all' => true ] );

		$r = Record::load( $id );
		$this->assertSame( 'failed', $r->state );
		$this->assertSame( Record::MAX_ATTEMPTS, $r->attempts );
		$this->assertFalse( get_option( Lock::OPTION ) );
	}

	public function test_convert_all_still_converts_good_images_behind_failing_ones(): void {
		for ( $i = 0; $i < 15; $i++ ) {
			$this->upload();
		}
		$bad = array_slice( array_reverse( $this->uploaded ), 0, 10 );
		add_filter(
			'get_attached_file',
			static function ( $file, $id ) use ( $bad ) {
				if ( in_array( (int) $id, $bad, true ) ) {
					throw new \RuntimeException( 'boom' );
				}
				return $file;
			},
			10,
			2
		);

		$this->command()->convert( [], [ 'all' => true ] );

		$states = array_count_values( $this->states() );
		$this->assertSame( 5, $states['done'] ?? 0 );
		$this->assertSame( 10, $states['failed'] ?? 0 );
		$this->assertSame( 0, ( new Queue() )->remaining() );
	}

	public function test_lost_lock_mid_run_stops_with_warning_and_keeps_other_holders_lock(): void {
		$this->upload();
		$this->upload();
		$other = time() . ':other999';
		$taken = false;
		add_filter(
			'get_attached_file',
			static function ( $file ) use ( &$taken, $other ) {
				global $wpdb;
				if ( ! $taken ) {
					$taken = true;
					$wpdb->update( $wpdb->options, [ 'option_value' => $other ], [ 'option_name' => Lock::OPTION ] );
					wp_cache_delete( Lock::OPTION, 'options' );
				}
				return $file;
			}
		);

		$this->command()->convert( [], [ 'all' => true ] );

		$this->assertNotEmpty( WP_CLI::texts( 'warning' ) );
		$this->assertSame( 1, ( new Queue() )->remaining(), 'The run stopped after the first image.' );
		wp_cache_delete( Lock::OPTION, 'options' );
		$this->assertSame( $other, get_option( Lock::OPTION ), 'The other holder keeps its lock.' );
	}

	public function test_convert_runs_even_when_paused_and_keeps_paused(): void {
		$id = $this->upload();
		( new Settings() )->setPaused( true );

		$this->command()->convert( [], [] );

		$this->assertSame( 'done', Record::load( $id )->state );
		$this->assertTrue( ( new Settings() )->paused() );
	}

	public function test_convert_gentle_sleeps_between(): void {
		$this->upload();
		$this->upload();
		$this->upload();

		$this->command()->convert( [], [ 'all' => true, 'gentle' => true ] );

		$this->assertSame( 0, ( new Queue() )->remaining() );
		$this->assertSame( [ Runner::GENTLE_GAP, Runner::GENTLE_GAP ], $this->sleeps );
	}

	public function test_gentle_waits_while_busy_then_converts_after_cap(): void {
		$id = $this->upload();
		$monitor = new LoadMonitor( fn() => [ 99.0, 0, 0 ], 4 );

		$this->command( $monitor )->convert( [], [ 'gentle' => true ] );

		$this->assertSame( 'done', Record::load( $id )->state, 'A permanently busy host still makes progress.' );
		$this->assertSame( array_fill( 0, 5, Runner::GENTLE_GAP ), $this->sleeps );
	}

	public function test_respects_lock(): void {
		$id = $this->upload();
		$other = new Lock();
		$this->assertTrue( $other->acquire() );

		try {
			$this->command()->convert( [], [] );
			$this->fail( 'Expected error.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'Another conversion is running', $e->getMessage() );
		}
		$this->assertNotSame( 'done', Record::load( $id )->state );
		$other->release();
	}

	public function test_errors_without_webp(): void {
		$this->upload();
		$none = new Capabilities( null, [] );

		try {
			$this->command( null, $none )->convert( [], [] );
			$this->fail( 'Expected error.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( "can't make WebP", $e->getMessage() );
		}
	}

	public function test_status_output(): void {
		$a = $this->upload();
		$this->upload();
		$this->upload();
		$this->upload();
		$cmd = $this->command();
		$cmd->convert( [], [ 'gentle' => true ] ); // Converts one.
		$cmd->convert( [], [ 'gentle' => true ] );
		$cmd->convert( [], [ 'gentle' => true ] );
		( new Settings() )->setMode( 'gentle' );
		WP_CLI::reset();

		$cmd->status( [], [] );

		$out = implode( "\n", WP_CLI::all() );
		$this->assertStringContainsString( 'Converted: 3 of 4', $out );
		$this->assertMatchesRegularExpression( '/Saved: [\d.,]+ ?\w*B|Saved: 0 B/', $out );
		$this->assertStringContainsString( 'Failed: 0', $out );
		$this->assertStringContainsString( 'Waiting: 1', $out );
		$this->assertStringContainsString( 'Mode: gentle', $out );
		$this->assertStringContainsString( 'AVIF: off', $out );
		$this->assertStringContainsString( 'Paused: no', $out );
		$this->assertStringContainsString( 'WebP: supported', $out );
		$this->assertNotSame( 0, $a );
	}

	public function test_status_json(): void {
		$this->upload();
		$this->command()->status( [], [ 'format' => 'json' ] );

		$data = json_decode( implode( '', WP_CLI::texts( 'line' ) ), true );
		$this->assertSame( 1, $data['total'] );
		$this->assertSame( 0, $data['done'] );
		$this->assertSame( 'normal', $data['mode'] );
		$this->assertFalse( $data['paused'] );
	}

	public function test_reset_requeues_force(): void {
		$id = $this->upload();
		$this->command()->convert( [], [] );
		$this->assertSame( 'done', Record::load( $id )->state );
		WP_CLI::reset();
		wp_clear_scheduled_hook( Runner::HOOK );

		$this->command()->reset( [], [] );

		$r = Record::load( $id );
		$this->assertSame( 'pending', $r->state );
		$this->assertTrue( $r->force );
		$this->assertNotEmpty( WP_CLI::$confirmed );
		$this->assertStringContainsString( '1', implode( "\n", WP_CLI::texts( 'success' ) ) );
		$this->assertFalse( wp_next_scheduled( Runner::HOOK ), 'The CLI does not schedule cron.' );
	}

	public function test_reset_declined_changes_nothing(): void {
		$id = $this->upload();
		$this->command()->convert( [], [] );
		WP_CLI::$confirm = false;

		try {
			$this->command()->reset( [], [] );
			$this->fail( 'Expected exception.' );
		} catch ( \RuntimeException ) {
			$this->assertSame( 'done', Record::load( $id )->state );
		}
	}

	public function test_reset_yes_skips_prompt(): void {
		$this->upload();
		$this->command()->convert( [], [] );
		WP_CLI::$confirm = false;

		$this->command()->reset( [], [ 'yes' => true ] );

		$this->assertSame( [ 'pending' ], $this->states() );
	}

	public function test_cleanup_removes_copies_and_data(): void {
		$id = $this->upload();
		$this->command()->convert( [], [] );
		$webp = (string) get_attached_file( $id ) . '.webp';
		$this->assertFileExists( $webp );
		update_option( Settings::MODE, 'gentle' );
		wp_schedule_single_event( time() + 100, Runner::HOOK );
		WP_CLI::reset();

		$this->command()->cleanup( [], [] );

		$this->assertNotEmpty( WP_CLI::$confirmed );
		$this->assertFileDoesNotExist( $webp );
		$this->assertFileExists( (string) get_attached_file( $id ) );
		$this->assertSame( '', get_post_meta( $id, Record::META, true ) );
		$this->assertFalse( get_option( Settings::MODE ) );
		$this->assertFalse( wp_next_scheduled( Runner::HOOK ) );
		$this->assertStringContainsString( '1 image', implode( "\n", WP_CLI::texts( 'success' ) ) );
	}

	public function test_cleanup_declined_changes_nothing(): void {
		$id = $this->upload();
		$this->command()->convert( [], [] );
		WP_CLI::$confirm = false;

		try {
			$this->command()->cleanup( [], [] );
			$this->fail( 'Expected exception.' );
		} catch ( \RuntimeException ) {
			$this->assertFileExists( (string) get_attached_file( $id ) . '.webp' );
			$this->assertSame( 'done', Record::load( $id )->state );
		}
	}

	public function test_cleanup_yes_skips_prompt(): void {
		$id = $this->upload();
		$this->command()->convert( [], [] );
		WP_CLI::$confirm = false;

		$this->command()->cleanup( [], [ 'yes' => true ] );

		$this->assertFileDoesNotExist( (string) get_attached_file( $id ) . '.webp' );
	}

	public function test_cleanup_purges_and_moves_generation_past_used_values(): void {
		$this->upload();
		$this->command()->convert( [], [] );
		update_option( Generation::OPTION, 7, true );
		$purged = 0;
		add_action(
			'i2w_purge_caches_done',
			static function () use ( &$purged ): void {
				++$purged;
			}
		);

		$this->command()->cleanup( [], [ 'yes' => true ] );

		$this->assertSame( 1, $purged );
		$this->assertSame( 8, Generation::current() );
		$this->assertFalse( get_option( Lock::OPTION ), 'Lock released.' );
	}

	public function test_cleanup_waits_for_running_conversion_then_gives_up(): void {
		$id = $this->upload();
		$this->command()->convert( [], [] );
		update_option( Lock::OPTION, time() . ':runner', false ); // A runner is working.

		try {
			$this->command()->cleanup( [], [ 'yes' => true ] );
			$this->fail( 'Expected an error.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'still running', $e->getMessage() );
		}

		$this->assertSame( array_fill( 0, 30, 2 ), $this->sleeps, 'Retried every 2 seconds for 60 seconds.' );
		$this->assertFileExists( (string) get_attached_file( $id ) . '.webp' );
		$this->assertFalse( ( new Settings() )->paused(), 'Paused flag restored.' );
		$this->assertNotFalse( wp_next_scheduled( Runner::HOOK ), 'The cleared run is put back.' );
		wp_cache_delete( Lock::OPTION, 'options' );
		$this->assertSame( 'runner', explode( ':', (string) get_option( Lock::OPTION ) )[1] );
	}

	public function test_cleanup_pauses_and_takes_lock_once_runner_finishes(): void {
		$this->upload();
		$this->command()->convert( [], [] );
		update_option( Lock::OPTION, time() . ':runner', false );
		$command = new Command(
			null,
			new LoadMonitor( fn() => false, 4 ),
			function ( int $s ): void {
				$this->sleeps[] = $s;
				$this->assertTrue( ( new Settings() )->paused(), 'Paused while waiting.' );
				delete_option( Lock::OPTION ); // The runner finishes its image.
			}
		);

		$command->cleanup( [], [ 'yes' => true ] );

		$this->assertSame( [ 2 ], $this->sleeps );
		$this->assertSame( 0, Cleanup::remaining() );
		$this->assertNotEmpty( WP_CLI::texts( 'success' ) );
	}

	public function test_cleanup_with_stuck_record_ends_with_warning(): void {
		$id = $this->upload();
		$this->command()->convert( [], [] );
		WP_CLI::reset();
		add_filter( 'delete_post_metadata', static fn( $check, $object, $key ) => Record::META === $key ? false : $check, 10, 3 );
		$purged = 0;
		add_action(
			'i2w_purge_caches_done',
			static function () use ( &$purged ): void {
				++$purged;
			}
		);

		$this->command()->cleanup( [], [ 'yes' => true ] );

		$this->assertSame( 1, $purged, 'The deleted copies are purged even when the cleanup could not finish.' );
		$this->assertNotEmpty( WP_CLI::texts( 'warning' ) );
		$this->assertSame( [], WP_CLI::texts( 'success' ) );
		$this->assertFileDoesNotExist( (string) get_attached_file( $id ) . '.webp' );
		$this->assertLessThanOrEqual( 4, count( WP_CLI::texts( 'log' ) ), 'Bounded loop.' );
	}

	public function test_cleanup_leaves_conversion_paused(): void {
		$this->upload();
		$this->command()->convert( [], [] );
		WP_CLI::reset();

		$this->command()->cleanup( [], [ 'yes' => true ] );

		$this->assertTrue( ( new Settings() )->paused() );
		$this->assertStringContainsString( 'Conversion is paused.', implode( "\n", WP_CLI::texts( 'success' ) ) );

		// Nothing starts the job again: not the admin self-heal, not a new upload.
		update_option( Lifecycle::FIRST_RUN, '1', true );
		Lifecycle::self_heal();
		$this->assertFalse( wp_next_scheduled( Runner::HOOK ) );

		$new = $this->upload();
		$result = ( new Runner( \Image2WebP\Plugin::make_converter(), new LoadMonitor( fn() => false, 4 ) ) )->run();
		$this->assertSame( 0, $result['converted'] );
		$this->assertFileDoesNotExist( (string) get_attached_file( $new ) . '.webp' );
		delete_option( Lifecycle::FIRST_RUN );
	}

	public function test_cleanup_warning_also_says_paused(): void {
		$this->upload();
		$this->command()->convert( [], [] );
		WP_CLI::reset();
		add_filter( 'delete_post_metadata', static fn( $check, $object, $key ) => Record::META === $key ? false : $check, 10, 3 );

		$this->command()->cleanup( [], [ 'yes' => true ] );

		$this->assertTrue( ( new Settings() )->paused() );
		$this->assertStringContainsString( 'Conversion is paused.', implode( "\n", WP_CLI::texts( 'warning' ) ) );
	}
}
