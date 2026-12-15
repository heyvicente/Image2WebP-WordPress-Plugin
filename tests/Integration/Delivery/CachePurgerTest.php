<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Integration\Delivery;

use Image2WebP\Delivery\CachePurger;
use Image2WebP\Delivery\Generation;
use WP_UnitTestCase;

/** Functions the purger looks for are defined once per process; the flags below record the calls. */
final class CachePurgerTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		delete_option( Generation::OPTION );
		delete_option( CachePurger::OPTION );
		wp_clear_scheduled_hook( CachePurger::EVENT );
		$GLOBALS['i2w_purge_calls'] = [];
	}

	public function tear_down(): void {
		wp_clear_scheduled_hook( CachePurger::EVENT );
		unset( $GLOBALS['i2w_purge_calls'] );
		remove_all_actions( 'litespeed_purge_all' );
		remove_all_actions( 'i2w_purge_caches_done' );
		parent::tear_down();
	}

	public function test_throttled_within_ten_minutes(): void {
		update_option( CachePurger::OPTION, time() - 100, false );
		$this->assertFalse( CachePurger::maybePurge( false ) );
		$this->assertSame( 0, Generation::current() );
	}

	public function test_purges_after_throttle(): void {
		update_option( CachePurger::OPTION, time() - 601, false );
		$this->assertTrue( CachePurger::maybePurge( false ) );
	}

	public function test_first_ever_purge_runs(): void {
		$this->assertTrue( CachePurger::maybePurge( false ) );
	}

	public function test_force_purges(): void {
		update_option( CachePurger::OPTION, time() - 10, false );
		$this->assertTrue( CachePurger::maybePurge( true ) );
	}

	public function test_purge_bumps_generation_and_records_time(): void {
		CachePurger::purgeAll();
		$this->assertSame( 1, Generation::current() );
		$this->assertEqualsWithDelta( time(), (int) get_option( CachePurger::OPTION ), 5 );
	}

	public function test_last_purge_is_not_autoloaded_but_generation_is(): void {
		CachePurger::purgeAll();
		$all = wp_load_alloptions();
		$this->assertArrayNotHasKey( CachePurger::OPTION, $all );
		$this->assertArrayHasKey( Generation::OPTION, $all );
	}

	public function test_every_purger_runs_and_a_broken_one_does_not_stop_the_others(): void {
		$ran = [];
		add_filter(
			'i2w_cache_purgers',
			static function () use ( &$ran ): array {
				return [
					'a' => static function () use ( &$ran ): void {
						$ran[] = 'a';
					},
					'b' => static function (): void {
						throw new \RuntimeException( 'broken' );
					},
					'c' => static function () use ( &$ran ): void {
						$ran[] = 'c';
					},
				];
			}
		);
		$done = 0;
		add_action(
			'i2w_purge_caches_done',
			static function () use ( &$done ): void {
				++$done;
			}
		);
		CachePurger::purgeAll();
		$this->assertSame( [ 'a', 'c' ], $ran );
		$this->assertSame( 1, $done );
		$this->assertSame( 1, Generation::current() );
	}

	public function test_none_available_is_fine(): void {
		add_filter( 'i2w_cache_purgers', '__return_empty_array' );
		CachePurger::purgeAll();
		$this->assertSame( 1, Generation::current() );
	}

	public function test_default_list_fires_the_action_based_purges(): void {
		$spy = 0;
		add_action(
			'litespeed_purge_all',
			static function () use ( &$spy ): void {
				++$spy;
			}
		);
		CachePurger::purgeAll();
		$this->assertSame( 1, $spy );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_default_list_calls_a_real_function_when_it_exists(): void {
		eval( 'function rocket_clean_domain() { $GLOBALS["i2w_purge_calls"][] = "rocket"; }' ); // phpcs:ignore Squiz.PHP.Eval
		$GLOBALS['i2w_purge_calls'] = [];
		CachePurger::purgeAll();
		$this->assertSame( [ 'rocket' ], $GLOBALS['i2w_purge_calls'] );
	}

	public function test_throttled_purge_schedules_one_trailing_event(): void {
		$last = time() - 100;
		update_option( CachePurger::OPTION, $last, false );
		CachePurger::maybePurge( false );
		CachePurger::maybePurge( false );
		$this->assertSame( $last + CachePurger::THROTTLE, wp_next_scheduled( CachePurger::EVENT ) );
		$cron = _get_cron_array();
		$this->assertCount( 1, $cron[ $last + CachePurger::THROTTLE ][ CachePurger::EVENT ], 'One event, not duplicated.' );
		$count = 0;
		foreach ( $cron as $hooks ) {
			$count += count( $hooks[ CachePurger::EVENT ] ?? [] );
		}
		$this->assertSame( 1, $count );
		$this->assertSame( 0, Generation::current() );
		do_action( CachePurger::EVENT );
		$this->assertSame( 1, Generation::current(), 'The trailing event purges.' );
	}

	public function test_batch_done_wiring(): void {
		do_action( 'i2w_batch_done', 0, 5 );
		$this->assertSame( 0, Generation::current(), 'Nothing converted: no purge.' );
		do_action( 'i2w_batch_done', 3, 5 );
		$this->assertSame( 1, Generation::current() );
		do_action( 'i2w_batch_done', 1, 0 ); // A single upload ends with an empty queue: still throttled.
		$this->assertSame( 1, Generation::current() );
		$this->assertNotFalse( wp_next_scheduled( CachePurger::EVENT ) );
	}

	public function test_a_purge_cancels_the_pending_trailing_event(): void {
		update_option( CachePurger::OPTION, time() - 100, false );
		CachePurger::maybePurge( false );
		$this->assertNotFalse( wp_next_scheduled( CachePurger::EVENT ) );
		CachePurger::maybePurge( true );
		$this->assertFalse( wp_next_scheduled( CachePurger::EVENT ), 'No second purge seconds later.' );
	}

	public function test_trailing_event_rearms_after_it_fires(): void {
		update_option( CachePurger::OPTION, time() - 100, false );
		CachePurger::maybePurge( false );
		wp_clear_scheduled_hook( CachePurger::EVENT ); // Cron consumed the event...
		do_action( CachePurger::EVENT ); // ...and ran it.
		$this->assertFalse( wp_next_scheduled( CachePurger::EVENT ) );
		CachePurger::maybePurge( false ); // Throttled again, right after.
		$this->assertNotFalse( wp_next_scheduled( CachePurger::EVENT ) );
	}

	public function test_a_future_last_purge_time_does_not_block_purging(): void {
		update_option( CachePurger::OPTION, time() + DAY_IN_SECONDS, false );
		$this->assertFalse( CachePurger::maybePurge( false ), 'Clamped to now: still throttled, not stuck.' );
		$this->assertLessThanOrEqual( time() + CachePurger::THROTTLE, (int) wp_next_scheduled( CachePurger::EVENT ) );
	}
}
