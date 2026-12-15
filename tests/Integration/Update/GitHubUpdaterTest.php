<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Integration\Update;

use Image2WebP\Update\GitHubUpdater;
use WP_Error;
use WP_UnitTestCase;

final class GitHubUpdaterTest extends WP_UnitTestCase {

	private const FILE    = 'image2webp/image2webp.php';
	private const PACKAGE = 'https://github.com/heyvicente/Image2WebP-WordPress-Plugin/releases/download/v0.2.0/image2webp.zip';

	/** @var list<string> URLs the fake HTTP closure was asked for. */
	private array $calls = [];

	public function set_up(): void {
		parent::set_up();
		delete_site_transient( GitHubUpdater::CACHE );
		delete_site_transient( GitHubUpdater::LAST );
		delete_site_transient( 'update_plugins' );
		$this->calls = [];
	}

	public function tear_down(): void {
		unset( $_GET['force-check'], $GLOBALS['wp_filesystem'] );
		delete_site_transient( GitHubUpdater::CACHE );
		delete_site_transient( GitHubUpdater::LAST );
		delete_site_transient( 'update_plugins' );
		wp_cache_delete( 'plugins', 'plugins' );
		parent::tear_down();
	}

	/** @param array<string, mixed>|WP_Error|string $manifest A manifest, a raw body, or an error. */
	private function updater( string $version, array|WP_Error|string $manifest = [], int $code = 200, string $file = self::FILE ): GitHubUpdater {
		$manifest = [] === $manifest ? $this->manifest() : $manifest;
		$http     = function ( string $url, array $args ) use ( $manifest, $code ) {
			$this->calls[] = $url;
			$this->assertSame( 5, $args['timeout'] );
			if ( $manifest instanceof WP_Error ) {
				return $manifest;
			}
			return [
				'response' => [ 'code' => $code, 'message' => '' ],
				'body'     => is_string( $manifest ) ? $manifest : (string) wp_json_encode( $manifest ),
				'headers'  => [],
			];
		};
		return new GitHubUpdater( $file, $version, \Closure::fromCallable( $http ) );
	}

	/** @return array<string, string> */
	private function manifest( array $overrides = [] ): array {
		return array_merge(
			[
				'version'      => '0.2.0',
				'requires'     => '7.2',
				'requires_php' => '8.5.12',
				'tested'       => '7.2',
				'package'      => self::PACKAGE,
			],
			$overrides
		);
	}

	/** The plugin data core passes to `update_plugins_github.com`. */
	private function pluginData( string $version ): array {
		return [
			'Name'      => 'Image2WebP',
			'Version'   => $version,
			'UpdateURI' => 'https://github.com/heyvicente/Image2WebP-WordPress-Plugin',
		];
	}

	/**
	 * Runs core's real update check with our plugin "installed" at self::FILE and WordPress.org answering
	 * that it knows nothing about it.
	 */
	private function runCoreUpdateCheck( GitHubUpdater $updater, string $installed ): object {
		remove_all_filters( 'update_plugins_github.com' );
		$updater->register();
		wp_cache_set( 'plugins', [ '' => [ self::FILE => array_merge( get_plugin_data( I2W_FILE, false, false ), $this->pluginData( $installed ) ) ] ], 'plugins' );
		$wporg = static function ( $pre, $args, $url ) {
			if ( str_contains( (string) $url, 'api.wordpress.org/plugins/update-check' ) ) {
				return [
					'response' => [ 'code' => 200, 'message' => 'OK' ],
					'body'     => '{"plugins":[],"translations":[],"no_update":[]}',
					'headers'  => [],
				];
			}
			return $pre;
		};
		add_filter( 'pre_http_request', $wporg, 10, 3 );
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		wp_update_plugins();
		remove_filter( 'pre_http_request', $wporg, 10 );
		return get_site_transient( 'update_plugins' );
	}

