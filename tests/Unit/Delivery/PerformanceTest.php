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
use Image2WebP\Sizing\ElementorEagerStage;
use Image2WebP\Sizing\SizesStage;
use PHPUnit\Framework\TestCase;

/**
 * The visitor-side budget (spec: under 5 ms for a 50-image page). The strict checks are in group `perf`, which
 * the default suites leave out (a shared CI host is too noisy to gate on them): run `composer test:perf`.
 * One loose guard against big regressions stays in the gating suite.
 */
final class PerformanceTest extends TestCase {

	private const BASE = 'https://ex.test/wp-content/uploads';

	/** Eager images on the Elementor page: WordPress's default (wp_omit_loading_attr_threshold). */
	private const EAGER = 3;

	/**
	 * Batches of 50 requests per case; a case is judged on its best batch median. Noise on a shared host only
	 * adds time, so the lowest median is still a fair estimate of the cost, and the budget stays the same.
	 */
	private const BATCHES = 5;

	private string $root;

	/** Milliseconds the best batch median must stay under. */
	private float $budget = 5.0;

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

	/**
	 * @group perf
	 */
	public function test_fifty_image_page_under_5ms_median(): void {
		$this->run_fifty( false );
	}

	/**
	 * @group perf
	 */
	public function test_fifty_image_page_with_avif_under_5ms_median(): void {
		$out = $this->run_fifty( true );
		$this->assertGreaterThanOrEqual( 40, substr_count( $out, '<picture style="display:contents"><source type="image/avif"' ), 'Every content image is wrapped.' );
		$this->assertGreaterThanOrEqual( 50, substr_count( $out, 'image-set(' ), 'Inline backgrounds get image-set.' );
	}

	/**
	 * @group perf
	 */
	public function test_fifty_image_elementor_page_under_5ms_median(): void {
		$this->run_elementor( false, true );
	}

	/**
	 * @group perf
	 */
	public function test_fifty_image_elementor_page_with_avif_under_5ms_median(): void {
		// Ten eager images: the most the stage works out on a page (ElementorEagerStage::MAX_EAGER).
		$this->run_elementor( true, true, ElementorEagerStage::MAX_EAGER );
	}

	/**
	 * @group perf
	 */
	public function test_fifty_image_elementor_page_all_eager_with_avif_under_5ms_median(): void {
		// Every image eager (lazy loading turned off): the cap holds the cost at ten images.
		$this->run_elementor( true, true, 50 );
	}

	/**
	 * @group perf
	 */
	public function test_fifty_image_elementor_page_decoding_meta_under_5ms_median(): void {
		$this->run_elementor( false, false );
	}

	/** Gating regression guard: the heaviest common case (Elementor, AVIF, ten eager images), at twice the budget. */
	public function test_fifty_image_elementor_page_with_avif_stays_under_10ms_regression_guard(): void {
		$this->budget = 10.0;
		$this->run_elementor( true, true, ElementorEagerStage::MAX_EAGER );
	}

