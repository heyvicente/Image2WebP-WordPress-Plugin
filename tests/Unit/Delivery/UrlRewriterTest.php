<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Unit\Delivery;

use Image2WebP\Delivery\SiblingResolver;
use Image2WebP\Delivery\UrlRewriter;
use Image2WebP\Format;
use PHPUnit\Framework\TestCase;

final class UrlRewriterTest extends TestCase {

	private string $root;
	private string $dir;
	private string $outside;
	private const BASE = 'https://ex.test/wp-content/uploads';

	protected function setUp(): void {
		$this->root    = sys_get_temp_dir() . '/i2w-' . bin2hex( random_bytes( 6 ) );
		$this->dir     = $this->root . '/uploads';
		$this->outside = $this->root . '/outside';
		mkdir( $this->dir . '/2026/12', 0777, true );
		mkdir( $this->outside, 0777, true );
		foreach ( [ 'a.jpg', 'a.jpg.webp', 'a-300x200.jpg', 'a-300x200.jpg.webp', 'b.png', 'C.JPG', 'C.JPG.webp', 'my photo.jpg', 'my photo.jpg.webp', 'x.jpg.avif', 'x.jpg', 'e.jpg', 'e.jpg.webp.bak' ] as $f ) {
			file_put_contents( $this->dir . '/2026/12/' . $f, 'x' );
		}
		file_put_contents( $this->root . '/wp-config.php.jpg.webp', 'x' );
		file_put_contents( $this->outside . '/evil.jpg.webp', 'x' );
		file_put_contents( $this->dir . '/../outside/secret.jpg.webp', 'x' );
	}