	public function test_offers_newer_release(): void {
		$t = $this->runCoreUpdateCheck( $this->updater( '0.1.0' ), '0.1.0' );

		$offer = $t->response[ self::FILE ];
		$this->assertSame( '0.2.0', $offer->new_version );
		$this->assertSame( '8.5.12', $offer->requires_php );
		$this->assertSame( '7.2', $offer->requires );
		$this->assertSame( self::PACKAGE, $offer->package );
		$this->assertSame( 'image2webp', $offer->slug );
		$this->assertSame( self::FILE, $offer->plugin );
	}

	public function test_no_offer_when_current(): void {
		$t = $this->runCoreUpdateCheck( $this->updater( '0.2.0' ), '0.2.0' );

		$this->assertArrayNotHasKey( self::FILE, $t->response );
		$this->assertSame( '0.2.0', $t->no_update[ self::FILE ]->new_version );
	}

	public function test_still_offers_release_needing_newer_php_so_core_can_warn(): void {
		$update = $this->updater( '0.1.0', $this->manifest( [ 'requires_php' => '99.0' ] ) )
			->filterUpdate( false, $this->pluginData( '0.1.0' ), self::FILE, [] );

		$this->assertSame( '99.0', $update['requires_php'] );
	}

	public function test_ignores_other_plugins_on_github(): void {
		$update = $this->updater( '0.1.0' )->filterUpdate( [ 'version' => '9.9' ], $this->pluginData( '1.0' ), 'other/other.php', [] );

		$this->assertSame( [ 'version' => '9.9' ], $update );
		$this->assertSame( [], $this->calls );
	}

	public function test_fetches_the_latest_release_manifest(): void {
		$this->updater( '0.1.0' )->filterUpdate( false, $this->pluginData( '0.1.0' ), self::FILE, [] );

		$this->assertSame( [ 'https://github.com/heyvicente/Image2WebP-WordPress-Plugin/releases/latest/download/manifest.json' ], $this->calls );
	}

	public function test_caches_manifest_12h(): void {
		$updater = $this->updater( '0.1.0' );
		$updater->filterUpdate( false, $this->pluginData( '0.1.0' ), self::FILE, [] );
		$second = $updater->filterUpdate( false, $this->pluginData( '0.1.0' ), self::FILE, [] );

		$this->assertCount( 1, $this->calls );
		$this->assertSame( '0.2.0', $second['version'] );
		$this->assertEqualsWithDelta( time() + 12 * HOUR_IN_SECONDS, (int) get_option( '_site_transient_timeout_' . GitHubUpdater::CACHE ), 5 );
	}

	public function test_http_failure_is_silent_and_cached_for_an_hour(): void {
		$updater = $this->updater( '0.1.0', new WP_Error( 'http_request_failed', 'timed out' ) );

		$this->assertFalse( $updater->filterUpdate( false, $this->pluginData( '0.1.0' ), self::FILE, [] ) );
		$this->assertFalse( $updater->filterUpdate( false, $this->pluginData( '0.1.0' ), self::FILE, [] ) );
		$this->assertCount( 1, $this->calls, 'A GitHub outage is not retried on every admin page.' );
		$this->assertEqualsWithDelta( time() + HOUR_IN_SECONDS, (int) get_option( '_site_transient_timeout_' . GitHubUpdater::CACHE ), 5 );
	}

	public function test_http_failure_leaves_core_transient_unchanged(): void {
		$t = $this->runCoreUpdateCheck( $this->updater( '0.1.0', new WP_Error( 'http_request_failed', 'down' ) ), '0.1.0' );

		$this->assertArrayNotHasKey( self::FILE, $t->response );
		$this->assertArrayNotHasKey( self::FILE, $t->no_update );
	}

	public function test_bad_responses_are_ignored(): void {
		$this->assertFalse( $this->updater( '0.1.0', $this->manifest(), 404 )->filterUpdate( false, $this->pluginData( '0.1.0' ), self::FILE, [] ) );
		delete_site_transient( GitHubUpdater::CACHE );
		$this->assertFalse( $this->updater( '0.1.0', 'not json' )->filterUpdate( false, $this->pluginData( '0.1.0' ), self::FILE, [] ) );
	}

