<?php
/**
 * One-click updates from the GitHub releases of this plugin.
 *
 * The plugin header carries `Update URI: https://github.com/...`, so since WordPress 5.8 core never asks
 * WordPress.org about it and instead fires `update_plugins_github.com` during its own update check. This
 * class answers that filter (and `plugins_api`, for the "View details" box) from a small manifest.json
 * attached to the latest release. The manifest is only fetched inside those filters, never on visitor
 * requests, and both successes and failures are cached so GitHub is asked at most every 12 h (1 h after
 * a failure). The last good manifest is kept, so a pending update does not vanish while GitHub is down.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Update;

final class GitHubUpdater {

	public const REPO = 'heyvicente/Image2WebP-WordPress-Plugin';

	/** Site transient holding the last manifest (or the last failure). */
	public const CACHE = 'i2w_update_manifest';

	public const MANIFEST_URL = 'https://github.com/' . self::REPO . '/releases/latest/download/manifest.json';

	private const TTL      = 12 * HOUR_IN_SECONDS;
	private const FAIL_TTL = HOUR_IN_SECONDS;

	/** Site transient (no expiry) holding the last manifest that validated, used while GitHub is unreachable. */
	public const LAST = 'i2w_update_manifest_last';

	/**
	 * The only package URL accepted: this repository's release asset, exactly as bin/build-manifest.php
	 * writes it. No query, fragment, port, userinfo or dot segments can match. Core follows GitHub's own
	 * redirect to its asset host when downloading.
	 */
	private const PACKAGE = '~^https://github\.com/heyvicente/Image2WebP-WordPress-Plugin/releases/download/v(\d+(?:\.\d+){0,3})/image2webp\.zip\z~';

	private const VERSION = '/^\d+(\.\d+){0,3}\z/';

	/** Directory name of the installed plugin; WordPress uses it as the slug. */
	private string $slug;

	/**
	 * @param string        $pluginFile Plugin basename, for example image2webp/image2webp.php (the folder may differ).
	 * @param string        $version    Installed version.
	 * @param \Closure|null $http       Same contract as wp_remote_get( $url, $args ); for tests.
	 */
	public function __construct(
		public readonly string $pluginFile,
		private readonly string $version,
		private readonly ?\Closure $http = null
	) {
		$this->slug = dirname( $pluginFile );
	}

	/** Hooks only: nothing is fetched until WordPress asks. */
	public function register(): void {
		$host = (string) wp_parse_url( 'https://github.com/' . self::REPO, PHP_URL_HOST );
		add_filter( 'update_plugins_' . $host, [ $this, 'filterUpdate' ], 10, 4 );
		add_filter( 'plugins_api', [ $this, 'filterPluginsApi' ], 10, 3 );
		add_filter( 'upgrader_source_selection', [ $this, 'fixSourceFolder' ], 10, 4 );
		// Before core's own wp_update_plugins (priority 10) on the same hook.
		add_action( 'load-update-core.php', [ $this, 'onForceCheck' ], 5 );
		add_action( 'upgrader_process_complete', [ $this, 'onUpgraded' ], 10, 2 );
	}

	/** Updates screen "Check again" (`?force-check=1`): ask GitHub afresh too. */
	public function onForceCheck(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only forgets a cache, like core's own force-check.
		if ( ! empty( $_GET['force-check'] ) ) {
			delete_site_transient( self::CACHE );
		}
	}

	/**
	 * After this plugin was updated, forget the cached manifest so the next check starts fresh.
	 *
	 * @param mixed $upgrader   The upgrader (unused).
	 * @param mixed $hook_extra Details: `type`, and `plugin` or `plugins`.
	 */
	public function onUpgraded( mixed $upgrader, mixed $hook_extra ): void {
		unset( $upgrader );
		if ( ! is_array( $hook_extra ) || 'plugin' !== ( $hook_extra['type'] ?? null ) ) {
			return;
		}
		$plugins = (array) ( $hook_extra['plugins'] ?? [] );
		if ( isset( $hook_extra['plugin'] ) ) {
			$plugins[] = $hook_extra['plugin'];
		}
		if ( in_array( $this->pluginFile, $plugins, true ) ) {
			delete_site_transient( self::CACHE );
		}
	}

	/**
	 * `update_plugins_github.com`: the latest release, for core to compare with the installed version.
	 * Core decides between "update available" and "up to date", and shows its own notice when the release
	 * needs a newer PHP or WordPress (from `requires` and `requires_php`).
	 *
	 * @param mixed       $update      Update data from an earlier callback, or false.
	 * @param array|mixed $plugin_data Plugin headers.
	 * @param string      $plugin_file Plugin basename.
	 * @param mixed       $locales     Installed locales (unused).
	 * @return mixed
	 */
	public function filterUpdate( mixed $update, mixed $plugin_data, mixed $plugin_file, mixed $locales = [] ): mixed {
		unset( $plugin_data, $locales );
		if ( $plugin_file !== $this->pluginFile ) {
			return $update; // Another plugin that also updates from github.com.
		}
		$manifest = $this->manifest();
		if ( null === $manifest ) {
			return $update;
		}
		return [
			'slug'         => $this->slug,
			'version'      => $manifest['version'],
			'url'          => 'https://github.com/' . self::REPO,
			'package'      => $manifest['package'],
			'requires'     => $manifest['requires'],
			'requires_php' => $manifest['requires_php'],
			'tested'       => $manifest['tested'],
		];
	}

	/**
	 * `plugins_api`: the "View details" box. Always answers for our slug, even when GitHub is down, so
	 * WordPress.org is never asked (it might know a different plugin under the same name).
	 *
	 * @param false|object|array $res    Result from an earlier callback.
	 * @param string             $action API action.
	 * @param object             $args   Request arguments.
	 * @return false|object|array
	 */
	public function filterPluginsApi( mixed $res, mixed $action, mixed $args ): mixed {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || ( $args->slug ?? null ) !== $this->slug ) {
			return $res;
		}
		$manifest = $this->manifest();
		$repo     = 'https://github.com/' . self::REPO;
		$info     = [
			'name'          => 'Image2WebP',
			'slug'          => $this->slug,
			'version'       => $manifest['version'] ?? $this->version,
			'author'        => '<a href="https://github.com/heyvicente">Vicente</a>',
			'homepage'      => $repo,
			'requires'      => $manifest['requires'] ?? I2W_MIN_WP,
			'requires_php'  => $manifest['requires_php'] ?? I2W_MIN_PHP,
			'tested'        => $manifest['tested'] ?? '',
			'sections'      => [
				'description' => '<p>' . esc_html__( 'Converts your Media Library images to WebP (optionally AVIF) in the background and serves the smaller copies on any page builder. Your original images are never changed.', 'image2webp' ) . '</p>',
				'changelog'   => '<p><a href="' . esc_url( $repo . '/releases' ) . '">' . esc_html__( 'See what changed in each release on GitHub.', 'image2webp' ) . '</a></p>',
			],
		];
		if ( null !== $manifest ) {
			$info['download_link'] = $manifest['package'];
		}
		return (object) $info;
	}

	/**
	 * `upgrader_source_selection`: the release zip unpacks to image2webp/. When this copy lives in a folder
	 * with another name, rename the unpacked folder so the update replaces it and the plugin stays active.
	 * Anything unexpected (an earlier WP_Error, or a package with several root folders, where core passes
	 * the unpack folder itself) is passed through unchanged.
	 *
	 * @param mixed $source        Unpacked folder (with a trailing slash).
	 * @param mixed $remote_source Folder the package was unpacked into.
	 * @param mixed $upgrader      The upgrader (unused).
	 * @param mixed $hook_extra    Upgrade details; `plugin` is the basename being updated.
	 * @return mixed
	 */
	public function fixSourceFolder( mixed $source, mixed $remote_source, mixed $upgrader = null, mixed $hook_extra = [] ): mixed {
		unset( $upgrader );
		if ( ! is_string( $source ) || ! is_string( $remote_source ) || ! is_array( $hook_extra )
			|| ( $hook_extra['plugin'] ?? null ) !== $this->pluginFile ) {
			return $source;
		}
		$from   = untrailingslashit( $source );
		$wanted = trailingslashit( $remote_source ) . $this->slug . '/';
		if ( $from === untrailingslashit( $remote_source ) || $from === untrailingslashit( $wanted ) ) {
			return $source;
		}
		global $wp_filesystem;
		if ( is_object( $wp_filesystem ) && method_exists( $wp_filesystem, 'move' ) ) {
			$moved = (bool) $wp_filesystem->move( $from, untrailingslashit( $wanted ) );
		} else {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- fallback when core has no filesystem set up.
			$moved = @rename( $from, untrailingslashit( $wanted ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		return $moved ? $wanted : $source;
	}

	/**
	 * The validated manifest of the latest release; the last good one while GitHub fails; null when neither.
	 *
	 * @return array{version: string, requires: string, requires_php: string, tested: string, package: string}|null
	 */
	private function manifest(): ?array {
		$cached = get_site_transient( self::CACHE );
		if ( is_array( $cached ) && array_key_exists( 'manifest', $cached ) ) {
			$manifest = is_array( $cached['manifest'] ) ? $cached['manifest'] : null;
		} else {
			$manifest = $this->fetch();
			set_site_transient( self::CACHE, [ 'manifest' => $manifest ], null === $manifest ? self::FAIL_TTL : self::TTL );
			if ( null !== $manifest ) {
				set_site_transient( self::LAST, $manifest );
				if ( ! is_multisite() ) {
					// No expiry would make it autoloaded; it is only read during update checks.
					wp_set_option_autoload( '_site_transient_' . self::LAST, false );
				}
			}
		}
		if ( null !== $manifest ) {
			return $manifest;
		}
		$last = get_site_transient( self::LAST );
		return is_array( $last ) ? self::validate( $last ) : null;
	}

	/** @return array{version: string, requires: string, requires_php: string, tested: string, package: string}|null */
	private function fetch(): ?array {
		$args = [
			'timeout'             => 5,
			'limit_response_size' => 65536,
		];
		try {
			$response = null !== $this->http ? ( $this->http )( self::MANIFEST_URL, $args ) : wp_remote_get( self::MANIFEST_URL, $args );
		} catch ( \Throwable ) {
			return null;
		}
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return is_array( $data ) ? self::validate( $data ) : null;
	}

	/**
	 * Strict check of a downloaded manifest: version strings only, and a package that is exactly this
	 * repository's release zip for that same version.
	 *
	 * @param array<mixed> $data Decoded manifest.
	 * @return array{version: string, requires: string, requires_php: string, tested: string, package: string}|null
	 */
	private static function validate( array $data ): ?array {
		$out = [];
		// "tested" is informational and may be empty; the others must be real version numbers.
		foreach ( [ 'version', 'requires', 'requires_php', 'tested' ] as $key ) {
			$value = $data[ $key ] ?? ( 'tested' === $key ? '' : null );
			if ( ! is_string( $value ) || ( ! ( 'tested' === $key && '' === $value ) && ! preg_match( self::VERSION, $value ) ) ) {
				return null;
			}
			$out[ $key ] = $value;
		}

		$package = $data['package'] ?? null;
		if ( ! is_string( $package ) || ! preg_match( self::PACKAGE, $package, $m ) || $m[1] !== $out['version'] ) {
			return null;
		}
		$out['package'] = $package;
		return $out;
	}
}
