<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** The release manifest comes from the plugin header, so the two can never disagree. */
final class BuildManifestTest extends TestCase {

	private static string $root;

	public static function setUpBeforeClass(): void {
		self::$root = dirname( __DIR__, 2 );
		require_once self::$root . '/bin/build-manifest.php';
	}

	public function test_manifest_from_header(): void {
		$src = (string) file_get_contents( self::$root . '/image2webp.php' );
		preg_match( "/define\( 'I2W_VERSION', '([^']+)' \)/", $src, $m );

		$manifest = i2w_build_manifest( self::$root . '/image2webp.php' );

		$this->assertSame( $m[1], $manifest['version'] );
		$this->assertSame( '7.2', $manifest['requires'] );
		$this->assertSame( '8.5.12', $manifest['requires_php'] );
		$this->assertMatchesRegularExpression( '/^\d+\.\d+/', $manifest['tested'] );
		$this->assertSame(
			'https://github.com/heyvicente/Image2WebP-WordPress-Plugin/releases/download/v' . $m[1] . '/image2webp.zip',
			$manifest['package']
		);
		$this->assertSame( [ 'version', 'requires', 'requires_php', 'tested', 'package' ], array_keys( $manifest ) );
	}

	public function test_tag_must_match_version(): void {
		$version = i2w_build_manifest( self::$root . '/image2webp.php' )['version'];
		$this->assertSame( $version, i2w_build_manifest( self::$root . '/image2webp.php', 'v' . $version )['version'] );

		$this->expectException( \RuntimeException::class );
		i2w_build_manifest( self::$root . '/image2webp.php', 'v' . $version . '.9' );
	}

	public function test_header_version_must_match_constant(): void {
		$file = tempnam( sys_get_temp_dir(), 'i2w' );
		file_put_contents(
			$file,
			"<?php\n/**\n * Version: 0.3.0\n * Requires at least: 7.2\n * Requires PHP: 8.5.12\n */\ndefine( 'I2W_VERSION', '0.2.0' );\n"
		);
		try {
			$this->expectException( \RuntimeException::class );
			i2w_build_manifest( $file );
		} finally {
			unlink( $file );
		}
	}
}
