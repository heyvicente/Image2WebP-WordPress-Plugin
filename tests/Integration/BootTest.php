<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Integration;

use WP_UnitTestCase;

final class BootTest extends WP_UnitTestCase {
	public function test_plugin_booted(): void {
		$this->assertTrue( class_exists( \Image2WebP\Plugin::class ) );
		$this->assertSame( '8.5.12', I2W_MIN_PHP );
	}

	public function test_problems_notice_is_escaped_and_admin_only(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		ob_start();
		\Image2WebP\Plugin::render_problems( [ '<script>x</script>' ] );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringNotContainsString( '<script>', $html );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		ob_start();
		\Image2WebP\Plugin::render_problems( [ 'x' ] );
		$this->assertSame( '', ob_get_clean() );
	}
}
