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

	public function test_capabilities_are_probed_once_then_cached(): void {
		delete_option( \Image2WebP\Encoder\Capabilities::OPTION );
		$probes   = 0;
		$detector = static function () use ( &$probes ) {
			++$probes;
			return new \Image2WebP\Encoder\Capabilities( 'gd', [ \Image2WebP\Format::Webp ] );
		};

		$first  = \Image2WebP\Encoder\Capabilities::cached( $detector );
		$second = \Image2WebP\Encoder\Capabilities::cached( $detector );

		$this->assertSame( 1, $probes );
		$this->assertSame( 'gd', $second->engine );
		$this->assertSame( 'gd', $second->engineFor( \Image2WebP\Format::Webp ) );
		$this->assertEquals( $first->formats, $second->formats );
	}

	public function test_cache_is_invalidated_when_the_server_changes(): void {
		update_option( \Image2WebP\Encoder\Capabilities::OPTION, [ 'fingerprint' => 'old', 'engine' => 'gd', 'engines' => [ 'webp' => 'gd' ] ] );
		$probes = 0;
		\Image2WebP\Encoder\Capabilities::cached(
			static function () use ( &$probes ) {
				++$probes;
				return new \Image2WebP\Encoder\Capabilities( null, [] );
			}
		);
		$this->assertSame( 1, $probes );
	}
}
