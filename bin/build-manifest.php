<?php
/**
 * Prints the release manifest.json, read from the plugin header so the two can never disagree.
 *
 * Usage: php bin/build-manifest.php [<tag>] > manifest.json
 * With a tag (for example v0.2.0) it fails unless the tag is "v" followed by the plugin version.
 * Runs outside WordPress.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

/**
 * Builds the manifest the GitHub updater reads.
 *
 * @param string      $plugin_file Path to image2webp.php.
 * @param string|null $tag         Release tag to check against the version, if any.
 * @return array{version: string, requires: string, requires_php: string, tested: string, package: string}
 * @throws RuntimeException When the header is incomplete or disagrees with I2W_VERSION or the tag.
 */
function i2w_build_manifest( string $plugin_file, ?string $tag = null ): array {
	$src = file_get_contents( $plugin_file );
	if ( false === $src ) {
		throw new RuntimeException( "Cannot read $plugin_file" );
	}

	$header = static function ( string $name ) use ( $src ): ?string {
		return preg_match( '/^[ \t\/*#@]*' . preg_quote( $name, '/' ) . ':(.*)$/mi', $src, $m ) ? trim( $m[1] ) : null;
	};

	$version      = $header( 'Version' );
	$requires     = $header( 'Requires at least' );
	$requires_php = $header( 'Requires PHP' );
	$tested       = $header( 'Tested up to' ) ?? $requires;
	$constant     = preg_match( "/define\(\s*'I2W_VERSION',\s*'([^']+)'\s*\)/", $src, $m ) ? $m[1] : null;

	foreach ( [ 'Version' => $version, 'Requires at least' => $requires, 'Requires PHP' => $requires_php ] as $name => $value ) {
		if ( null === $value || ! preg_match( '/^\d+(\.\d+){0,3}\z/', $value ) ) {
			throw new RuntimeException( "Missing or invalid \"$name\" in the plugin header." );
		}
	}
	if ( $constant !== $version ) {
		throw new RuntimeException( "The header Version ($version) and I2W_VERSION ($constant) differ." );
	}
	if ( null !== $tag && 'v' . $version !== $tag ) {
		throw new RuntimeException( "The tag $tag does not match the plugin version (expected v$version)." );
	}

	return [
		'version'      => $version,
		'requires'     => $requires,
		'requires_php' => $requires_php,
		'tested'       => (string) $tested,
		'package'      => 'https://github.com/heyvicente/Image2WebP-WordPress-Plugin/releases/download/v' . $version . '/image2webp.zip',
	];
}

if ( PHP_SAPI === 'cli' && isset( $argv[0] ) && realpath( $argv[0] ) === __FILE__ ) {
	try {
		$i2w_manifest = i2w_build_manifest( dirname( __DIR__ ) . '/image2webp.php', $argv[1] ?? null );
	} catch ( RuntimeException $e ) {
		fwrite( STDERR, $e->getMessage() . "\n" );
		exit( 1 );
	}
	echo json_encode( $i2w_manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ), "\n";
}
