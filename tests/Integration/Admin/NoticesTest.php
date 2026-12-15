<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Integration\Admin;

use Image2WebP\Admin\Notices;
use Image2WebP\Plugin;
use Image2WebP\Requirements;
use WP_UnitTestCase;

final class NoticesTest extends WP_UnitTestCase {

	private int $admin;

	public function set_up(): void {
		parent::set_up();
		$this->admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->admin );
		update_option( 'active_plugins', [] );
		$_POST = $_GET = $_REQUEST = [];
	}

	public function tear_down(): void {
		unset( $GLOBALS['current_screen'] );
		$_POST = $_GET = $_REQUEST = [];
		parent::tear_down();
	}

	private function conflict( string $screen = 'upload' ): string {
		set_current_screen( $screen );
		ob_start();
		Notices::conflict();
		return (string) ob_get_clean();
	}

	public function test_conflict_notice_lists_active_optimiser(): void {
		update_option( 'active_plugins', [ 'ewww-image-optimizer/ewww-image-optimizer.php', 'hello/hello.php' ] );
		$html = $this->conflict();
		$this->assertStringContainsString( 'EWWW Image Optimizer', $html );
		$this->assertStringNotContainsString( 'hello', $html );
		$this->assertStringContainsString( 'WebP', $html );
	}

	public function test_notice_recommends_feature_not_deactivation_and_litespeed_cache_ok(): void {
		update_option( 'active_plugins', [ 'litespeed-cache/litespeed-cache.php' ] );
		$html = $this->conflict();
		$this->assertStringContainsString( 'LiteSpeed Cache', $html );
		$this->assertStringContainsString( 'page cache', $html );
		$this->assertStringNotContainsString( 'deactivate LiteSpeed', $html );
	}

	public function test_no_notice_without_conflicts(): void {
		$this->assertSame( '', $this->conflict() );
	}

	public function test_only_on_plugins_plugin_page_media_library_and_dashboard(): void {
		update_option( 'active_plugins', [ 'imagify/imagify.php' ] );
		$this->assertNotSame( '', $this->conflict( 'upload' ) );
		$this->assertNotSame( '', $this->conflict( 'dashboard' ) );
		$this->assertNotSame( '', $this->conflict( 'media_page_image2webp' ) );
		$this->assertNotSame( '', $this->conflict( 'plugins' ) );
		$this->assertNotSame( '', $this->conflict( 'plugins-network' ) );
		$this->assertSame( '', $this->conflict( 'edit-post' ) );
		$this->assertSame( '', $this->conflict( 'options-general' ) );
	}

	public function test_admins_only(): void {
		update_option( 'active_plugins', [ 'imagify/imagify.php' ] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertSame( '', $this->conflict() );
	}

	public function test_dismissal_is_per_user_and_persists(): void {
		update_option( 'active_plugins', [ 'imagify/imagify.php' ] );
		$_POST = $_REQUEST = [ '_wpnonce' => wp_create_nonce( 'i2w_dismiss_conflicts' ) ];
		$hook  = static function ( $l ) {
			throw new \RuntimeException( 'redirect' );
		};
		add_filter( 'wp_redirect', $hook );
		try {
			Notices::dismiss();
			$this->fail( 'Expected a redirect.' );
		} catch ( \RuntimeException ) {
			$this->assertTrue( true );
		} finally {
			remove_filter( 'wp_redirect', $hook );
		}
		$this->assertSame( '', $this->conflict() );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->assertNotSame( '', $this->conflict(), 'Another admin still sees it.' );
	}

	public function test_a_newly_activated_optimiser_shows_again_after_dismissal(): void {
		update_option( 'active_plugins', [ 'imagify/imagify.php' ] );
		update_user_meta( $this->admin, Notices::DISMISSED_META, [ 'imagify/imagify.php' ] );
		$this->assertSame( '', $this->conflict() );
		update_option( 'active_plugins', [ 'imagify/imagify.php', 'wp-smushit/wp-smush.php' ] );
		$html = $this->conflict();
		$this->assertStringContainsString( 'Smush', $html );
		$this->assertStringNotContainsString( 'Imagify', $html );
	}

	public function test_dismiss_refuses_bad_nonce(): void {
		update_option( 'active_plugins', [ 'imagify/imagify.php' ] );
		$_POST = $_REQUEST = [ '_wpnonce' => 'bad' ];
		try {
			Notices::dismiss();
			$this->fail( 'Bad nonce must be refused.' );
		} catch ( \WPDieException ) {
			$this->assertSame( [], array_filter( (array) get_user_meta( $this->admin, Notices::DISMISSED_META, true ) ) );
		}
	}

	public function test_dismiss_refuses_users_without_capability(): void {
		update_option( 'active_plugins', [ 'imagify/imagify.php' ] );
		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor ); // Switch first, then mint the nonce as the editor.
		$_POST = $_REQUEST = [ '_wpnonce' => wp_create_nonce( 'i2w_dismiss_conflicts' ) ];
		try {
			Notices::dismiss();
			$this->fail( 'An editor must be refused.' );
		} catch ( \WPDieException ) {
			$this->assertSame( '', get_user_meta( $editor, Notices::DISMISSED_META, true ) );
		}
	}

	public function test_network_activated_plugins_count(): void {
		if ( ! is_multisite() ) {
			$this->assertSame( [], Notices::activeConflicts( [], [] ), 'Single site: nothing to merge.' );
		}
		$found = Notices::activeConflicts( [], [ 'wp-smushit/wp-smush.php' => 123 ] );
		$this->assertSame( [ 'wp-smushit/wp-smush.php' => 'Smush' ], $found );
	}

	public function test_every_known_optimiser_has_a_name(): void {
		$this->assertCount( 9, Notices::CONFLICTING );
		$this->assertSame( 'Modern Image Formats', Notices::CONFLICTING['webp-uploads/load.php'] );
	}

	public function test_flash_message_comes_from_the_map_and_is_admin_only(): void {
		set_current_screen( 'upload' );
		$_GET['i2w_notice'] = 'converted';
		ob_start();
		Notices::flash();
		$this->assertStringContainsString( 'notice-success', (string) ob_get_clean() );

		$_GET['i2w_notice'] = '<b>evil</b>';
		ob_start();
		Notices::flash();
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_requirements_notice_when_no_encoder(): void {
		$problems = Requirements::problems( PHP_VERSION, (string) get_bloginfo( 'version' ), false );
		ob_start();
		Plugin::render_problems( $problems );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'cannot create WebP', $html );
		$this->assertStringContainsString( 'notice-error', $html );
	}

	public function test_admin_hooks_register_only_through_register(): void {
		$this->assertFalse( has_action( 'admin_menu', [ \Image2WebP\Admin\SettingsPage::class, 'add_menu' ] ) );
		\Image2WebP\Admin\Admin::register();
		$this->assertNotFalse( has_action( 'admin_menu', [ \Image2WebP\Admin\SettingsPage::class, 'add_menu' ] ) );
		$this->assertNotFalse( has_action( 'admin_post_i2w_convert_one', [ \Image2WebP\Admin\SettingsPage::class, 'convert_one' ] ) );
		$this->assertNotFalse( has_filter( 'manage_media_columns', [ \Image2WebP\Admin\MediaColumn::class, 'add_column' ] ) );
		$this->assertNotFalse( has_action( 'admin_notices', [ Notices::class, 'conflict' ] ) );
		$this->assertNotFalse( has_action( 'network_admin_notices', [ Notices::class, 'conflict' ] ), 'The network Plugins screen too.' );
	}
}
