<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Unit\Sizing;

use Image2WebP\Delivery\Exclusions;
use Image2WebP\Delivery\Pipeline;
use Image2WebP\Sizing\ElementorEagerStage;
use PHPUnit\Framework\TestCase;

final class ElementorEagerStageTest extends TestCase {

	private const IMG1 = '(max-width: 767px) 100vw, (max-width: 1024px) 34vw, 380px';

	private string $json;

	/** @var list<int> Post ids the stage asked for. */
	private array $loads = array();

	protected function setUp(): void {
		$this->json = (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/elementor/sections.json' );
	}

	private function stage( ?\Closure $devices = null ): ElementorEagerStage {
		return new ElementorEagerStage(
			function ( int $id ): ?string {
				$this->loads[] = $id;
				return 7 === $id ? $this->json : null;
			},
			$devices
		);
	}

	private static function widget( string $id, string $img, string $type = 'image' ): string {
		return '<div class="elementor-element elementor-element-' . $id . ' elementor-widget elementor-widget-' . $type . '" data-id="' . $id . '" data-element_type="widget" data-widget_type="' . $type . '.default">'
			. '<div class="elementor-widget-container"><a href="#">' . $img . '</a></div></div>';
	}

	private static function page( string $body, int $post = 7 ): string {
		return '<html><body><div data-elementor-type="wp-page" data-elementor-id="' . $post . '" class="elementor elementor-' . $post . '">'
			. '<section class="elementor-section" data-id="s1" data-element_type="section"><div class="elementor-container">'
			. '<div class="elementor-column" data-id="c1" data-element_type="column"><div class="elementor-widget-wrap">'
			. $body . '</div></div></div></section></div></body></html>';
	}

	private const EAGER = '<img width="1024" height="683" src="a.jpg" srcset="a-300.jpg 300w, a.jpg 1024w" sizes="(max-width: 1024px) 100vw, 1024px" fetchpriority="high">';

	public function test_eager_widget_img_gets_layout_sizes(): void {
		$out = $this->stage()->apply( self::page( self::widget( 'img1', self::EAGER ) ) );
		$this->assertStringContainsString( 'sizes="' . self::IMG1 . '" fetchpriority="high">', $out );
	}

	public function test_missing_sizes_is_added(): void {
		$img = '<img width="1024" src="a.jpg" srcset="a-300.jpg 300w, a.jpg 1024w">';
		$out = $this->stage()->apply( self::page( self::widget( 'img1', $img ) ) );
		$this->assertStringContainsString( 'srcset="a-300.jpg 300w, a.jpg 1024w" sizes="' . self::IMG1 . '">', $out );
	}

	public function test_lazy_img_untouched(): void {
		foreach ( array( 'loading="lazy"', "loading='LAZY'", 'data-lazy-src="a.jpg"' ) as $lazy ) {
			$html = self::page( self::widget( 'img1', str_replace( '<img ', '<img ' . $lazy . ' ', self::EAGER ) ) );
			$this->assertSame( $html, $this->stage()->apply( $html ), $lazy );
		}
	}

	public function test_unknown_layout_keeps_wp_sizes(): void {
		foreach ( array( 'img11', 'nope' ) as $id ) {
			$html = self::page( self::widget( $id, self::EAGER ) );
			$this->assertSame( $html, $this->stage()->apply( $html ), $id );
		}
	}

	public function test_img_after_the_widget_closed_untouched(): void {
		$html = self::page( self::widget( 'img1', '<img src="b.jpg">' ) . '<div class="theme">' . self::EAGER . '</div>' );
		$this->assertSame( $html, $this->stage()->apply( $html ) );
	}

	public function test_img_without_srcset_or_outside_elementor_untouched(): void {
		$html = self::page( self::widget( 'img1', '<img width="1024" src="a.jpg" sizes="100vw">' ) );
		$this->assertSame( $html, $this->stage()->apply( $html ) );
		$html = '<html><body><div data-id="img1" data-element_type="widget">' . self::EAGER . '</div></body></html>';
		$this->assertSame( $html, $this->stage()->apply( $html ) );
		$this->assertSame( array(), $this->loads, 'No data-elementor-id: nothing is loaded.' );
	}

	public function test_masked_regions_and_picture_untouched(): void {
		foreach ( array( '<noscript>' . self::EAGER . '</noscript>', '<picture><source srcset="a.avif">' . self::EAGER . '</picture>', '<!--' . self::EAGER . '-->' ) as $inner ) {
			$html = self::page( self::widget( 'img1', $inner ) );
			$this->assertSame( $html, $this->stage()->apply( $html ), $inner );
		}
	}

	public function test_excluded_img_untouched(): void {
		$pipeline = new Pipeline( new Exclusions() );
		$pipeline->add( $this->stage(), 15 );
		$skip = str_replace( '<img ', '<img class="i2w-skip" ', self::EAGER );
		$html = self::page( self::widget( 'img1', $skip ) . self::widget( 'img2', self::EAGER ) );
		$out  = $pipeline->process( $html );
		$this->assertStringContainsString( $skip, $out );
		$this->assertStringContainsString( 'sizes="(max-width: 767px) 100vw, (max-width: 1024px) 25vw, 285px"', $out );
	}

	public function test_post_data_loaded_and_decoded_once(): void {
		$stage = $this->stage();
		$body  = '';
		for ( $i = 0; $i < 8; $i++ ) {
			$body .= self::widget( 0 === $i % 2 ? 'img1' : 'img2', self::EAGER );
		}
		$out = $stage->apply( self::page( $body ) . self::page( self::widget( 'img1', self::EAGER ), 8 ) );
		$this->assertSame( 4, substr_count( $out, self::IMG1 ) );
		$this->assertSame( array( 7, 8 ), $this->loads );
	}

	public function test_lazy_page_loads_nothing(): void {
		$html = self::page( self::widget( 'img1', str_replace( '<img ', '<img loading="lazy" ', self::EAGER ) ) );
		$this->stage()->apply( $html );
		$this->assertSame( array(), $this->loads );
	}

	public function test_devices_from_elementor_settings(): void {
		$stage = $this->stage( static fn(): array => array( 1300, 1100, 700 ) );
		$out   = $stage->apply( self::page( self::widget( 'img1', self::EAGER ) ) );
		$this->assertStringContainsString( 'sizes="(max-width: 700px) 100vw, (max-width: 1100px) 34vw, 434px"', $out );
	}

	public function test_unknown_site_widths_change_nothing(): void {
		$html = self::page( self::widget( 'img1', self::EAGER ) );
		$this->assertSame( $html, $this->stage( static fn(): ?array => null )->apply( $html ) );
	}

	public function test_masked_and_plain_runs_agree(): void {
		$html     = self::page( '<script>var t = \'<img srcset="x 1w">\';</script>' . self::widget( 'img1', self::EAGER ) );
		$pipeline = new Pipeline( new Exclusions() );
		$pipeline->add( $this->stage(), 15 );
		$this->assertSame( $this->stage()->apply( $html ), $pipeline->process( $html ) );
		$this->assertStringContainsString( self::IMG1, $pipeline->process( $html ) );
	}

	public function test_capped_by_img_width(): void {
		$img = str_replace( 'width="1024"', 'width="300"', self::EAGER );
		$out = $this->stage()->apply( self::page( self::widget( 'img1', $img ) ) );
		$this->assertStringContainsString( 'sizes="(max-width: 300px) 100vw, (max-width: 767px) 300px, (max-width: 882px) 34vw, 300px"', $out );
	}

	public function test_at_most_ten_eager_images_per_page(): void {
		$lazy = str_replace( '<img ', '<img loading="lazy" ', self::EAGER );
		$body = str_repeat( self::widget( 'img1', $lazy ), 5 ) . str_repeat( self::widget( 'img1', self::EAGER ), 12 );
		$out  = $this->stage()->apply( self::page( $body ) );
		$this->assertSame( ElementorEagerStage::MAX_EAGER, substr_count( $out, 'sizes="' . self::IMG1 . '"' ), 'Lazy images do not count.' );
		$this->assertSame( 5 + 2, substr_count( $out, 'sizes="(max-width: 1024px) 100vw, 1024px" fetchpriority' ), 'The lazy five and the last two keep WordPress sizes.' );
		$this->assertStringEndsWith( str_repeat( self::widget( 'img1', self::EAGER ), 2 ) . '</div></div></div></section></div></body></html>', $out );
	}

	public function test_unknown_layouts_do_not_use_up_the_cap(): void {
		// A header of unknown-layout logos (img11, or ids not in the data) before the hero.
		$logos = str_repeat( self::widget( 'img11', self::EAGER ), 6 ) . str_repeat( self::widget( 'nope', self::EAGER ), 6 );
		$out   = $this->stage()->apply( self::page( $logos . self::widget( 'img1', self::EAGER ) ) );
		$this->assertSame( 1, substr_count( $out, 'sizes="' . self::IMG1 . '"' ), 'The hero still gets its sizes.' );
	}

	public function test_candidates_read_are_bounded(): void {
		$unknown = str_repeat( self::widget( 'nope', self::EAGER ), ElementorEagerStage::MAX_CANDIDATES );
		$html    = self::page( $unknown . self::widget( 'img1', self::EAGER ) );
		$this->assertSame( $html, $this->stage()->apply( $html ), 'An image past the first MAX_CANDIDATES eager ones is not read.' );
		$html = self::page( str_repeat( self::widget( 'nope', self::EAGER ), ElementorEagerStage::MAX_CANDIDATES - 1 ) . self::widget( 'img1', self::EAGER ) );
		$this->assertStringContainsString( self::IMG1, $this->stage()->apply( $html ) );
	}

	public function test_look_ahead_stops_at_the_next_widget(): void {
		// Thousands of image widgets with no <img>: each look-ahead ends at the next widget, so the page is read once.
		$empty = str_repeat( self::widget( 'img1', '' ), 5000 );
		$html  = self::page( $empty . self::widget( 'img1', self::EAGER ) );
		$start = hrtime( true );
		$out   = $this->stage()->apply( $html );
		$ms    = ( hrtime( true ) - $start ) / 1e6;
		$this->assertStringContainsString( 'sizes="' . self::IMG1 . '"', $out );
		$this->assertLessThan( 250, $ms, 'An unbounded look-ahead takes seconds here.' );
	}

	public function test_never_throws(): void {
		$stage = new ElementorEagerStage( static function (): never {
			throw new \RuntimeException( 'boom' );
		} );
		$html = self::page( self::widget( 'img1', self::EAGER ) );
		$this->assertSame( $html, $stage->apply( $html ) );
		$bad = new ElementorEagerStage( static fn(): string => '{not json' );
		$this->assertSame( $html, $bad->apply( $html ) );
	}

	public function test_unchanged_when_sizes_already_right(): void {
		$img  = str_replace( 'sizes="(max-width: 1024px) 100vw, 1024px"', 'sizes="' . self::IMG1 . '"', self::EAGER );
		$html = self::page( self::widget( 'img1', $img ) );
		$this->assertSame( $html, $this->stage()->apply( $html ) );
	}
}