	/** @return array<string, array{0: array<string, string>}> */
	public static function badManifests(): array {
		return [
			'other host'           => [ [ 'package' => 'https://evil.example.com/image2webp.zip' ] ],
			'lookalike host'       => [ [ 'package' => 'https://github.com.evil.example/image2webp.zip' ] ],
			'plain http'           => [ [ 'package' => 'http://github.com/heyvicente/Image2WebP-WordPress-Plugin/releases/download/v0.2.0/image2webp.zip' ] ],
			'another repo'         => [ [ 'package' => 'https://github.com/someone/else/releases/download/v0.2.0/image2webp.zip' ] ],
			'userinfo trick'       => [ [ 'package' => 'https://github.com@evil.example/image2webp.zip' ] ],
			'not a version'        => [ [ 'version' => '0.2.0<script>' ] ],
			'bad requires_php'     => [ [ 'requires_php' => 'latest' ] ],
			'missing package'      => [ [ 'package' => '' ] ],
			'dot segments'         => [ [ 'package' => 'https://github.com/heyvicente/Image2WebP-WordPress-Plugin/releases/download/../../../../evil/repo/releases/download/v0.2.0/image2webp.zip' ] ],
			'encoded dot segments' => [ [ 'package' => 'https://github.com/heyvicente/Image2WebP-WordPress-Plugin/releases/download/%2e%2e/%2e%2e/%2e%2e/%2e%2e/evil/repo/releases/download/v0.2.0/image2webp.zip' ] ],
			'query string'         => [ [ 'package' => self::PACKAGE . '?redirect=https://evil.example' ] ],
			'fragment'             => [ [ 'package' => self::PACKAGE . '#x' ] ],
			'asset host'           => [ [ 'package' => 'https://objects.githubusercontent.com/github-production-release-asset/OTHER/image2webp.zip' ] ],
			'release asset host'   => [ [ 'package' => 'https://release-assets.githubusercontent.com/x/image2webp.zip' ] ],
			'port'                 => [ [ 'package' => 'https://github.com:443/heyvicente/Image2WebP-WordPress-Plugin/releases/download/v0.2.0/image2webp.zip' ] ],
			'other file name'      => [ [ 'package' => 'https://github.com/heyvicente/Image2WebP-WordPress-Plugin/releases/download/v0.2.0/other.zip' ] ],
			'version mismatch'     => [ [ 'version' => '0.3.0' ] ],
			'trailing newline'     => [ [ 'version' => "0.2.0\n" ] ],
		];
	}

	/** @dataProvider badManifests */
	public function test_rejects_bad_manifest( array $overrides ): void {
		$update = $this->updater( '0.1.0', $this->manifest( $overrides ) )
			->filterUpdate( false, $this->pluginData( '0.1.0' ), self::FILE, [] );

		$this->assertFalse( $update );
	}

	public function test_failure_falls_back_to_last_good_manifest(): void {
		$this->updater( '0.1.0' )->filterUpdate( false, $this->pluginData( '0.1.0' ), self::FILE, [] );
		delete_site_transient( GitHubUpdater::CACHE ); // 12 h later.

		$update = $this->updater( '0.1.0', new WP_Error( 'down', 'down' ) )
			->filterUpdate( false, $this->pluginData( '0.1.0' ), self::FILE, [] );

		$this->assertSame( '0.2.0', $update['version'], 'A pending update does not vanish while GitHub is down.' );
		$this->assertCount( 2, $this->calls );
		$this->assertArrayNotHasKey( '_site_transient_' . GitHubUpdater::LAST, wp_load_alloptions() );
	}

	public function test_force_check_forgets_the_cache(): void {
		$updater = $this->updater( '0.1.0' );
		$updater->filterUpdate( false, $this->pluginData( '0.1.0' ), self::FILE, [] );

		$updater->onForceCheck();
		$this->assertNotFalse( get_site_transient( GitHubUpdater::CACHE ), 'Plain visits to the Updates screen keep it.' );

		$_GET['force-check'] = '1';
		$updater->onForceCheck();
		$this->assertFalse( get_site_transient( GitHubUpdater::CACHE ) );
	}