	/**
	 * The fifty-images page (an Elementor page: 50 sections, 100 columns, 200 widgets) with its first $eager
	 * images eager (three is what WordPress leaves), and a matching `_elementor_data` of 350 elements. $rendered: the stage gets the elements Elementor rendered (the production path); else
	 * it decodes the JSON meta (the fallback).
	 */
	private function run_elementor( bool $avif, bool $rendered, int $eager = self::EAGER ): void {
		$html = (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/pages/fifty-images.html' );
		$html = (string) preg_replace( '~ loading="lazy"~', '', $html, $eager, $lifted );
		$this->assertSame( $eager, $lifted );
		$data = self::elementorData( $html );
		$json = (string) json_encode( $data );
		$this->assertGreaterThan( 100000, strlen( $json ), 'Realistic element data.' );

		$loads = 0;
		$out   = $this->run_fifty(
			$avif,
			$html,
			static function () use ( $json, $data, $rendered, &$loads ): ElementorEagerStage {
				$stage = new ElementorEagerStage(
					static function () use ( $json, &$loads ): string {
						++$loads;
						return $json;
					}
				);
				if ( $rendered ) {
					$stage->remember( $data, 42 ); // Elementor decoded it to render the page.
				}
				return $stage;
			},
			' Elementor ' . $eager . ' eager' . ( $rendered ? '' : ' (decoding meta)' )
		);
		$this->assertSame( ( $avif ? 2 : 1 ) * min( $eager, ElementorEagerStage::MAX_EAGER ), substr_count( $out, 'sizes="(max-width: 767px) 100vw, (max-width: 1024px) 50vw, 570px"' ), 'Every eager image up to the cap got its layout sizes (and its AVIF <source> a copy).' );
		$this->assertSame( $rendered ? 0 : self::BATCHES * 50, $loads, 'At most one load per request.' );
	}

	/**
	 * `_elementor_data` for the fifty-images page, from its data-id and data-element_type attributes.
	 *
	 * @return list<array<string,mixed>>
	 */
	private static function elementorData( string $html ): array {
		preg_match_all( '~data-id="([0-9a-f]+)" data-element_type="(section|column|widget)"(?: data-widget_type="([a-z-]+)\.default")?~', $html, $m, PREG_SET_ORDER );
		$data = array();
		$text = str_repeat( 'Lorem ipsum dolor sit amet, consectetur adipiscing elit, sed do eiusmod tempor incididunt. ', 3 );
		foreach ( $m as $el ) {
			$s = count( $data ) - 1;
			if ( 'section' === $el[2] ) {
				$data[] = array( 'id' => $el[1], 'elType' => 'section', 'settings' => array( 'background_background' => 'classic', 'background_image' => array( 'url' => 'https://ex.test/wp-content/uploads/2026/12/bg.jpg', 'id' => 201, 'size' => '', 'alt' => '', 'source' => 'library' ), 'margin' => array( 'unit' => 'px', 'top' => '0', 'right' => '0', 'bottom' => '0', 'left' => '0', 'isLinked' => true ) ), 'elements' => array(), 'isInner' => false );
			} elseif ( 'column' === $el[2] ) {
				$data[ $s ]['elements'][] = array( 'id' => $el[1], 'elType' => 'column', 'settings' => array( '_column_size' => 50, '_inline_size' => null ), 'elements' => array(), 'isInner' => false );
			} else {
				$c        = count( $data[ $s ]['elements'] ) - 1;
				$settings = 'image' === $el[3]
					? array( 'image' => array( 'url' => 'https://ex.test/wp-content/uploads/2026/12/photo.jpg', 'id' => 101, 'size' => '', 'alt' => '', 'source' => 'library' ), 'image_size' => 'large', 'link_to' => 'file', 'open_lightbox' => 'yes' )
					: array( 'title' => 'Section heading', 'editor' => '<p>' . $text . '</p>', 'typography_typography' => 'custom', 'typography_font_size' => array( 'unit' => 'px', 'size' => 18, 'sizes' => array() ) );
				$data[ $s ]['elements'][ $c ]['elements'][] = array( 'id' => $el[1], 'elType' => 'widget', 'settings' => $settings, 'elements' => array(), 'widgetType' => $el[3] );
			}
		}
		return $data;
	}

	/**
	 * @group perf
	 */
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
		for ( $batch = 0; $batch < self::BATCHES; $batch++ ) {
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

	/** @param \Closure():ElementorEagerStage|null $eager Makes the Elementor stage for each request. */
	private function run_fifty( bool $avif, ?string $html = null, ?\Closure $eager = null, string $label = '' ): string {
		$html ??= (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/pages/fifty-images.html' );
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
		for ( $batch = 0; $batch < self::BATCHES; $batch++ ) {
		$times = array();
		for ( $i = 0; $i < 50; $i++ ) {
			clearstatcache(); // Each visitor request starts with a cold stat cache and a cold memo.
			$t        = hrtime( true );
			$resolver = new SiblingResolver( self::BASE, $this->root . '/uploads' );
			$pipeline = new Pipeline( new Exclusions() );
			// The fixture images are not attachments: the lookup finds nothing (and, in production, is cached).
			$pipeline->add( new SizesStage( self::BASE, $none ), 10 );
			if ( null !== $eager ) {
				$pipeline->add( $eager(), 15 );
			}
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
		// Best of the batches: a noisy host spoils a batch, not the measurement.
		$median = min( $medians );
		if ( false !== getenv( 'I2W_PERF_VERBOSE' ) ) {
			fwrite( STDERR, sprintf( "\n[perf] fifty-images%s%s median %.2f ms (min %.2f, max %.2f), %d bytes\n", $label, $avif ? ' +AVIF' : '', $median, $times[0], $times[49], strlen( $html ) ) );
		}

		$this->assertGreaterThan( 200, substr_count( $out, '.webp' ), 'The work was really done.' );
		$this->assertStringContainsString( 'content="' . self::BASE . '/2026/12/photo-00.jpg"', $out, 'og:image stays as it was.' );
		$this->assertLessThan( $this->budget, $median );
		return $out;
	}
}