	protected function tearDown(): void {
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->root, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $f ) {
			( $f->isLink() || $f->isFile() ) ? unlink( $f->getPathname() ) : rmdir( $f->getPathname() );
		}
		rmdir( $this->root );
	}

	private function rw( string $base = self::BASE, ?\Closure $skip = null, ?string $dir = null ): UrlRewriter {
		return new UrlRewriter( new SiblingResolver( $base, $dir ?? $this->dir ), $base, $skip );
	}

	private function u( string $file, string $base = self::BASE ): string {
		return $base . '/2026/12/' . $file;
	}

	public function test_skip_callback_asked_once_per_url_for_every_format(): void {
		$asked = array();
		$rw    = $this->rw( self::BASE, static function ( string $url ) use ( &$asked ): bool {
			$asked[] = $url;
			return false;
		} );
		$rw->sibling( $this->u( 'a.jpg' ) . '?v=1', Format::Avif );
		$rw->sibling( $this->u( 'a.jpg' ), Format::Webp );
		$this->assertSame( 'src="' . $this->u( 'a.jpg.webp' ) . '"', $rw->rewrite( 'src="' . $this->u( 'a.jpg' ) . '"' ) );
		$this->assertSame( array( $this->u( 'a.jpg' ) ), $asked );
	}

	public function test_resolver_fast_path_and_full_parse_agree(): void {
		$r = new SiblingResolver( self::BASE, $this->dir );
		$forms = array(
			$this->u( 'a.jpg' ), 'http://ex.test/wp-content/uploads/2026/12/a.jpg', '//ex.test/wp-content/uploads/2026/12/a.jpg',
			'HTTPS://EX.TEST/wp-content/uploads/2026/12/a.jpg', 'https:\\/\\/ex.test\\/wp-content\\/uploads\\/2026\\/12\\/a.jpg',
			'https://ex.test/wp-content/uploads/2026\\/12\\/a.jpg',
		);
		foreach ( $forms as $url ) {
			$this->assertSame( substr( $url, 0, -4 ) . '.jpg.webp', $r->sibling( $url, Format::Webp ), $url );
		}
		foreach ( array( '2026/12/../12/a.jpg', '2026/./12/a.jpg', '2026/12/%2E%2E/12/a.jpg', '2026/12/a.jpg%00' ) as $rel ) {
			$this->assertNull( $r->sibling( self::BASE . '/' . $rel, Format::Webp ), $rel );
		}
		$this->assertSame( $this->u( 'my%20photo.jpg.webp' ), $r->sibling( $this->u( 'my%20photo.jpg' ), Format::Webp ) );
	}

	public function test_swaps_src_and_srcset(): void {
		$in = '<img src="' . $this->u( 'a.jpg' ) . '" srcset="' . $this->u( 'a.jpg' ) . ' 1x">';
		$this->assertSame( 2, substr_count( $this->rw()->rewrite( $in ), 'a.jpg.webp' ) );
	}

	public function test_srcset_descriptors_each_swapped(): void {
		$in  = 'srcset="' . $this->u( 'a.jpg' ) . ' 1x, ' . $this->u( 'a-300x200.jpg' ) . ' 300w, ' . $this->u( 'b.png' ) . ' 2x"';
		$out = $this->rw()->rewrite( $in );
		$this->assertSame( 'srcset="' . $this->u( 'a.jpg.webp' ) . ' 1x, ' . $this->u( 'a-300x200.jpg.webp' ) . ' 300w, ' . $this->u( 'b.png' ) . ' 2x"', $out );
	}

	public function test_leaves_url_without_sibling(): void {
		$this->assertStringContainsString( 'b.png"', $this->rw()->rewrite( '<img src="' . $this->u( 'b.png' ) . '">' ) );
	}

	public function test_json_escaped(): void {
		$in = '{"url":"https:\/\/ex.test\/wp-content\/uploads\/2026\/12\/a.jpg"}';
		$this->assertSame( '{"url":"https:\/\/ex.test\/wp-content\/uploads\/2026\/12\/a.jpg.webp"}', $this->rw()->rewrite( $in ) );
	}

	public function test_json_in_html_attribute_entities(): void {
		$in = '<div data-settings="{&quot;bg&quot;:{&quot;url&quot;:&quot;https:\/\/ex.test\/wp-content\/uploads\/2026\/12\/a.jpg&quot;,&quot;b&quot;:&quot;https:\/\/ex.test\/wp-content\/uploads\/2026\/12\/a-300x200.jpg&quot;}}">';
		$this->assertSame( 2, substr_count( $this->rw()->rewrite( $in ), '.jpg.webp&quot;' ) );
	}

	public function test_inline_background_and_style_block(): void {
		$in  = '<div style="background-image:url(\'' . $this->u( 'a.jpg' ) . '\')"></div><style>.x{background:url(' . $this->u( 'a.jpg' ) . ')}.y{background:url("' . $this->u( 'a-300x200.jpg' ) . '")}</style>';
		$out = $this->rw()->rewrite( $in );
		$this->assertSame( 2, substr_count( $out, 'a.jpg.webp' ) );
		$this->assertStringContainsString( 'a-300x200.jpg.webp")', $out );
		$this->assertStringContainsString( "a.jpg.webp')", $out );
	}

	public function test_data_attribute(): void {
		$this->assertStringContainsString( 'a.jpg.webp', $this->rw()->rewrite( '<div data-bg="' . $this->u( 'a.jpg' ) . '">' ) );
	}

	public function test_query_string_kept(): void {
		$this->assertStringContainsString( 'a.jpg.webp?ver=2"', $this->rw()->rewrite( '<img src="' . $this->u( 'a.jpg' ) . '?ver=2">' ) );
	}

	public function test_resolver_keeps_query_and_fragment(): void {
		$r = new SiblingResolver( self::BASE, $this->dir );
		$this->assertSame( $this->u( 'a.jpg.webp' ) . '?ver=2#f', $r->sibling( $this->u( 'a.jpg' ) . '?ver=2#f', Format::Webp ) );
		$this->assertNull( $r->sibling( $this->u( 'a.jpg' ), Format::Avif ) );
		$this->assertSame( $this->u( 'x.jpg.avif' ), $r->sibling( $this->u( 'x.jpg' ), Format::Avif ) );
	}

	public function test_uppercase_extension(): void {
		$this->assertStringContainsString( 'C.JPG.webp', $this->rw()->rewrite( '<img src="' . $this->u( 'C.JPG' ) . '">' ) );
	}

	public function test_missing_sibling_for_wrong_case_untouched(): void {
		$in = '<img src="' . $this->u( 'c.jpg' ) . '">';
		$this->assertSame( $in, $this->rw()->rewrite( $in ) );
	}

	public function test_percent_encoded_space(): void {
		$this->assertStringContainsString( 'my%20photo.jpg.webp', $this->rw()->rewrite( '<img src="' . $this->u( 'my%20photo.jpg' ) . '">' ) );
	}

	public function test_protocol_relative_and_http(): void {
		$out = $this->rw()->rewrite( '<img src="//ex.test/wp-content/uploads/2026/12/a.jpg"><img src="http://ex.test/wp-content/uploads/2026/12/a.jpg">' );
		$this->assertStringContainsString( 'src="//ex.test/wp-content/uploads/2026/12/a.jpg.webp"', $out );
		$this->assertStringContainsString( 'src="http://ex.test/wp-content/uploads/2026/12/a.jpg.webp"', $out );
	}

	public function test_host_case_insensitive(): void {
		$this->assertStringContainsString( 'a.jpg.webp', $this->rw()->rewrite( '<img src="https://EX.Test/wp-content/uploads/2026/12/a.jpg">' ) );
	}

	public function test_port_and_subdirectory_install(): void {
		$base = 'https://ex.test:8443/blog/wp-content/uploads';
		$out  = $this->rw( $base )->rewrite( '<img src="' . $this->u( 'a.jpg', $base ) . '"><img src="https://ex.test/blog/wp-content/uploads/2026/12/a.jpg"><img src="https://ex.test:8443/wp-content/uploads/2026/12/a.jpg">' );
		$this->assertSame( 1, substr_count( $out, '.webp' ) );
		$this->assertStringContainsString( 'ex.test:8443/blog/wp-content/uploads/2026/12/a.jpg.webp', $out );
	}

	public function test_other_domain_untouched(): void {
		foreach ( [ 'https://cdn.other.test/wp-content/uploads/2026/12/a.jpg', 'https://ex.test.evil.test/wp-content/uploads/2026/12/a.jpg', 'https://xex.test/wp-content/uploads/2026/12/a.jpg', 'https://cdn.other.test/https://ex.test/wp-content/uploads/2026/12/a.jpg' ] as $url ) {
			$in = '<img src="' . $url . '">';
			$this->assertSame( $in, $this->rw()->rewrite( $in ), $url );
		}
	}

	public function test_already_webp_untouched(): void {
		$in = '<img src="' . $this->u( 'a.jpg.webp' ) . '"><img src="' . $this->u( 'x.jpg.avif' ) . '">';
		$this->assertSame( $in, $this->rw()->rewrite( $in ) );
	}

	public function test_suffix_after_extension_untouched(): void {
		$in = '<a href="' . $this->u( 'e.jpg.webp.bak' ) . '"></a><a href="' . $this->u( 'a.jpgx' ) . '">';
		$this->assertSame( $in, $this->rw()->rewrite( $in ) );
	}

	public function test_skip_callback(): void {
		$in = '<img src="' . $this->u( 'a.jpg' ) . '"><img src="' . $this->u( 'a-300x200.jpg' ) . '">';
		$rw = $this->rw( self::BASE, fn( string $u ): bool => str_ends_with( $u, '/a.jpg' ) );
		$this->assertSame( '<img src="' . $this->u( 'a.jpg' ) . '"><img src="' . $this->u( 'a-300x200.jpg.webp' ) . '">', $rw->rewrite( $in ) );
	}

	public function test_skip_callback_gets_unescaped_url(): void {
		$seen = [];
		$rw   = $this->rw( self::BASE, function ( string $u ) use ( &$seen ): bool {
			$seen[] = $u;
			return false;
		} );
		$rw->rewrite( '"https:\/\/ex.test\/wp-content\/uploads\/2026\/12\/a.jpg"' );
		$this->assertSame( [ $this->u( 'a.jpg' ) ], $seen );
	}

	public function test_avif_format(): void {
		$this->assertStringContainsString( 'x.jpg.avif', $this->rw()->rewrite( '<img src="' . $this->u( 'x.jpg' ) . '">', Format::Avif ) );
		$this->assertStringNotContainsString( 'webp', $this->rw()->rewrite( '<img src="' . $this->u( 'a.jpg' ) . '">', Format::Avif ) );
	}

	public function test_path_traversal_ignored(): void {
		foreach ( [
			'https://ex.test/wp-content/uploads/../wp-config.php.jpg',
			'https://ex.test/wp-content/uploads/../outside/secret.jpg',
			'https://ex.test/wp-content/uploads/2026/12/../../../outside/secret.jpg',
			'https://ex.test/wp-content/uploads/%2e%2e/outside/secret.jpg',
			'https://ex.test/wp-content/uploads/2026/12/..%2f..%2f..%2foutside/secret.jpg',
			'https:\/\/ex.test\/wp-content\/uploads\/..\/outside\/secret.jpg',
		] as $url ) {
			$in = '<img src="' . $url . '">';
			$this->assertSame( $in, $this->rw()->rewrite( $in ), $url );
		}
	}

	public function test_symlink_escape_rejected(): void {
		symlink( $this->outside, $this->dir . '/2026/link' );
		symlink( $this->outside . '/evil.jpg.webp', $this->dir . '/2026/12/s.jpg.webp' );
		file_put_contents( $this->dir . '/2026/12/s.jpg', 'x' );
		foreach ( [ $this->u( '../link/evil.jpg' ), 'https://ex.test/wp-content/uploads/2026/link/evil.jpg', $this->u( 's.jpg' ) ] as $url ) {
			$in = '<img src="' . $url . '">';
			$this->assertSame( $in, $this->rw()->rewrite( $in ), $url );
		}
	}

	public function test_symlinked_base_dir_still_works(): void {
		symlink( $this->dir, $this->root . '/link-uploads' );
		$this->assertStringContainsString( 'a.jpg.webp', $this->rw( self::BASE, null, $this->root . '/link-uploads' )->rewrite( '<img src="' . $this->u( 'a.jpg' ) . '">' ) );
	}

	public function test_no_urls_returns_input(): void {
		$in = '<p>hello https://ex.test/ and a.jpg</p>';
		$this->assertSame( $in, $this->rw()->rewrite( $in ) );
	}

	public function test_large_html_without_matches_is_fast_and_unchanged(): void {
		$in    = str_repeat( '<div class="x" data-a="https://ex.test/wp-content/uploads/2026/12/noext" style="color:red"> text https://ex.test/wp-content/uploads/ </div>', 7000 );
		$start = hrtime( true );
		$out   = $this->rw()->rewrite( $in );
		$ms    = ( hrtime( true ) - $start ) / 1e6;
		$this->assertSame( $in, $out );
		$this->assertLessThan( 250, $ms );
	}

	public function test_large_html_pathological_run_is_fast_and_real_urls_still_swapped(): void {
		$in    = 'https://ex.test/wp-content/uploads/' . str_repeat( 'a/', 250000 ) . ' <img src="' . $this->u( 'a.jpg' ) . '">';
		$start = hrtime( true );
		$out   = $this->rw()->rewrite( $in );
		$ms    = ( hrtime( true ) - $start ) / 1e6;
		$this->assertSame( PREG_NO_ERROR, preg_last_error() );
		$this->assertStringEndsWith( 'a.jpg.webp">', $out );
		$this->assertLessThan( 250, $ms );
	}

	public function test_path_after_extension_untouched(): void {
		$in = '<a href="' . $this->u( 'a.jpg' ) . '/foo"></a>"https:\/\/ex.test\/wp-content\/uploads\/2026\/12\/a.jpg\/foo"';
		$this->assertSame( $in, $this->rw()->rewrite( $in ) );
	}

	public function test_trailing_punctuation_still_swapped(): void {
		$u = $this->u( 'a.jpg' );
		$w = $this->u( 'a.jpg.webp' );
		foreach ( [
			"see $u. Next"       => "see $w. Next",
			"$u: nice"           => "$w: nice",
			"`$u`"               => "`$w`",
			"[$u]"               => "[$w]",
			"{u:$u}"             => "{u:$w}",
			"$u|$u"              => "$w|$w",
			"x $u..."            => "x $w...",
			"$u;"                => "$w;",
		] as $in => $expected ) {
			$this->assertSame( $expected, $this->rw()->rewrite( (string) $in ), (string) $in );
		}
	}

	public function test_punctuation_does_not_hide_non_images(): void {
		$in = $this->u( 'a.jpg.webp' ) . '. ' . $this->u( 'a.jpg.bak' ) . ': ' . $this->u( 'a.jpg' ) . '/foo.';
		$this->assertSame( $in, $this->rw()->rewrite( $in ) );
	}

	public function test_fifty_image_page_median_under_budget(): void {
		for ( $i = 0; $i < 50; $i++ ) {
			file_put_contents( $this->dir . "/2026/12/p$i.jpg", 'x' );
			file_put_contents( $this->dir . "/2026/12/p$i.jpg.webp", 'x' );
		}
		$html = str_repeat( '<p>Lorem ipsum dolor sit amet</p>', 300 );
		for ( $i = 0; $i < 50; $i++ ) {
			$html .= '<img src="' . $this->u( "p$i.jpg" ) . '" srcset="' . $this->u( "p$i.jpg" ) . ' 1x, ' . $this->u( "p$i.jpg" ) . ' 2x">';
		}
		$times = [];
		for ( $n = 0; $n < 15; $n++ ) {
			$rw      = $this->rw();
			$start   = hrtime( true );
			$out     = $rw->rewrite( $html );
			$times[] = ( hrtime( true ) - $start ) / 1e6;
		}
		sort( $times );
		$this->assertSame( 150, substr_count( $out, '.jpg.webp' ) );
		$this->assertLessThan( 5.0, $times[7], 'median ms: ' . $times[7] );
	}
}
