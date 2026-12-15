<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Unit\Delivery;

use Image2WebP\Delivery\AvifStage;
use Image2WebP\Delivery\Exclusions;
use Image2WebP\Delivery\Pipeline;
use Image2WebP\Delivery\SiblingResolver;
use Image2WebP\Delivery\UrlRewriter;
use Image2WebP\Delivery\WebpStage;
use PHPUnit\Framework\TestCase;

final class AvifStageTest extends TestCase {

	private const BASE = 'https://ex.test/wp-content/uploads';

	private string $root;
	private string $dir;

	protected function setUp(): void {
		$this->root = sys_get_temp_dir() . '/i2w-avif-' . bin2hex( random_bytes( 6 ) );
		$this->dir  = $this->root . '/uploads';
		mkdir( $this->dir . '/2026/12', 0777, true );
		$files = array(
			'a.jpg', 'a.jpg.avif', 'a.jpg.webp',
			'a-300x200.jpg', 'a-300x200.jpg.avif', 'a-300x200.jpg.webp',
			'b.png', 'b.png.webp', // No AVIF.
			'c.jpg', 'c.jpg.avif', // AVIF but no WebP.
			'c-150x150.jpg', // Neither.
			'd.png', 'd.png.avif', 'd.png.webp',
			'my photo.jpg', 'my photo.jpg.avif',
		);
		foreach ( $files as $f ) {
			file_put_contents( $this->dir . '/2026/12/' . $f, 'x' );
		}
	}

