<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Integration;

use WP_UnitTestCase;

final class BootTest extends WP_UnitTestCase {
	public function test_plugin_booted(): void {
		$this->assertTrue( class_exists( \Image2WebP\Plugin::class ) );
		$this->assertSame( '8.5.12', I2W_MIN_PHP );
	}
}
