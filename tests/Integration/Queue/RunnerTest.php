<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Integration\Queue;

use Image2WebP\Conversion\Converter;
use Image2WebP\Conversion\QualityTuner;
use Image2WebP\Conversion\Record;
use Image2WebP\Encoder\Capabilities;
use Image2WebP\Encoder\EncoderFactory;
use Image2WebP\Queue\Lock;
use Image2WebP\Queue\LoadMonitor;
use Image2WebP\Queue\Queue;
use Image2WebP\Queue\Runner;
use Image2WebP\Settings;
use Image2WebP\Sizing\ExtraSizes;
use WP_UnitTestCase;

final class RunnerTest extends WP_UnitTestCase {

	private string $work;

	/** @var list<int> */
	private array $uploaded = [];

	public function set_up(): void {
		parent::set_up();
		add_filter( 'pre_http_request', '__return_true' ); // No loopback requests from spawn_cron().
		$this->work = sys_get_temp_dir() . '/i2w-run-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->work );
		delete_option( Lock::OPTION );
		delete_option( Settings::MODE );
		delete_option( Settings::PAUSED );
		delete_option( Settings::AVIF );
		wp_clear_scheduled_hook( Runner::HOOK );
		ExtraSizes::$updating = false;
	}

	public function tear_down(): void {
		remove_all_filters( 'get_attached_file' );
		remove_all_filters( 'query' );
		foreach ( $this->uploaded as $id ) {
			$dir  = dirname( (string) get_attached_file( $id ) );
			foreach ( glob( $dir . '/*.{webp,avif}', GLOB_BRACE ) ?: [] as $f ) {
				unlink( $f );
			}
			wp_delete_attachment( $id, true );
		}
		foreach ( glob( $this->work . '/*' ) ?: [] as $f ) {
			unlink( $f );
		}
		rmdir( $this->work );
		ExtraSizes::$updating = false;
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

	private function runner( ?LoadMonitor $monitor = null, int $budget = 20 ): Runner {
		$caps      = Capabilities::detect();
		$encoder   = EncoderFactory::make( $caps );
		$converter = new Converter( $encoder, $caps, new QualityTuner( $encoder, sys_get_temp_dir() ) );
		$monitor ??= new LoadMonitor( fn() => false, 4 );
		return new class( $converter, $monitor, $budget ) extends Runner {
			public function __construct( Converter $c, LoadMonitor $l, private int $budget ) {
				parent::__construct( $c, $l );
			}
			public function budgetSeconds(): int {
				return $this->budget;
			}
		};
	}

	public function test_normal_mode_processes_until_queue_empty_or_budget(): void {
		$ids = [ $this->upload(), $this->upload(), $this->upload() ];
		$before = (int) did_action( 'i2w_batch_done' );

		$out = $this->runner()->run();

		$this->assertSame( [ 'converted' => 3, 'remaining' => 0 ], $out );
		foreach ( $ids as $id ) {
			$this->assertSame( 'done', Record::load( $id )->state );
		}
		$this->assertSame( $before + 1, did_action( 'i2w_batch_done' ) );
		$this->assertFalse( wp_next_scheduled( Runner::HOOK ) );
		$this->assertFalse( get_option( Lock::OPTION ), 'The lock is released.' );
	}

	public function test_normal_mode_reschedules_when_work_remains(): void {
		$this->upload();
		$this->upload();
		wp_clear_scheduled_hook( Runner::HOOK );

		$out = $this->runner( null, 0 )->run();

		$this->assertSame( 1, $out['converted'], 'At least one image per run, so the queue always advances.' );
		$this->assertSame( 1, $out['remaining'] );
		$this->assertNotFalse( wp_next_scheduled( Runner::HOOK ) );
	}

	public function test_gentle_mode_one_per_run_and_spaced(): void {
		$this->upload();
		$this->upload();
		$this->upload();
		( new Settings() )->setMode( 'gentle' );

		$out = $this->runner()->run();

		$this->assertSame( 1, $out['converted'] );
		$this->assertSame( 2, $out['remaining'] );
		$this->assertEqualsWithDelta( time() + Runner::GENTLE_GAP, wp_next_scheduled( Runner::HOOK ), 2 );
	}

	public function test_gentle_skips_when_busy(): void {
		$id = $this->upload();
		( new Settings() )->setMode( 'gentle' );

		$out = $this->runner( new LoadMonitor( fn() => [ 9.0, 0, 0 ], 4 ) )->run();

		$this->assertSame( 0, $out['converted'] );
		$this->assertSame( 'pending', Record::load( $id )->state );
		$this->assertEqualsWithDelta( time() + Runner::GENTLE_GAP, wp_next_scheduled( Runner::HOOK ), 2 );
		$this->assertFalse( get_option( Lock::OPTION ) );
	}

	public function test_paused_does_nothing(): void {
		$id = $this->upload();
		( new Settings() )->setPaused( true );

		$out = $this->runner()->run();

		$this->assertSame( 0, $out['converted'] );
		$this->assertSame( 'pending', Record::load( $id )->state );
	}

	public function test_lock_prevents_overlap(): void {
		$id   = $this->upload();
		$held = new Lock();
		$this->assertTrue( $held->acquire() );

		$out = $this->runner()->run();

		$this->assertSame( 0, $out['converted'] );
		$this->assertSame( 'pending', Record::load( $id )->state );
		$this->assertNotFalse( get_option( Lock::OPTION ), 'The owner still holds its lock.' );
		$held->release();
		$this->assertFalse( get_option( Lock::OPTION ) );
	}

	public function test_second_lock_cannot_be_acquired_or_released_by_a_stranger(): void {
		$a = new Lock();
		$b = new Lock();
		$this->assertTrue( $a->acquire() );
		$this->assertFalse( $b->acquire() );
		$b->release();
		$this->assertNotFalse( get_option( Lock::OPTION ), 'A runner that never got the lock cannot release it.' );
		$a->release();
	}

	public function test_stale_lock_taken_over(): void {
		$id = $this->upload();
		update_option( Lock::OPTION, (string) ( time() - 301 ), false );

		$out = $this->runner()->run();

		$this->assertSame( 1, $out['converted'] );
		$this->assertSame( 'done', Record::load( $id )->state );
	}

	public function test_stale_takeover_has_one_winner(): void {
		global $wpdb;
		update_option( Lock::OPTION, (string) ( time() - 301 ), false );
		$a = new Lock();
		$b = new Lock();

		$this->assertTrue( $a->acquire() );
		$this->assertFalse( $b->acquire(), 'The second racer sees a fresh lock.' );

		// A racer that read the stale value before the first swap loses the compare-and-swap.
		$lost = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", 'x', Lock::OPTION, (string) ( time() - 301 ) ) );
		$this->assertSame( 0, $lost );
		$a->release();
	}

	public function test_a_throwing_image_does_not_stop_the_batch_and_ends_up_failed(): void {
		$good = $this->upload();
		$bad  = $this->upload();
		// Converter reads get_attached_file() outside its own try/catch; make it blow up for one image.
		add_filter(
			'get_attached_file',
			static function ( $file, $id ) use ( $bad ) {
				if ( (int) $id === $bad ) {
					throw new \RuntimeException( 'boom' );
				}
				return $file;
			},
			10,
			2
		);

		$out = $this->runner()->run();

		$this->assertSame( 1, $out['converted'], 'The other image was still converted.' );
		$this->assertSame( 'done', Record::load( $good )->state );
		$this->assertSame( 1, Record::load( $bad )->attempts );
		$this->assertSame( 'pending', Record::load( $bad )->state );
		$this->assertSame( 'boom', Record::load( $bad )->error );
		$this->assertFalse( get_option( Lock::OPTION ) );

		$this->runner()->run();
		$out = $this->runner()->run();

		$this->assertSame( 'failed', Record::load( $bad )->state );
		$this->assertSame( 3, Record::load( $bad )->attempts );
		$this->assertSame( 0, $out['remaining'], 'The queue drains instead of rescheduling forever.' );
		$this->assertFalse( wp_next_scheduled( Runner::HOOK ) );
	}

	public function test_gentle_mode_still_does_one_image_when_one_throws(): void {
		$this->upload();
		$bad = $this->upload();
		( new Settings() )->setMode( 'gentle' );
		add_filter(
			'get_attached_file',
			static function ( $file, $id ) use ( $bad ) {
				if ( (int) $id === $bad ) {
					throw new \RuntimeException( 'boom' );
				}
				return $file;
			},
			10,
			2
		);

		$out = $this->runner()->run();

		$this->assertSame( 0, $out['converted'], 'Only the crashing image was tried this run.' );
		$this->assertSame( 2, $out['remaining'], 'The untouched image is still waiting.' );
	}

	public function test_lock_acquire_has_one_winner_even_when_a_rival_inserts_first(): void {
		global $wpdb;
		$rival = static function ( $query ) use ( $wpdb, &$rival ) {
			if ( is_string( $query ) && str_contains( $query, 'INSERT IGNORE' ) && str_contains( $query, Lock::OPTION ) ) {
				remove_filter( 'query', $rival );
				$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", Lock::OPTION, time() . ':rival' ) );
			}
			return $query;
		};
		add_filter( 'query', $rival );

		$this->assertFalse( ( new Lock() )->acquire(), 'The rival row got in first, so we must lose.' );
		$this->assertSame( time() . ':rival', $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Lock::OPTION ) ) );
	}

	public function test_lock_refresh_fails_once_taken_over(): void {
		global $wpdb;
		$a = new Lock();
		$this->assertTrue( $a->acquire() );
		// Pretend the run has been going for ten minutes.
		$wpdb->update( $wpdb->options, [ 'option_value' => ( time() - 600 ) . ':aaaa' ], [ 'option_name' => Lock::OPTION ] );
		// Our value no longer matches, so we lost the lock.
		$this->assertFalse( $a->refresh() );
	}

	public function test_lock_refresh_moves_the_timestamp_forward_and_blocks_takeover(): void {
		global $wpdb;
		$a = new Lock();
		$this->assertTrue( $a->acquire() );
		$wpdb->update( $wpdb->options, [ 'option_value' => ( time() - 290 ) . ':x' ], [ 'option_name' => Lock::OPTION ] );
		// Rewind our own value so it is nearly stale, then refresh through the real path.
		$ref = new \ReflectionProperty( $a, 'held' );
		$ref->setValue( $a, ( time() - 290 ) . ':x' );

		$this->assertTrue( $a->refresh() );
		$fresh = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Lock::OPTION ) );
		$this->assertEqualsWithDelta( time(), (int) $fresh, 2 );
		$this->assertFalse( ( new Lock() )->acquire() );

		$a->release();
		$this->assertFalse( get_option( Lock::OPTION ), 'Release matches the refreshed value.' );
	}

	public function test_thumbnail_only_edit_requeues(): void {
		$id = $this->upload();
		$this->runner()->run();
		$this->assertSame( 'done', Record::load( $id )->state );

		$meta                   = wp_get_attachment_metadata( $id );
		$meta['sizes']['thumbnail']['file'] = 'img-e1234-150x150.jpg';
		wp_update_attachment_metadata( $id, $meta );

		$this->assertSame( 'pending', Record::load( $id )->state );
	}

	public function test_edit_resets_attempts_of_a_failed_image(): void {
		$id = $this->upload();
		$this->runner()->run();
		$r           = Record::load( $id );
		$r->state    = 'failed';
		$r->attempts = 3;
		$r->save();

		$meta         = wp_get_attachment_metadata( $id );
		$meta['file'] = dirname( $meta['file'] ) . '/img-edited-e99.jpg';
		wp_update_attachment_metadata( $id, $meta );

		$after = Record::load( $id );
		$this->assertSame( 'pending', $after->state );
		$this->assertSame( 0, $after->attempts );
	}

	public function test_budget_seconds_reads_ini_safely(): void {
		$runner = $this->runner();
		$real   = new Runner( new Converter( EncoderFactory::make( Capabilities::detect() ), Capabilities::detect(), null ), new LoadMonitor() );
		$was    = ini_get( 'max_execution_time' );
		ini_set( 'max_execution_time', '0' );
		$this->assertSame( 20, $real->budgetSeconds() );
		ini_set( 'max_execution_time', '30' );
		$this->assertSame( 15, $real->budgetSeconds() );
		ini_set( 'max_execution_time', '120' );
		$this->assertSame( 20, $real->budgetSeconds() );
		ini_set( 'max_execution_time', (string) $was );
		$this->assertNotNull( $runner );
	}

	public function test_schedule_does_not_duplicate(): void {
		Runner::schedule( 30 );
		$first = wp_next_scheduled( Runner::HOOK );
		Runner::schedule( 90 );
		$this->assertSame( $first, wp_next_scheduled( Runner::HOOK ) );
	}

	public function test_upload_queues_and_schedules(): void {
		$id = $this->upload();

		$this->assertSame( 'pending', get_post_meta( $id, Record::STATE_META, true ) );
		$this->assertNotFalse( wp_next_scheduled( Runner::HOOK ) );
		$this->assertContains( $id, ( new Queue() )->next( 50 ), 'Metadata is complete once the upload finishes.' );
	}

	public function test_image_edit_requeues(): void {
		$id = $this->upload();
		$this->runner()->run();
		$this->assertSame( 'done', Record::load( $id )->state );

		$meta         = wp_get_attachment_metadata( $id );
		$meta['file'] = dirname( $meta['file'] ) . '/img-edited-e1234.jpg';
		wp_update_attachment_metadata( $id, $meta );

		$this->assertSame( 'pending', Record::load( $id )->state );
		$this->assertTrue( Record::load( $id )->force );
	}

	public function test_unchanged_file_does_not_requeue(): void {
		$id = $this->upload();
		$this->runner()->run();

		wp_update_attachment_metadata( $id, wp_get_attachment_metadata( $id ) );

		$this->assertSame( 'done', Record::load( $id )->state );
	}

	public function test_own_metadata_writes_do_not_requeue(): void {
		$id = $this->upload();
		$this->runner()->run();

		$meta         = wp_get_attachment_metadata( $id );
		$meta['file'] = dirname( $meta['file'] ) . '/something-else.jpg';
		ExtraSizes::$updating = true;
		wp_update_attachment_metadata( $id, $meta );
		ExtraSizes::$updating = false;

		$this->assertSame( 'done', Record::load( $id )->state );
	}

	public function test_enabling_avif_requeues_done(): void {
		$id = $this->upload();
		$this->runner()->run();
		$this->assertSame( 'done', Record::load( $id )->state );
		wp_clear_scheduled_hook( Runner::HOOK );

		( new Settings() )->setAvif( true );

		$r = Record::load( $id );
		$this->assertSame( 'pending', $r->state );
		$this->assertFalse( $r->force );
		$this->assertNotFalse( wp_next_scheduled( Runner::HOOK ) );
	}

	public function test_batch_done_action_fires(): void {
		$this->upload();
		$this->upload();
		$seen = [];
		add_action(
			'i2w_batch_done',
			static function ( $converted, $remaining ) use ( &$seen ): void {
				$seen = [ $converted, $remaining ];
			},
			10,
			2
		);
		$before = (int) did_action( 'i2w_batch_done' );

		$this->runner()->run();

		$this->assertSame( $before + 1, did_action( 'i2w_batch_done' ) );
		$this->assertSame( [ 2, 0 ], $seen );
	}

	public function test_a_crash_after_the_converter_counted_the_attempt_counts_once(): void {
		$id    = $this->upload();
		$fired = false;
		// The converter saves the counted attempt before encoding; the crash comes right after that save.
		add_action(
			'updated_post_meta',
			static function ( $meta_id, $object_id, $key, $value ) use ( $id, &$fired ): void {
				if ( ! $fired && (int) $object_id === $id && Record::META === $key && 1 === ( $value['attempts'] ?? null ) ) {
					$fired = true;
					throw new \RuntimeException( 'fatal mid-encode' );
				}
			},
			10,
			4
		);

		$this->assertFalse( $this->runner()->processOne( $id ) );

		$this->assertTrue( $fired );
		$this->assertSame( 1, Record::load( $id )->attempts, 'One try, one attempt.' );
		$this->assertSame( 'pending', Record::load( $id )->state );
	}

	public function test_record_crash_without_a_prior_count_still_counts(): void {
		$id = $this->upload();
		Runner::recordCrash( $id, new \RuntimeException( 'boom' ) );
		$this->assertSame( 1, Record::load( $id )->attempts );
		Runner::recordCrash( $id, new \RuntimeException( 'boom' ), 0 );
		$this->assertSame( 1, Record::load( $id )->attempts, 'Already counted since the prior read.' );
		Runner::recordCrash( $id, new \RuntimeException( 'boom' ), 1 );
		$this->assertSame( 2, Record::load( $id )->attempts );
	}
}
