<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Unit\Queue;

use Image2WebP\Queue\LoadMonitor;
use PHPUnit\Framework\TestCase;

final class LoadMonitorTest extends TestCase {

	public function test_busy_above_threshold(): void {
		$this->assertTrue( ( new LoadMonitor( fn() => [ 3.1, 0, 0 ], 4 ) )->isBusy() );
	}

	public function test_not_busy_below(): void {
		$this->assertFalse( ( new LoadMonitor( fn() => [ 2.9, 0, 0 ], 4 ) )->isBusy() );
	}

	public function test_exactly_at_threshold_is_not_busy(): void {
		$this->assertFalse( ( new LoadMonitor( fn() => [ 3.0, 0, 0 ], 4 ) )->isBusy() );
	}

	public function test_unavailable_is_not_busy(): void {
		$this->assertFalse( ( new LoadMonitor( fn() => false, 4 ) )->isBusy() );
		$this->assertFalse( ( new LoadMonitor( fn() => [], 4 ) )->isBusy() );
	}

	public function test_unknown_core_count_is_not_busy(): void {
		$this->assertFalse( ( new LoadMonitor( fn() => [ 99.0, 0, 0 ], null, fn() => null ) )->isBusy() );
	}

	public function test_detected_core_count_is_used(): void {
		$this->assertTrue( ( new LoadMonitor( fn() => [ 99.0, 0, 0 ], null, fn() => 2 ) )->isBusy() );
	}
}