	protected function tearDown(): void {
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->root, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $f ) {
			$f->isFile() ? unlink( $f->getPathname() ) : rmdir( $f->getPathname() );
		}
		rmdir( $this->root );
	}

	private function u( string $file ): string {
		return self::BASE . '/2026/12/' . $file;
	}

	private function parts( ?\Closure $skip = null ): array {
		$resolver = new SiblingResolver( self::BASE, $this->dir );
		return array( $resolver, new UrlRewriter( $resolver, self::BASE, $skip ) );
	}

	private function stage( ?\Closure $skip = null ): AvifStage {
		return new AvifStage( ...$this->parts( $skip ) );
	}

	private function full( string $html ): string {
		list( $resolver, $rewriter ) = $this->parts();
		$p = new Pipeline( new Exclusions() );
		$p->add( new AvifStage( $resolver, $rewriter ), 20 );
		$p->add( new WebpStage( $rewriter ), 30 );
		$out = $p->process( $html );
		$this->assertNull( $p->lastError() );
		return $out;
	}

	// ---------- <img> ----------

	public function test_wraps_img_in_picture_with_avif_source(): void {
		$img = '<img src="' . $this->u( 'a.jpg' ) . '" srcset="' . $this->u( 'a.jpg' ) . ' 800w, ' . $this->u( 'a-300x200.jpg' ) . ' 300w" sizes="(max-width: 800px) 100vw, 800px" alt="x">';
		$out = $this->stage()->apply( $img );
		$this->assertSame(
			'<picture style="display:contents"><source type="image/avif" srcset="' . $this->u( 'a.jpg.avif' ) . ' 800w, ' . $this->u( 'a-300x200.jpg.avif' ) . ' 300w" sizes="(max-width: 800px) 100vw, 800px">' . $img . '</picture>',
			$out
		);
	}

	public function test_no_avif_sibling_no_picture(): void {
		$html = '<p><img src="' . $this->u( 'b.png' ) . '" alt=""></p>';
		$this->assertSame( $html, $this->stage()->apply( $html ) );
	}

	public function test_existing_picture_left_alone(): void {
		$html = '<picture style="display:contents"><source srcset="x.webp"><img src="' . $this->u( 'a.jpg' ) . '"></picture>';
		$this->assertSame( $html, $this->stage()->apply( $html ) );
	}

	public function test_partial_srcset_keeps_every_candidate_with_originals_where_no_avif(): void {
		$img = '<img src="' . $this->u( 'a.jpg' ) . '" srcset="' . $this->u( 'a.jpg' ) . ' 800w, ' . $this->u( 'c-150x150.jpg' ) . ' 150w, ' . $this->u( 'a-300x200.jpg' ) . ' 300w" sizes="100vw">';
		$out = $this->stage()->apply( $img );
		$this->assertStringStartsWith( '<picture style="display:contents"><source type="image/avif" srcset="' . $this->u( 'a.jpg.avif' ) . ' 800w, ' . $this->u( 'c-150x150.jpg' ) . ' 150w, ' . $this->u( 'a-300x200.jpg.avif' ) . ' 300w" sizes="100vw"><img ', $out );
	}

	public function test_src_only_uses_the_src_avif_without_sizes(): void {
		$out = $this->stage()->apply( '<img src="' . $this->u( 'a.jpg' ) . '" sizes="100vw">' );
		$this->assertStringStartsWith( '<picture style="display:contents"><source type="image/avif" srcset="' . $this->u( 'a.jpg.avif' ) . '"><img ', $out );
	}

	public function test_srcset_entry_has_avif_but_src_does_not_keeps_all(): void {
		$out = $this->stage()->apply( '<img src="' . $this->u( 'c-150x150.jpg' ) . '" srcset="' . $this->u( 'c-150x150.jpg' ) . ' 150w, ' . $this->u( 'a.jpg' ) . ' 800w">' );
		$this->assertStringStartsWith( '<picture style="display:contents"><source type="image/avif" srcset="' . $this->u( 'c-150x150.jpg' ) . ' 150w, ' . $this->u( 'a.jpg.avif' ) . ' 800w"><img ', $out );
	}

	public function test_src_with_avif_but_srcset_without_any_is_not_wrapped(): void {
		$html = '<img src="' . $this->u( 'a.jpg' ) . '" srcset="' . $this->u( 'c-150x150.jpg' ) . ' 150w, ' . $this->u( 'b.png' ) . ' 200w">';
		$this->assertSame( $html, $this->stage()->apply( $html ) );
	}

	public function test_srcset_without_any_avif_and_src_without_avif_is_left_alone(): void {
		$html = '<img src="' . $this->u( 'b.png' ) . '" srcset="' . $this->u( 'c-150x150.jpg' ) . ' 150w, ' . $this->u( 'b.png' ) . ' 200w">';
		$this->assertSame( $html, $this->stage()->apply( $html ) );
	}

	public function test_pipeline_swaps_candidates_without_avif_to_webp_in_the_source(): void {
		// c.jpg has AVIF but no WebP; a-300x200 has both; b.png has WebP only.
		$out = $this->full( '<img src="' . $this->u( 'a.jpg' ) . '" srcset="' . $this->u( 'a.jpg' ) . ' 800w, ' . $this->u( 'b.png' ) . ' 300w">' );
		$this->assertStringContainsString( '<source type="image/avif" srcset="' . $this->u( 'a.jpg.avif' ) . ' 800w, ' . $this->u( 'b.png.webp' ) . ' 300w">', $out );
	}

	public function test_non_lazy_data_src_such_as_woocommerce_gallery_is_not_wrapped(): void {
		$html = '<img width="600" height="600" src="' . $this->u( 'a.jpg' ) . '" class="wp-post-image" data-src="' . $this->u( 'a.jpg' ) . '" data-large_image="' . $this->u( 'a.jpg' ) . '" srcset="' . $this->u( 'a.jpg' ) . ' 800w" sizes="100vw">';
		$this->assertSame( $html, $this->stage()->apply( $html ) );
	}

	public function test_single_quoted_unquoted_and_uppercase(): void {
		$sq = "<img src='" . $this->u( 'a.jpg' ) . "' srcset='" . $this->u( 'a.jpg' ) . " 800w' sizes='100vw'>";
		$this->assertStringStartsWith( "<picture style=\"display:contents\"><source type=\"image/avif\" srcset='" . $this->u( 'a.jpg.avif' ) . " 800w' sizes='100vw'><img ", $this->stage()->apply( $sq ) );

		$uq  = '<img src=' . $this->u( 'a.jpg' ) . ' alt=x>';
		$out = $this->stage()->apply( $uq );
		$this->assertSame( '<picture style="display:contents"><source type="image/avif" srcset="' . $this->u( 'a.jpg.avif' ) . '">' . $uq . '</picture>', $out );

		$up = '<IMG SRC="' . $this->u( 'a.jpg' ) . '" ALT="">';
		$this->assertSame( '<picture style="display:contents"><source type="image/avif" srcset="' . $this->u( 'a.jpg.avif' ) . '">' . $up . '</picture>', $this->stage()->apply( $up ) );
	}

	public function test_original_escaping_in_urls_is_kept(): void {
		$img = '<img src="' . $this->u( 'a.jpg' ) . '?ver=1&amp;x=2" alt="a &quot;q&quot; &amp; b">';
		$out = $this->stage()->apply( $img );
		$this->assertSame( '<picture style="display:contents"><source type="image/avif" srcset="' . $this->u( 'a.jpg.avif' ) . '?ver=1&amp;x=2">' . $img . '</picture>', $out );
		$sp = '<img src="' . str_replace( ' ', '%20', $this->u( 'my photo.jpg' ) ) . '">';
		$this->assertStringContainsString( 'my%20photo.jpg.avif', $this->stage()->apply( $sp ) );
	}

	public function test_gt_inside_attribute_value_does_not_end_the_tag(): void {
		$img = '<img alt="a > b" src="' . $this->u( 'a.jpg' ) . '">';
		$this->assertSame( '<picture style="display:contents"><source type="image/avif" srcset="' . $this->u( 'a.jpg.avif' ) . '">' . $img . '</picture>', $this->stage()->apply( $img ) );
	}

	public function test_lazy_load_images_stay_unwrapped(): void {
		foreach ( array(
			'<img data-src="' . $this->u( 'a.jpg' ) . '" src="data:image/gif;base64,R0lGOD">',
			'<img data-srcset="' . $this->u( 'a.jpg' ) . ' 800w" class="lazyload">',
			'<img src="' . $this->u( 'a.jpg' ) . '" data-lazy-src="' . $this->u( 'a.jpg' ) . '">',
			'<img src="' . $this->u( 'a.jpg' ) . '" data-original="' . $this->u( 'a.jpg' ) . '">',
			'<img src="' . $this->u( 'a.jpg' ) . '" srcset="' . $this->u( 'a.jpg' ) . ' 800w" data-srcset="' . $this->u( 'a.jpg' ) . ' 800w">',
		) as $html ) {
			$this->assertSame( $html, $this->stage()->apply( $html ), $html );
		}
		$this->assertStringContainsString( '<picture style="display:contents">', $this->stage()->apply( '<img src="' . $this->u( 'a.jpg' ) . '" data-id="5" loading="lazy">' ) );
	}

	public function test_several_images_each_handled(): void {
		$html = '<img src="' . $this->u( 'a.jpg' ) . '"><img src="' . $this->u( 'b.png' ) . '"><img src="' . $this->u( 'd.png' ) . '">';
		$out  = $this->stage()->apply( $html );
		$this->assertSame( 2, substr_count( $out, '<picture style="display:contents">' ) );
		$this->assertSame( 2, substr_count( $out, '</picture>' ) );
	}

	// ---------- regions left alone ----------

	/** @dataProvider quietRegions */
	public function test_images_in_these_regions_are_left_alone( string $open, string $close ): void {
		$html = '<body>' . $open . '<img src="' . $this->u( 'a.jpg' ) . '" style="background-image:url(' . $this->u( 'a.jpg' ) . ')">' . $close . '</body>';
		$this->assertSame( $html, $this->stage()->apply( $html ) );
	}

	public static function quietRegions(): array {
		return array(
			'picture'       => array( '<picture style="display:contents">', '</picture>' ),
			'noscript'      => array( '<noscript>', '</noscript>' ),
			'svg'           => array( '<svg viewBox="0 0 1 1"><foreignObject>', '</foreignObject></svg>' ),
			'template'      => array( '<template id="t">', '</template>' ),
			'script'        => array( '<script type="text/html">', '</script>' ),
			'style'         => array( '<style>', '</style>' ),
			'textarea'      => array( '<textarea>', '</textarea>' ),
			'comment'       => array( '<!-- ', ' -->' ),
			'uppercase'     => array( '<NOSCRIPT>', '</NOSCRIPT>' ),
			'nested svg'    => array( '<svg><svg></svg>', '</svg>' ),
			'nested tmpl'   => array( '<template><template></template>', '</template>' ),
		);
	}

	public function test_script_text_with_img_is_untouched_and_later_images_still_work(): void {
		$script = '<script>var h = "<img src=\"' . $this->u( 'a.jpg' ) . '\">"; if (a < b) { x = \'</scr\' + \'ipt>\'; }</script>';
		$out    = $this->stage()->apply( $script . '<img src="' . $this->u( 'a.jpg' ) . '">' );
		$this->assertStringStartsWith( $script . '<picture style="display:contents">', $out );
		$this->assertSame( 1, substr_count( $out, '<picture style="display:contents">' ) );
	}

	public function test_svg_closed_then_image_after_it_is_wrapped(): void {
		$out = $this->stage()->apply( '<svg><g/></svg><img src="' . $this->u( 'a.jpg' ) . '">' );
		$this->assertStringStartsWith( '<svg><g/></svg><picture style="display:contents">', $out );
	}

	public function test_unclosed_noscript_masks_the_rest_of_the_page(): void {
		$html = '<noscript><img src="' . $this->u( 'a.jpg' ) . '">';
		$this->assertSame( $html, $this->stage()->apply( $html ) );
	}

	public function test_img_text_inside_another_tags_attribute_is_untouched(): void {
		$html = '<div data-tip=\'<img src="' . $this->u( 'a.jpg' ) . '">\' title="<img src=' . $this->u( 'a.jpg' ) . '>"></div>';
		$this->assertSame( $html, $this->stage()->apply( $html ) );
	}

	public function test_skip_filter_is_honoured(): void {
		$html = '<img src="' . $this->u( 'a.jpg' ) . '" style="background-image:url(' . $this->u( 'a.jpg' ) . ')">';
		$this->assertSame( $html, $this->stage( static fn( string $u ): bool => true )->apply( $html ) );
	}

	public function test_skip_marked_subtree_not_wrapped_through_the_pipeline(): void {
		$html = '<div data-i2w-skip><img src="' . $this->u( 'a.jpg' ) . '"></div><img src="' . $this->u( 'a.jpg' ) . '">';
		$out  = $this->full( $html );
		$this->assertStringStartsWith( '<div data-i2w-skip><img src="' . $this->u( 'a.jpg' ) . '"></div><picture style="display:contents">', $out );
		$this->assertSame( 1, substr_count( $out, '<picture style="display:contents">' ) );
	}

	// ---------- inline backgrounds ----------

	public function test_inline_background_gets_image_set(): void {
		$out = $this->full( '<div style="background-image:url(' . $this->u( 'a.jpg' ) . ')">' );
		$this->assertSame(
			'<div style="background-image:url(' . $this->u( 'a.jpg.webp' ) . ');background-image:image-set(url(\'' . $this->u( 'a.jpg.avif' ) . '\') type(\'image/avif\'), url(\'' . $this->u( 'a.jpg.webp' ) . '\') type(\'image/webp\'))">',
			$out
		);
	}

	public function test_background_without_webp_falls_back_to_the_original_type(): void {
		$out = $this->stage()->apply( '<div style="background-image:url(' . $this->u( 'c.jpg' ) . ')">' );
		$this->assertStringContainsString( ';background-image:image-set(url(\'' . $this->u( 'c.jpg.avif' ) . '\') type(\'image/avif\'), url(\'' . $this->u( 'c.jpg' ) . '\') type(\'image/jpeg\'))"', $out );
	}

	public function test_background_without_avif_is_unchanged(): void {
		$html = '<div style="background-image:url(' . $this->u( 'b.png' ) . ');color:red">';
		$this->assertSame( $html, $this->stage()->apply( $html ) );
	}

	public function test_quoting_variants_of_url(): void {
		$u = $this->u( 'a.jpg' );
		foreach ( array( "url('$u')", "url(\"$u\")", "url( $u )", "url(&quot;$u&quot;)", "url(&#039;$u&#039;)", "URL($u)" ) as $url ) {
			$attr = str_contains( $url, '"' ) ? "'" : '"';
			$html = '<div style=' . $attr . 'background-image:' . $url . $attr . '>';
			$out  = $this->stage()->apply( $html );
			$this->assertStringContainsString( 'image-set(', $out, $html );
			$this->assertStringContainsString( $u . '.avif', $out, $html );
			$this->assertStringStartsWith( '<div style=' . $attr . 'background-image:' . $url . ';background-image:image-set(', $out, 'The original comes first: ' . $html );
			// The attribute must still be one well-formed attribute.
			$this->assertSame( 1, preg_match( '~^<div style=(["\'])((?:(?!\1).)*)\1>$~', $out ), $out );
		}
	}

	public function test_double_quoted_attribute_never_contains_a_raw_double_quote_in_new_part(): void {
		$out = $this->stage()->apply( '<div style="background-image:url(' . $this->u( 'a.jpg' ) . ')">' );
		$this->assertSame( 1, preg_match( '~^<div style="[^"]*">$~', $out ), $out );
	}

	public function test_single_quoted_and_unquoted_style_attributes(): void {
		$sq  = $this->stage()->apply( "<div style='background-image:url(" . $this->u( 'a.jpg' ) . ")'>" );
		$this->assertSame( 1, preg_match( '~^<div style=\'[^\']*image-set\(url\("[^"]+\.avif"\) type\("image/avif"\), url\("[^"]+"\) type\("image/webp"\)\)\'>$~', $sq ), $sq );
		$uq = $this->stage()->apply( '<div style=background-image:url(' . $this->u( 'a.jpg' ) . ') class=x>' );
		$this->assertSame( 1, preg_match( '~^<div style="background-image:url\([^)]+\);background-image:image-set\([^"]+\)" class=x>$~', $uq ), $uq );
	}

	public function test_multiple_backgrounds_and_gradients(): void {
		$a   = $this->u( 'a.jpg' );
		$b   = $this->u( 'b.png' );
		$out = $this->stage()->apply( '<div style="background-image:linear-gradient(rgba(0,0,0,.5),rgba(0,0,0,.5)), url(' . $a . '), url(' . $b . ')">' );
		$this->assertStringContainsString( ';background-image:linear-gradient(rgba(0,0,0,.5),rgba(0,0,0,.5)), image-set(url(\'' . $a . '.avif\') type(\'image/avif\'), url(\'' . $a . '.webp\') type(\'image/webp\')), url(' . $b . ')"', $out );
	}

	public function test_important_is_carried_into_the_image_set_declaration(): void {
		$out = $this->stage()->apply( '<div style="background-image:url(' . $this->u( 'a.jpg' ) . ') !important">' );
		$this->assertMatchesRegularExpression( '~;background-image:image-set\(.*\) !important"~', $out );
	}

	public function test_shorthand_is_kept_and_followed_by_a_longhand(): void {
		$a   = $this->u( 'a.jpg' );
		$out = $this->full( '<div style="color:red;background:#fff url(' . $a . ') center / cover no-repeat;margin:0">' );
		$this->assertStringStartsWith( '<div style="color:red;background:#fff url(' . $a . '.webp) center / cover no-repeat;background-image:image-set(', $out );
		$this->assertStringEndsWith( ');margin:0">', $out );
		$this->assertSame( 1, substr_count( $out, 'center / cover' ) );
	}

	public function test_multi_layer_shorthand_is_left_to_the_webp_stage(): void {
		$a    = $this->u( 'a.jpg' );
		$html = '<div style="background:url(' . $a . ') top, url(' . $a . ') bottom">';
		$this->assertSame( $html, $this->stage()->apply( $html ) );
		$this->assertStringContainsString( 'a.jpg.webp) top', $this->full( $html ) );
	}

	public function test_existing_image_set_and_custom_properties_untouched(): void {
		$a = $this->u( 'a.jpg' );
		foreach ( array(
			'background-image:image-set(url(' . $a . ') 1x)',
			'--hero:url(' . $a . ')',
			'background-image:url(data:image/png;base64,AAAA)',
		) as $style ) {
			$html = '<div style="' . $style . '">';
			$this->assertSame( $html, $this->stage()->apply( $html ), $style );
		}
	}

	public function test_semicolon_inside_data_uri_does_not_split_the_declaration(): void {
		$a   = $this->u( 'a.jpg' );
		$out = $this->stage()->apply( '<div style="background-image:url(data:image/png;base64,AAAA), url(' . $a . ');color:red">' );
		$this->assertStringContainsString( 'url(data:image/png;base64,AAAA), image-set(', $out );
		$this->assertStringEndsWith( ');color:red">', $out );
	}

	public function test_style_on_an_img_tag_works_with_the_wrapper(): void {
		$a   = $this->u( 'a.jpg' );
		$out = $this->stage()->apply( '<img src="' . $a . '" style="background-image:url(' . $a . ')">' );
		$this->assertStringStartsWith( '<picture style="display:contents"><source', $out );
		$this->assertStringContainsString( 'image-set(', $out );
	}

	public function test_style_block_text_is_untouched(): void {
		$html = '<style>.a{background-image:url(' . $this->u( 'a.jpg' ) . ')}</style><div style="color:red">';
		$this->assertSame( $html, $this->stage()->apply( $html ) );
	}

	// ---------- the whole pipeline ----------

	public function test_pipeline_with_webp_stage_gives_webp_img_inside_picture(): void {
		$out = $this->full( '<img src="' . $this->u( 'a.jpg' ) . '" srcset="' . $this->u( 'a.jpg' ) . ' 800w, ' . $this->u( 'a-300x200.jpg' ) . ' 300w" sizes="100vw" alt="x">' );
		$this->assertSame(
			'<picture style="display:contents"><source type="image/avif" srcset="' . $this->u( 'a.jpg.avif' ) . ' 800w, ' . $this->u( 'a-300x200.jpg.avif' ) . ' 300w" sizes="100vw"><img src="' . $this->u( 'a.jpg.webp' ) . '" srcset="' . $this->u( 'a.jpg.webp' ) . ' 800w, ' . $this->u( 'a-300x200.jpg.webp' ) . ' 300w" sizes="100vw" alt="x"></picture>',
			$out
		);
	}

	public function test_og_image_meta_is_never_touched(): void {
		$html = '<meta property="og:image" content="' . $this->u( 'a.jpg' ) . '"><img src="' . $this->u( 'a.jpg' ) . '">';
		$out  = $this->full( $html );
		$this->assertStringStartsWith( '<meta property="og:image" content="' . $this->u( 'a.jpg' ) . '"><picture style="display:contents">', $out );
	}

	public function test_pages_without_images_or_styles_pass_through(): void {
		$this->assertSame( '<p>hi</p>', $this->stage()->apply( '<p>hi</p>' ) );
		$this->assertSame( '', $this->stage()->apply( '' ) );
	}

	public function test_failure_in_a_masked_run_keeps_its_input_and_webp_still_runs(): void {
		$calls = 0;
		$skip  = static function () use ( &$calls ): bool {
			if ( 1 === ++$calls ) {
				throw new \RuntimeException( 'boom' ); // The AVIF stage asks first.
			}
			return false;
		};
		list( $resolver, $rewriter ) = $this->parts( $skip );
		$p = new Pipeline( new Exclusions() );
		$p->add( new AvifStage( $resolver, $rewriter ), 20 );
		$p->add( new WebpStage( $rewriter ), 30 );
		$html = '<!-- c --><picture><img src="' . $this->u( 'b.png' ) . '"></picture><img src="' . $this->u( 'a.jpg' ) . '" alt="x">';
		$out  = $p->process( $html );
		$this->assertStringNotContainsString( 'image/avif', $out );
		$this->assertStringContainsString( '<img src="' . $this->u( 'a.jpg.webp' ) . '" alt="x">', $out, 'WebP ran on the AVIF stage\'s input.' );
		$this->assertStringStartsWith( '<!-- c --><picture><img src="' . $this->u( 'b.png.webp' ) . '"></picture>', $out, 'Masked regions came back.' );
		$this->assertNull( $p->lastError() );
	}

	// ---------- hostile input ----------

	public function test_one_megabyte_inputs_do_not_break_pcre_and_never_throw(): void {
		$img   = '<img src="' . $this->u( 'a.jpg' ) . '" alt="x">';
		$cases = array(
			str_repeat( $img, (int) ( 1048576 / strlen( $img ) ) ),
			str_repeat( '<div style="color:red;" class=\'a', 90000 ),
			str_repeat( '<img src="', 100000 ),
			str_repeat( "<p a=it's>", 100000 ),
			str_repeat( '<svg>', 200000 ),
			str_repeat( '<noscript>', 100000 ),
			str_repeat( '<!--', 250000 ),
			str_repeat( '<div style="background:url(', 40000 ),
			'<img ' . str_repeat( 'a=b ', 250000 ) . '>',
			'<div style="' . str_repeat( 'a:b;', 250000 ) . '">',
			'<img src="' . $this->u( 'a.jpg' ) . '" srcset="' . str_repeat( $this->u( 'a.jpg' ) . ' 1w,', 20000 ) . '">',
			str_repeat( '<img src=\'', 100000 ),
		);
		foreach ( $cases as $i => $html ) {
			$t   = microtime( true );
			$out = $this->stage()->apply( $html );
			$this->assertIsString( $out );
			$this->assertSame( PREG_NO_ERROR, preg_last_error(), "case $i" );
			$this->assertLessThan( 3.0, microtime( true ) - $t, "case $i is slow" );
			if ( 0 !== $i ) {
				$this->assertSame( $html, $out, "case $i should come back unchanged" );
			}
		}
		$out = $this->stage()->apply( $cases[0] );
		$this->assertSame( substr_count( $cases[0], '<img' ), substr_count( $out, '<picture style="display:contents">' ) );
	}
}
