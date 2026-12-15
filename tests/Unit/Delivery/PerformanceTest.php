<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Unit\Delivery;

use Image2WebP\Delivery\AvifStage;
use Image2WebP\Delivery\Exclusions;
use Image2WebP\Delivery\Pipeline;
use Image2WebP\Delivery\SiblingResolver;
use Image2WebP\Delivery\StylesheetShadow;
use Image2WebP\Delivery\UrlRewriter;
use Image2WebP\Delivery\WebpStage;
use Image2WebP\Sizing\AttachmentLookup;
use Image2WebP\Sizing\SizesStage;
use PHPUnit\Framework\TestCase;

/**
 * @group perf
 */
final class PerformanceTest extends TestCase {

	private const BASE = 'https://ex.test/wp-content/uploads';

	private string $root;

	protected function setUp(): void {
		$this->root = sys_get_temp_dir() . '/i2w-perf-' . bin2hex( random_bytes( 6 ) );
	}

	protected function tearDown(): void {
		if ( ! is_dir( $this->root ) ) {
			return;
		}
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->root, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $f ) {
			$f->isFile() ? unlink( $f->getPathname() ) : rmdir( $f->getPathname() );
		}
		rmdir( $this->root );
	}

	public function test_fifty_image_page_under_5ms_median(): void {
		$this->run_fifty( false );
	}

	public function test_fifty_image_page_with_avif_under_5ms_median(): void {
		$out = $this->run_fifty( true );
		$this->assertGreaterThanOrEqual( 40, substr_count( $out, '<picture style="display:contents"><source type="image/avif"' ), 'Every content image is wrapped.' );
		$this->assertGreaterThanOrEqual( 50, substr_count( $out, 'image-set(' ), 'Inline backgrounds get image-set.' );
	}

	public function test_ten_warm_stylesheet_links_cost_under_1ms(): void {
		$html = (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/pages/fifty-images.html' );
		$base = 'https://ex.test/wp-content';
		$dir  = $this->root . '/wp-content';
		mkdir( $dir . '/uploads/css', 0777, true );
		mkdir( $dir . '/uploads/image2webp/css', 0777, true );
		file_put_contents( $dir . '/uploads/a.jpg', 'x' );
		file_put_contents( $dir . '/uploads/a.jpg.webp', 'x' );
		$links = '';
		for ( $i = 0; $i < 10; $i++ ) {
			$body = 0 === $i % 2 ? '.a{color:red}/*' . $i . '*/' : '.a{background:url(../a.jpg)}/*' . $i . '*/';
			file_put_contents( $dir . '/uploads/css/s' . $i . '.css', $body );
			touch( $dir . '/uploads/css/s' . $i . '.css', time() - 60 );
			$links .= '<link rel="stylesheet" id="s' . $i . '" href="' . $base . '/uploads/css/s' . $i . '.css?ver=1.2" media="all">';
		}
		$html  = str_replace( '</head>', $links . '</head>', $html );
		$make  = fn() => new StylesheetShadow(
			new UrlRewriter( new SiblingResolver( $base . '/uploads', $dir . '/uploads' ), $base . '/uploads' ),
			$base,
			$dir,
			$dir . '/uploads/image2webp/css',
			$base . '/uploads/image2webp/css',
			static fn(): int => 0
		);
		for ( $i = 0; $i < 4; $i++ ) { // Cold: three new stylesheets per request.
			$make()->apply( $html );
		}
		$out = $make()->apply( $html );
		$this->assertSame( 5, substr_count( $out, '/image2webp/css/' ), 'Warm: shadows and markers are all in place.' );

		$medians = array();
		for ( $batch = 0; $batch < 3; $batch++ ) {
			$times = array();
			for ( $i = 0; $i < 50; $i++ ) {
				clearstatcache(); // Cold stat cache, as on every visitor request.
				$t       = hrtime( true );
				$make()->apply( $html );
				$times[] = ( hrtime( true ) - $t ) / 1e6;
			}
			sort( $times );
			$medians[] = ( $times[24] + $times[25] ) / 2;
		}
		$median = min( $medians );
		if ( false !== getenv( 'I2W_PERF_VERBOSE' ) ) {
			fwrite( STDERR, sprintf( "\n[perf] 10 warm stylesheet links in the fifty-images page: median %.3f ms\n", $median ) );
		}
		$this->assertLessThan( 1.0, $median );
	}

	private function run_fifty( bool $avif ): string {
		$html = (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/pages/fifty-images.html' );
		$this->assertGreaterThan( 120000, strlen( $html ), 'The fixture should be a realistic ~150 KB page.' );

		// A converted sibling for every uploads image the page mentions (plain and JSON-escaped forms).
		$plain = str_replace( '\\/', '/', $html );
		preg_match_all( '~' . preg_quote( self::BASE, '~' ) . '/([^\s"\'()?,]+\.(?:jpe?g|png))~i', $plain, $m );
		$files = array_unique( $m[1] );
		$this->assertGreaterThanOrEqual( 50, count( $files ) );
		mkdir( $this->root . '/uploads/2026/12', 0777, true );
		foreach ( $files as $rel ) {
			file_put_contents( $this->root . '/uploads/' . $rel, 'x' );
			file_put_contents( $this->root . '/uploads/' . $rel . '.webp', 'x' );
			if ( $avif ) {
				file_put_contents( $this->root . '/uploads/' . $rel . '.avif', 'x' );
			}
		}

		$none   = new class() extends AttachmentLookup {
			public function idsFor( array $relativePaths ): array {
				return array();
			}
		};
		$filter = static fn( string $url ) => false; // Stands in for apply_filters( 'i2w_skip_url' ): one call per URL.
		$medians = array();
		$out     = '';
		$times   = array();
		for ( $batch = 0; $batch < 3; $batch++ ) {
		$times = array();
		for ( $i = 0; $i < 50; $i++ ) {
			clearstatcache(); // Each visitor request starts with a cold stat cache and a cold memo.
			$t        = hrtime( true );
			$resolver = new SiblingResolver( self::BASE, $this->root . '/uploads' );
			$pipeline = new Pipeline( new Exclusions() );
			// The fixture images are not attachments: the lookup finds nothing (and, in production, is cached).
			$pipeline->add( new SizesStage( self::BASE, $none ), 10 );
			$rewriter = new UrlRewriter( $resolver, self::BASE, static fn( string $url ): bool => (bool) $filter( $url ) );
			if ( $avif ) {
				$pipeline->add( new AvifStage( $resolver, $rewriter ), 20 );
			}
			$pipeline->add( new WebpStage( $rewriter ), 30 );
			$out      = $pipeline->process( $html );
			$times[]  = ( hrtime( true ) - $t ) / 1e6;
		}
		sort( $times );
		$medians[] = ( $times[24] + $times[25] ) / 2;
		}
		// Best of three batches: a noisy host spoils a batch, not the measurement.
		$median = min( $medians );
		if ( false !== getenv( 'I2W_PERF_VERBOSE' ) ) {
			fwrite( STDERR, sprintf( "\n[perf] fifty-images%s median %.2f ms (min %.2f, max %.2f), %d bytes\n", $avif ? ' +AVIF' : '', $median, $times[0], $times[49], strlen( $html ) ) );
		}

		$this->assertGreaterThan( 200, substr_count( $out, '.webp' ), 'The work was really done.' );
		$this->assertStringContainsString( 'content="' . self::BASE . '/2026/12/photo-00.jpg"', $out, 'og:image stays as it was.' );
		$this->assertLessThan( 5.0, $median );
		return $out;
	}
}
