<?php
/**
 * One-click updates from the GitHub releases of this plugin.
 *
 * The plugin header carries `Update URI: https://github.com/...`, so since WordPress 5.8 core never asks
 * WordPress.org about it and instead fires `update_plugins_github.com` during its own update check. This
 * class answers that filter (and `plugins_api`, for the "View details" box) from a small manifest.json
 * attached to the latest release. The manifest is only fetched inside those filters, never on visitor
 * requests, and both successes and failures are cached so GitHub is asked at most every 12 h (1 h after
 * a failure).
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

	/** Hosts a release zip may be downloaded from (github.com redirects to the asset hosts). */
	private const PACKAGE_HOSTS = [ 'github.com', 'objects.githubusercontent.com', 'release-assets.githubusercontent.com' ];

	private const VERSION = '/^\d+(\.\d+){0,3}$/';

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
		$wanted = trailingslashit( $remote_source ) . $this->slug . '/';
		if ( untrailingslashit( $source ) === untrailingslashit( $wanted ) ) {
			return $source;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- same filesystem, inside the upgrade folder.
		return @rename( untrailingslashit( $source ), untrailingslashit( $wanted ) ) ? $wanted : $source; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/**
	 * The validated manifest of the latest release, or null when unavailable.
	 *
	 * @return array{version: string, requires: string, requires_php: string, tested: string, package: string}|null
	 */
	private function manifest(): ?array {
		$cached = get_site_transient( self::CACHE );
		if ( is_array( $cached ) && array_key_exists( 'manifest', $cached ) ) {
			return is_array( $cached['manifest'] ) ? $cached['manifest'] : null;
		}

		$manifest = $this->fetch();
		set_site_transient( self::CACHE, [ 'manifest' => $manifest ], null === $manifest ? self::FAIL_TTL : self::TTL );
		return $manifest;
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
	 * Strict check of a downloaded manifest: version strings only, and a package that is an https URL on
	 * GitHub (for github.com itself, this repository's release downloads).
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
		if ( ! is_string( $package ) || ! self::isGitHubPackage( $package ) ) {
			return null;
		}
		$out['package'] = $package;
		return $out;
	}

	private static function isGitHubPackage( string $url ): bool {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] ) ) {
			return false;
		}
		$host = strtolower( (string) ( $parts['host'] ?? '' ) );
		if ( ! in_array( $host, self::PACKAGE_HOSTS, true ) ) {
			return false;
		}
		if ( 'github.com' === $host ) {
			return str_starts_with( strtolower( (string) ( $parts['path'] ?? '' ) ), strtolower( '/' . self::REPO . '/releases/download/' ) );
		}
		return true;
	}
}