	public function test_updating_this_plugin_forgets_the_cache(): void {
		$updater = $this->updater( '0.1.0' );
		$updater->filterUpdate( false, $this->pluginData( '0.1.0' ), self::FILE, [] );

		$updater->onUpgraded( null, [ 'type' => 'plugin', 'plugins' => [ 'other/other.php' ] ] );
		$this->assertNotFalse( get_site_transient( GitHubUpdater::CACHE ) );

		$updater->onUpgraded( null, [ 'type' => 'plugin', 'plugins' => [ 'other/other.php', self::FILE ] ] );
		$this->assertFalse( get_site_transient( GitHubUpdater::CACHE ) );

		set_site_transient( GitHubUpdater::CACHE, [ 'manifest' => null ], HOUR_IN_SECONDS );
		$updater->onUpgraded( null, [ 'type' => 'plugin', 'plugin' => self::FILE ] );
		$this->assertFalse( get_site_transient( GitHubUpdater::CACHE ) );
	}

	public function test_cleanup_removes_both_caches(): void {
		$this->updater( '0.1.0' )->filterUpdate( false, $this->pluginData( '0.1.0' ), self::FILE, [] );

		\Image2WebP\Cleanup::run( PHP_INT_MAX );

		$this->assertFalse( get_site_transient( GitHubUpdater::CACHE ) );
		$this->assertFalse( get_site_transient( GitHubUpdater::LAST ) );
	}

	public function test_plugins_api_details(): void {
		$info = $this->updater( '0.1.0' )->filterPluginsApi( false, 'plugin_information', (object) [ 'slug' => 'image2webp' ] );

		$this->assertSame( 'Image2WebP', $info->name );
		$this->assertSame( 'image2webp', $info->slug );
		$this->assertSame( '0.2.0', $info->version );
		$this->assertSame( '8.5.12', $info->requires_php );
		$this->assertSame( self::PACKAGE, $info->download_link );
		$this->assertArrayHasKey( 'description', $info->sections );
		$this->assertArrayHasKey( 'changelog', $info->sections );
	}

	public function test_plugins_api_uses_folder_name_as_slug(): void {
		$updater = $this->updater( '0.1.0', [], 200, 'image2webp-main/image2webp.php' );

		$this->assertFalse( $updater->filterPluginsApi( false, 'plugin_information', (object) [ 'slug' => 'image2webp' ] ) );
		$this->assertSame( 'image2webp-main', $updater->filterPluginsApi( false, 'plugin_information', (object) [ 'slug' => 'image2webp-main' ] )->slug );
	}

	public function test_plugins_api_leaves_other_requests_alone(): void {
		$updater = $this->updater( '0.1.0' );

		$this->assertFalse( $updater->filterPluginsApi( false, 'plugin_information', (object) [ 'slug' => 'akismet' ] ) );
		$this->assertFalse( $updater->filterPluginsApi( false, 'query_plugins', (object) [ 'slug' => 'image2webp' ] ) );
		$this->assertSame( [], $this->calls );
	}

	public function test_plugins_api_without_github_still_answers_from_the_installed_copy(): void {
		$info = $this->updater( '0.1.0', new WP_Error( 'down', 'down' ) )
			->filterPluginsApi( false, 'plugin_information', (object) [ 'slug' => 'image2webp' ] );

		$this->assertSame( '0.1.0', $info->version, 'Never falls through to a different "image2webp" on WordPress.org.' );
		$this->assertObjectNotHasProperty( 'download_link', $info );
	}

	public function test_renames_unpacked_folder_to_the_installed_one(): void {
		$base = get_temp_dir() . 'i2w-upgrade-' . wp_generate_password( 6, false );
		mkdir( $base . '/image2webp', 0777, true );
		$updater = $this->updater( '0.1.0', [], 200, 'image2webp-main/image2webp.php' );

		$source = $updater->fixSourceFolder( $base . '/image2webp/', $base, null, [ 'plugin' => 'image2webp-main/image2webp.php' ] );

		$this->assertSame( $base . '/image2webp-main/', $source );
		$this->assertDirectoryExists( $base . '/image2webp-main' );
		$this->assertSame( $base . '/other/', $updater->fixSourceFolder( $base . '/other/', $base, null, [ 'plugin' => 'other/other.php' ] ) );
		rmdir( $base . '/image2webp-main' );
		rmdir( $base );
	}

