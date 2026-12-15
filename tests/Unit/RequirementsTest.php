<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Unit;

use Image2WebP\Requirements;
use PHPUnit\Framework\TestCase;

final class RequirementsTest extends TestCase {
	public function test_ok_when_everything_meets_minimums(): void {
		$this->assertSame( [], Requirements::problems( '8.5.12', '7.2', true ) );
	}

	public function test_reports_old_php(): void {
		$p = Requirements::problems( '8.4.27', '7.2', true );
		$this->assertCount( 1, $p );
		$this->assertStringContainsString( '8.5.12', $p[0] );
	}

	public function test_reports_old_wordpress(): void {
		$this->assertStringContainsString( '7.2', Requirements::problems( '8.5.12', '7.1.3', true )[0] );
	}

	public function test_reports_missing_webp_encoder(): void {
		$this->assertStringContainsString( 'WebP', Requirements::problems( '8.5.12', '7.2', false )[0] );
	}

	public function test_bootstrap_file_parses_on_old_php(): void {
		// The gate must be reachable on old PHP: no PHP 8 syntax in image2webp.php.
		$src = file_get_contents( dirname( __DIR__, 2 ) . '/image2webp.php' );
		$this->assertDoesNotMatchRegularExpression( '/\b(enum|readonly|match)\b|\?->|#\[|fn\s*\(/', $src );
	}

	public function test_uninstall_file_parses_on_old_php_and_bails_before_src(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/uninstall.php' );
		$this->assertDoesNotMatchRegularExpression( '/\b(enum|readonly|match)\b|\?->|#\[|fn\s*\(|::class\b|\[\s*\]|\?\?/', $src );
		$gate    = strpos( $src, "version_compare( PHP_VERSION, '8.5.12', '<' )" );
		$require = strpos( $src, "require_once __DIR__ . '/src/autoload.php'" );
		$this->assertNotFalse( $gate );
		$this->assertNotFalse( $require );
		$this->assertLessThan( $require, $gate, 'The PHP check comes before src/ is loaded.' );
	}
}
