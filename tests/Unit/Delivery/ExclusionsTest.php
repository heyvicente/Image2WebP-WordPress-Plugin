<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Unit\Delivery;

use Image2WebP\Delivery\Exclusions;
use Image2WebP\Delivery\SiblingResolver;
use Image2WebP\Delivery\UrlRewriter;
use PHPUnit\Framework\TestCase;

final class ExclusionsTest extends TestCase {

	private string $dir;
	private const URL = 'https://ex.test/wp-content/uploads/2026/12/a.jpg';

	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/i2w-ex-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->dir . '/2026/12', 0777, true );
		touch( $this->dir . '/2026/12/a.jpg' );
		touch( $this->dir . '/2026/12/a.jpg.webp' );
	}

	protected function tearDown(): void {
		unlink( $this->dir . '/2026/12/a.jpg' );
		unlink( $this->dir . '/2026/12/a.jpg.webp' );
		rmdir( $this->dir . '/2026/12' );
		rmdir( $this->dir . '/2026' );
		rmdir( $this->dir );
	}

	private function pipeline( string $html ): string {
		$base = 'https://ex.test/wp-content/uploads';
		$rw   = new UrlRewriter( new SiblingResolver( $base, $this->dir ), $base );
		$ex   = new Exclusions();
		[ $protected, $saved ] = $ex->protect( $html );
		return $ex->restore( $rw->rewrite( $protected ), $saved );
	}

	/** @dataProvider protectedTags */
	public function test_protected_tags_unchanged( string $tag ): void {
		$html = '<head>' . $tag . '</head><img src="' . self::URL . '">';
		$out  = $this->pipeline( $html );
		$this->assertSame( '<head>' . $tag . '</head><img src="' . self::URL . '.webp">', $out );
	}

	public static function protectedTags(): array {
		$u = self::URL;
		return [
			'og'            => [ '<meta property="og:image" content="' . $u . '">' ],
			'og secure'     => [ '<meta property="og:image:secure_url" content="' . $u . '" />' ],
			'og single'     => [ "<meta property='og:image' content='$u'>" ],
			'og upper'      => [ '<META PROPERTY="OG:IMAGE" CONTENT="' . $u . '">' ],
			'og name'       => [ '<meta name="og:image" content="' . $u . '">' ],
			'tile'          => [ '<meta name="msapplication-TileImage" content="' . $u . '" />' ],
			'twitter'       => [ '<meta name="twitter:image" content="' . $u . '">' ],
			'icon'          => [ '<link rel="icon" href="' . $u . '">' ],
			'shortcut'      => [ '<link rel="shortcut icon" href="' . $u . '">' ],
			'apple'         => [ '<link rel="apple-touch-icon" sizes="180x180" href="' . $u . '">' ],
			'apple pre'     => [ '<link rel="apple-touch-icon-precomposed" href="' . $u . '">' ],
			'href first'    => [ '<link href="' . $u . '" rel=icon>' ],
		];
	}

	public function test_non_icon_link_and_other_meta_are_rewritten(): void {
		$html = '<link rel="preload" as="image" href="' . self::URL . '"><meta name="description" content="x">';
		$this->assertSame( str_replace( 'a.jpg', 'a.jpg.webp', $html ), $this->pipeline( $html ) );
	}

	public function test_skip_attribute_and_class(): void {
		foreach ( [
			'<img data-i2w-skip src="' . self::URL . '">',
			'<img data-i2w-skip="1" src="' . self::URL . '">',
			'<img class="x i2w-skip" src="' . self::URL . '">',
			"<img class='i2w-skip' src='" . self::URL . "'>",
			'<img data-x="a>b" class="i2w-skip" src="' . self::URL . '">',
			'<div class="i2w-skip" style="background:url(' . self::URL . ')"></div>',
		] as $html ) {
			$this->assertSame( $html, $this->pipeline( $html ), $html );
		}
	}

	public function test_lookalike_classes_not_excluded(): void {
		$html = '<img class="no-i2w-skip i2w-skipper" data-no-i2w-skip src="' . self::URL . '">';
		$this->assertStringContainsString( 'a.jpg.webp', $this->pipeline( $html ) );
	}

	public function test_restore_round_trips(): void {
		$ex   = new Exclusions();
		$html = '<meta property="og:image" content="' . self::URL . '"><img class="i2w-skip" src="x"><link rel="icon" href="y"><p>text</p>';
		[ $p, $saved ] = $ex->protect( $html );
		$this->assertStringNotContainsString( 'og:image', $p );
		$this->assertStringStartsWith( '<!--i2w:', $p );
		$this->assertCount( 3, $saved );
		$this->assertSame( $html, $ex->restore( $p, $saved ) );
	}

	public function test_nothing_to_protect(): void {
		$html = '<p>hi</p><img src="a.jpg">';
		$this->assertSame( [ $html, [] ], ( new Exclusions() )->protect( $html ) );
	}

	public function test_literal_placeholder_text_in_html_round_trips(): void {
		$ex   = new Exclusions();
		$html = '<!--i2w:0--><meta property="og:image" content="A"><!--i2w:1--><img data-i2w-skip src="B"><!--i2w:0-->';
		[ $p, $saved ] = $ex->protect( $html );
		$this->assertSame( $html, $ex->restore( $p, $saved ) );
		$this->assertSame( 2, count( $saved ) );
	}

	public function test_saved_content_resembling_placeholder_is_not_reexpanded(): void {
		$ex   = new Exclusions();
		$html = '<meta property="og:image" content="<!--i2w:0-->"><img data-i2w-skip alt="<!--i2w:1-->">';
		[ $p, $saved ] = $ex->protect( $html );
		$this->assertSame( $html, $ex->restore( $p, $saved ) );
	}

	public function test_large_html_is_fast(): void {
		$html  = str_repeat( '<div class="a" data-x="1"><meta name="x"><link rel="stylesheet" href="s.css"><p>text</p></div>', 10000 );
		$start = hrtime( true );
		[ $p, $saved ] = ( new Exclusions() )->protect( $html );
		$ms = ( hrtime( true ) - $start ) / 1e6;
		$this->assertSame( $html, $p );
		$this->assertSame( [], $saved );
		$this->assertLessThan( 250, $ms );
	}

	public function test_unterminated_tags_are_fast(): void {
		$html  = str_repeat( '<meta name="og:image" content="', 2000 ) . str_repeat( 'x', 500000 );
		$start = hrtime( true );
		( new Exclusions() )->protect( $html );
		$ms = ( hrtime( true ) - $start ) / 1e6;
		$this->assertLessThan( 1000, $ms );
	}

	private const WRAP = '<div class="elementor-element elementor-widget-image i2w-skip"><div class="elementor-widget-container"><img src="https://ex.test/wp-content/uploads/2026/12/a.jpg"></div></div>';

	public function test_wrapper_subtree_skipped_but_later_image_swapped(): void {
		$after = '<img src="' . self::URL . '">';
		$this->assertSame( self::WRAP . str_replace( 'a.jpg', 'a.jpg.webp', $after ), $this->pipeline( self::WRAP . $after ) );
	}

	public function test_data_attribute_on_wrapper_covers_children(): void {
		$html = '<section data-i2w-skip><p><img src="' . self::URL . '"></p></section><img src="' . self::URL . '">';
		$this->assertSame( '<section data-i2w-skip><p><img src="' . self::URL . '"></p></section><img src="' . self::URL . '.webp">', $this->pipeline( $html ) );
	}

	public function test_nested_same_name_divs(): void {
		$html = '<div class="i2w-skip"><div><div><img src="' . self::URL . '"></div></div><img src="' . self::URL . '"></div><img src="' . self::URL . '">';
		$out  = $this->pipeline( $html );
		$this->assertSame( 1, substr_count( $out, '.webp' ) );
		$this->assertStringEndsWith( '.jpg.webp">', $out );
	}

	public function test_unclosed_wrapper_falls_back_to_tag_only(): void {
		$html = '<div class="i2w-skip"><img src="' . self::URL . '">';
		$this->assertSame( '<div class="i2w-skip"><img src="' . self::URL . '.webp">', $this->pipeline( $html ) );
	}

	public function test_skipped_subtree_containing_meta_and_other_skips_round_trips(): void {
		$ex   = new Exclusions();
		$html = '<div class="i2w-skip"><link rel="icon" href="x"><span data-i2w-skip><b>t</b></span></div><p class="i2w-skip"/><meta name="og:image" content="c"><i class="i2w-skip">a</i>';
		[ $p, $saved ] = $ex->protect( $html );
		$this->assertStringNotContainsString( 'i2w-skip', $p );
		$this->assertSame( $html, $ex->restore( $p, $saved ) );
	}

	private function wrapped( string $inner ): string {
		return '<div class="i2w-skip">' . $inner . '<img src="' . self::URL . '"></div><img src="' . self::URL . '">';
	}

	/** @dataProvider trickyInner */
	public function test_tricky_content_does_not_unbalance_wrapper( string $inner ): void {
		$out = $this->pipeline( $this->wrapped( $inner ) );
		$this->assertSame( 1, substr_count( $out, '.webp' ), 'only the image after the wrapper is swapped' );
		$this->assertStringEndsWith( '.jpg.webp">', $out );
	}

	public static function trickyInner(): array {
		return [
			'comment'        => [ '<!-- </div> -->' ],
			'comment open'   => [ '<!-- <div> -->' ],
			'attribute'      => [ '<a title="</div>">x</a>' ],
			'attribute open' => [ "<a title='<div>'>x</a>" ],
			'script'         => [ "<script>var h='<div>'</script>" ],
			'script close'   => [ "<script>var h='</div>'</script>" ],
			'style'          => [ '<STYLE>/* </div> */</STYLE>' ],
			'nested div'     => [ '<div><div></div></div>' ],
			'self closed'    => [ '<div/>' ],
		];
	}

	public function test_many_unclosed_skip_wrappers_are_fast_and_round_trip(): void {
		$ex    = new Exclusions();
		$html  = str_repeat( '<div class="i2w-skip"><p>text</p>', 2000 ) . '<img src="x.jpg">';
		$start = hrtime( true );
		[ $p, $saved ] = $ex->protect( $html );
		$ms = ( hrtime( true ) - $start ) / 1e6;
		$this->assertLessThan( 50, $ms );
		$this->assertSame( $html, $ex->restore( $p, $saved ) );

		$html = str_repeat( '<p class="i2w-skip">text', 2000 );
		$start = hrtime( true );
		[ $p, $saved ] = $ex->protect( $html );
		$ms = ( hrtime( true ) - $start ) / 1e6;
		$this->assertLessThan( 50, $ms );
		$this->assertSame( $html, $ex->restore( $p, $saved ) );
	}

	public function test_large_skipped_section_is_still_protected(): void {
		$inner = str_repeat( '<figure><a href="#"><span>x</span></a></figure>', 400 );
		$out   = $this->pipeline( $this->wrapped( $inner ) );
		$this->assertSame( 1, substr_count( $out, '.webp' ), 'a 1,600-tag skipped section keeps its images' );
	}
}