	public function test_renames_with_the_wordpress_filesystem_when_available(): void {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		$moves = [];
		$GLOBALS['wp_filesystem'] = new class( $moves ) extends \WP_Filesystem_Direct {
			public function __construct( public array &$moves ) {
				parent::__construct( null );
			}
			public function move( $source, $destination, $overwrite = false ) {
				$this->moves[] = [ $source, $destination ];
				return parent::move( $source, $destination, $overwrite );
			}
		};
		$base = get_temp_dir() . 'i2w-upgrade-' . wp_generate_password( 6, false );
		mkdir( $base . '/image2webp', 0777, true );

		$source = $this->updater( '0.1.0', [], 200, 'image2webp-main/image2webp.php' )
			->fixSourceFolder( $base . '/image2webp/', $base, null, [ 'plugin' => 'image2webp-main/image2webp.php' ] );

		$this->assertSame( $base . '/image2webp-main/', $source );
		$this->assertSame( [ [ $base . '/image2webp', $base . '/image2webp-main' ] ], $moves );
		$this->assertDirectoryExists( $base . '/image2webp-main' );
		rmdir( $base . '/image2webp-main' );
		rmdir( $base );
	}

	public function test_source_folder_passes_errors_and_odd_packages_through(): void {
		$updater = $this->updater( '0.1.0', [], 200, 'image2webp-main/image2webp.php' );
		$extra   = [ 'plugin' => 'image2webp-main/image2webp.php' ];
		$error   = new WP_Error( 'incompatible_archive', 'bad zip' );

		$this->assertSame( $error, $updater->fixSourceFolder( $error, '/tmp/upgrade/x', null, $extra ) );

		// Several root folders: core passes the unpack folder itself as the source.
		$base = get_temp_dir() . 'i2w-upgrade-' . wp_generate_password( 6, false );
		mkdir( $base . '/a', 0777, true );
		mkdir( $base . '/b' );
		$this->assertSame( $base . '/', $updater->fixSourceFolder( $base . '/', $base, null, $extra ) );
		$this->assertDirectoryExists( $base . '/a' );
		$this->assertDirectoryExists( $base . '/b' );
		$this->assertDirectoryDoesNotExist( $base . '/image2webp-main' );
		rmdir( $base . '/a' );
		rmdir( $base . '/b' );
		rmdir( $base );
	}

	public function test_registering_fetches_nothing(): void {
		$this->updater( '0.1.0' )->register();

		$this->assertSame( [], $this->calls );
		$this->assertNotFalse( has_filter( 'update_plugins_github.com' ) );
		$this->assertNotFalse( has_filter( 'plugins_api' ) );
	}

	public function test_boot_registers_the_updater_for_this_install(): void {
		$slug     = dirname( plugin_basename( I2W_FILE ) );
		$manifest = function ( $pre, $args, $url ) {
			if ( str_ends_with( (string) $url, '/releases/latest/download/manifest.json' ) ) {
				$this->calls[] = $url;
				return [
					'response' => [ 'code' => 200, 'message' => 'OK' ],
					'body'     => (string) wp_json_encode( $this->manifest() ),
					'headers'  => [],
				];
			}
			return $pre;
		};
		add_filter( 'pre_http_request', $manifest, 10, 3 );

		$info = apply_filters( 'plugins_api', false, 'plugin_information', (object) [ 'slug' => $slug ] );

		remove_filter( 'pre_http_request', $manifest, 10 );
		$this->assertNotFalse( has_filter( 'update_plugins_github.com' ) );
		$this->assertSame( $slug, $info->slug );
		$this->assertSame( '0.2.0', $info->version );
		$this->assertCount( 1, $this->calls );
	}
}
