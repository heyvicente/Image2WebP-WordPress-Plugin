<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Integration\Delivery;

use Image2WebP\Delivery\Generation;
use Image2WebP\Delivery\OutputBuffer;
use Image2WebP\Delivery\SiblingResolver;
use Image2WebP\Delivery\StylesheetShadow;
use Image2WebP\Delivery\UrlRewriter;
use Image2WebP\Plugin;
use WP_UnitTestCase;

final class StylesheetShadowTest extends WP_UnitTestCase {

	private string $content_dir = '';
	private string $content_url = '';
	private string $uploads_dir = '';
	private string $uploads_url = '';
	private string $shadow_dir  = '';
	private string $shadow_url  = '';
	private string $work        = '';

	public function set_up(): void {
		parent::set_up();
		$u                 = wp_get_upload_dir();
		$this->content_dir = rtrim( WP_CONTENT_DIR, '/' );
		$this->content_url = rtrim( WP_CONTENT_URL, '/' );
		$this->uploads_dir = $u['basedir'];
		$this->uploads_url = $u['baseurl'];
		$this->shadow_dir  = $u['basedir'] . '/image2webp/css';
		$this->shadow_url  = $u['baseurl'] . '/image2webp/css';
		$this->work        = $u['basedir'] . '/i2w-css-test';
		$this->wipe( $this->shadow_dir );
		$this->wipe( $this->work );
		$this->wipe( $this->uploads_dir . '/elementor' );
		wp_mkdir_p( $this->work );
		delete_option( Generation::OPTION );
		delete_option( Generation::AT_OPTION );
	}

	public function tear_down(): void {
		$this->wipe( $this->shadow_dir );
		$this->wipe( $this->work );
		$this->wipe( $this->uploads_dir . '/elementor' );
		parent::tear_down();
	}

	// ---------- shadowing ----------

	public function test_elementor_style_css_shadowed(): void {
		$this->image( 'a.jpg' );
		$url = $this->css( 'elementor/css/post-5.css', '.a{background:url("' . $this->uploads_url . '/i2w-css-test/a.jpg")}.b{background:url(../../i2w-css-test/a.jpg)}' );
		$out = $this->stage()->apply( '<link rel="stylesheet" href="' . $url . '?ver=1">' );
		$this->assertStringContainsString( $this->shadow_url . '/', $out );
		$this->assertStringContainsString( '.css?ver=1"', $out, 'The original query string is kept.' );
		$css = (string) file_get_contents( $this->shadow_path_from( $out ) );
		$this->assertSame( 2, substr_count( $css, 'a.jpg.webp' ) );
		$this->assertStringNotContainsString( '../../', $css );
		$this->assertFileExists( $this->shadow_dir . '/index.php' );
	}

	public function test_fonts_imports_and_root_relative_urls(): void {
		$this->image( 'a.jpg' );
		$css = '@import "other.css";@import url(other2.css);@import url( \'q/other3.css\' );'
			. '@font-face{src:url(f/x.woff2) format("woff2"),url(  "f/y.woff" )}'
			. '.a{background:url(' . wp_parse_url( $this->uploads_url, PHP_URL_PATH ) . '/i2w-css-test/a.jpg)}'
			. '.d{background:url(data:image/png;base64,AAAA)}.e{filter:url(#f)}.f{background:url(//cdn.test/x.png)}.g{background:url(https://cdn.test/x.png)}'
			. '.h{background:url(\\2e \\2e/../i2w-css-test/a.jpg)}';
		$url = $this->css( 'elementor/css/post-6.css', $css );
		$out = $this->stage()->apply( '<link rel="stylesheet" href="' . $url . '">' );
		$got = (string) file_get_contents( $this->shadow_path_from( $out ) );
		$dir = $this->uploads_url . '/elementor/css';
		$this->assertStringContainsString( '@import "' . $dir . '/other.css"', $got );
		$this->assertStringContainsString( 'url("' . $dir . '/other2.css")', $got );
		$this->assertStringContainsString( 'url("' . $dir . '/q/other3.css")', $got );
		$this->assertStringContainsString( 'url("' . $dir . '/f/x.woff2")', $got );
		$this->assertStringContainsString( 'url("' . $dir . '/f/y.woff")', $got );
		$this->assertStringContainsString( $this->uploads_url . '/i2w-css-test/a.jpg.webp', $got, 'Root-relative upload URL is swapped.' );
		$this->assertStringContainsString( 'url(data:image/png;base64,AAAA)', $got );
		$this->assertStringContainsString( 'url(#f)', $got );
		$this->assertStringContainsString( 'url(//cdn.test/x.png)', $got );
		$this->assertStringContainsString( 'url(https://cdn.test/x.png)', $got );
		$this->assertSame( 2, substr_count( $got, 'a.jpg.webp' ), 'Escaped dots resolve too.' );
	}

	public function test_css_without_images_not_shadowed_and_cached(): void {
		$url = $this->css( 'elementor/css/post-7.css', '.a{color:red;background:url(f/x.woff)}' );
		$tag = '<link rel="stylesheet" href="' . $url . '">';
		$this->assertSame( $tag, $this->stage()->apply( $tag ) );
		$markers = glob( $this->shadow_dir . '/*.none' );
		$this->assertCount( 1, $markers );
		$this->assertSame( 0, filesize( $markers[0] ), 'The marker is an empty file.' );
		$this->assertSame( array(), glob( $this->shadow_dir . '/*.css' ) );

		// The second visit reads nothing: change the file content without touching its mtime.
		$path  = $this->content_dir . '/' . $this->rel( $url );
		$mtime = filemtime( $path );
		$this->image( 'a.jpg' );
		file_put_contents( $path, '.a{background:url(' . $this->uploads_url . '/i2w-css-test/a.jpg)}' );
		touch( $path, $mtime );
		clearstatcache();
		$this->assertSame( $tag, $this->stage()->apply( $tag ), 'Negative decision came from the marker, not a re-read.' );
	}

	public function test_source_change_creates_new_shadow_and_prunes_only_old_files(): void {
		$this->image( 'a.jpg' );
		$url  = $this->css( 'elementor/css/post-8.css', '.a{background:url(' . $this->uploads_url . '/i2w-css-test/a.jpg)}' );
		$path = $this->content_dir . '/' . $this->rel( $url );
		$tag  = '<link rel="stylesheet" href="' . $url . '">';
		$one  = $this->shadow_path_from( $this->stage()->apply( $tag ) );

		$stale = $this->shadow_dir . '/' . md5( $path ) . '-1-0.css';
		$old   = $this->shadow_dir . '/' . md5( $path ) . '-2-0.none';
		$other = $this->shadow_dir . '/' . md5( 'another' ) . '-1-0.css';
		foreach ( array( $stale, $old, $other ) as $f ) {
			file_put_contents( $f, 'x' );
		}
		touch( $old, time() - 8 * DAY_IN_SECONDS );
		touch( $other, time() - 8 * DAY_IN_SECONDS );

		touch( $path, time() - 30 );
		clearstatcache();
		$two = $this->shadow_path_from( $this->stage()->apply( $tag ) );
		$this->assertNotSame( $one, $two );
		$this->assertFileExists( $two );
		$this->assertFileExists( $one, 'A shadow under 7 days old stays: cached pages still point at it.' );
		$this->assertFileExists( $stale );
		$this->assertFileDoesNotExist( $old, 'Older than 7 days is removed.' );
		$this->assertFileExists( $other, 'Another stylesheet is never touched.' );

		touch( $one, time() - 8 * DAY_IN_SECONDS );
		touch( $path, time() - 20 );
		clearstatcache();
		$this->stage()->apply( $tag );
		$this->assertFileDoesNotExist( $one );
	}

	public function test_only_the_newest_five_files_of_a_source_are_kept(): void {
		$this->image( 'a.jpg' );
		$url  = $this->css( 'elementor/css/post-15.css', '.a{background:url(' . $this->uploads_url . '/i2w-css-test/a.jpg)}' );
		$path = $this->content_dir . '/' . $this->rel( $url );
		wp_mkdir_p( $this->shadow_dir );
		for ( $i = 1; $i <= 7; $i++ ) { // Seven recent files, oldest first (all under 7 days).
			$f = $this->shadow_dir . '/' . md5( $path ) . '-' . $i . '-0.' . ( 0 === $i % 2 ? 'none' : 'css' );
			file_put_contents( $f, '' );
			touch( $f, time() - 7200 + $i * 10 );
		}
		$new = $this->shadow_path_from( $this->stage()->apply( '<link rel="stylesheet" href="' . $url . '">' ) );
		$left = glob( $this->shadow_dir . '/' . md5( $path ) . '-*' );
		$this->assertCount( 5, $left );
		$this->assertContains( $new, $left, 'The file just written is kept.' );
		$this->assertFileDoesNotExist( $this->shadow_dir . '/' . md5( $path ) . '-1-0.css' );
		$this->assertFileDoesNotExist( $this->shadow_dir . '/' . md5( $path ) . '-2-0.none' );
		$this->assertFileExists( $this->shadow_dir . '/' . md5( $path ) . '-7-0.css' );
	}

	public function test_freshly_written_source_is_skipped_without_a_marker(): void {
		$this->image( 'a.jpg' );
		$url  = $this->css( 'elementor/css/post-16.css', '.a{background:url(' . $this->uploads_url . '/i2w-css-test/a.jpg)}' );
		$path = $this->content_dir . '/' . $this->rel( $url );
		touch( $path, time() );
		clearstatcache();
		$tag = '<link rel="stylesheet" href="' . $url . '">';
		$this->assertSame( $tag, $this->stage()->apply( $tag ) );
		$this->assertSame( array(), glob( $this->shadow_dir . '/*.{css,none}', GLOB_BRACE ) );
		touch( $path, time() - 10 );
		$this->assertNotSame( $tag, $this->stage()->apply( $tag ), 'A later request shadows it.' );
	}

	public function test_integrity_links_are_left_alone(): void {
		$this->image( 'a.jpg' );
		$url = $this->css( 'elementor/css/post-17.css', '.a{background:url(' . $this->uploads_url . '/i2w-css-test/a.jpg)}' );
		$tag = '<link rel="stylesheet" href="' . $url . '" integrity="sha384-abc" crossorigin="anonymous">';
		$this->assertSame( $tag, $this->stage()->apply( $tag ) );
	}

	public function test_unwritable_existing_shadow_dir_warns_nothing_and_reads_nothing(): void {
		$dir = '';
		foreach ( array( '/sys/kernel', '/proc/sys', '/sys', '/dev/pts' ) as $candidate ) {
			if ( is_dir( $candidate ) && ! is_writable( $candidate ) ) {
				$dir = $candidate; // Exists, and not even root can write there.
				break;
			}
		}
		if ( '' === $dir ) {
			$this->markTestSkipped( 'No existing folder that is reliably unwritable here.' );
		}
		$this->image( 'a.jpg' );
		$url = $this->css( 'elementor/css/post-18.css', '.a{background:url(' . $this->uploads_url . '/i2w-css-test/a.jpg)}' );
		$tag = '<link rel="stylesheet" href="' . $url . '">';
		$warnings = array();
		set_error_handler( static function ( int $no, string $msg ) use ( &$warnings ): bool {
			$warnings[] = $msg;
			return true;
		} );
		$stage = new StylesheetShadow( $this->rewriter(), $this->content_url, $this->content_dir, $dir, $this->shadow_url );
		$out   = $stage->apply( $tag . $tag );
		restore_error_handler();
		$this->assertSame( $tag . $tag, $out );
		$this->assertSame( array(), $warnings );
	}

	public function test_generation_bump_refreshes(): void {
		$this->image( 'a.jpg' );
		$url = $this->css( 'elementor/css/post-9.css', '.a{background:url(' . $this->uploads_url . '/i2w-css-test/a.jpg)}' );
		$tag = '<link rel="stylesheet" href="' . $url . '">';
		$one = $this->stage()->apply( $tag );
		$this->assertSame( $one, $this->stage()->apply( $tag ), 'Stable without a bump.' );
		Generation::bump();
		$this->assertSame( 1, Generation::current() );
		$this->assertNotSame( $one, $this->stage()->apply( $tag ) );
	}

	public function test_core_own_and_external_css_ignored(): void {
		$this->image( 'a.jpg' );
		$body = '.a{background:url(' . $this->uploads_url . '/i2w-css-test/a.jpg)}';
		$own  = $this->css( 'plugins/image2webp/own.css', $body );
		$tags = array(
			'<link rel="stylesheet" href="' . includes_url( 'css/dashicons.min.css' ) . '">',
			'<link rel="stylesheet" href="' . admin_url( 'css/x.css' ) . '">',
			'<link rel="stylesheet" href="' . $own . '">',
			'<link rel="stylesheet" href="https://other.test/x.css">',
			'<link rel="stylesheet" href="' . $this->content_url . '/not-css.php">',
			'<link rel="stylesheet" href="' . $this->content_url . '/../wp-config.css">',
			'<link rel="stylesheet" href="' . $this->content_url . '/%2e%2e/x.css">',
		);
		$html = implode( "\n", $tags );
		$this->assertSame( $html, $this->stage()->apply( $html ) );
	}

	public function test_shadow_is_never_shadowed(): void {
		$this->image( 'a.jpg' );
		$url = $this->css( 'elementor/css/post-10.css', '.a{background:url(' . $this->uploads_url . '/i2w-css-test/a.jpg)}' );
		$out = $this->stage()->apply( '<link rel="stylesheet" href="' . $url . '">' );
		$this->assertSame( $out, $this->stage()->apply( $out ) );
		$this->assertCount( 1, glob( $this->shadow_dir . '/*.css' ) );
	}

	public function test_symlink_escaping_content_dir_is_rejected(): void {
		$this->image( 'a.jpg' );
		$outside = sys_get_temp_dir() . '/i2w-outside-' . bin2hex( random_bytes( 4 ) ) . '.css';
		file_put_contents( $outside, '.a{background:url(' . $this->uploads_url . '/i2w-css-test/a.jpg)}' );
		symlink( $outside, $this->work . '/link.css' );
		$tag = '<link rel="stylesheet" href="' . $this->uploads_url . '/i2w-css-test/link.css">';
		$this->assertSame( $tag, $this->stage()->apply( $tag ) );
		unlink( $outside );
	}

	public function test_url_inside_strings_and_comments_is_not_touched(): void {
		$this->image( 'a.jpg' );
		$css = '.x:after{content:"url(x.png)";content:\'a url(y.png) b\'}/* url(z.png) */.a{background:url(' . $this->uploads_url . '/i2w-css-test/a.jpg)}.b{background:url(rel.png)}';
		$url = $this->css( 'elementor/css/post-19.css', $css );
		$got = (string) file_get_contents( $this->shadow_path_from( $this->stage()->apply( '<link rel="stylesheet" href="' . $url . '">' ) ) );
		$this->assertStringContainsString( 'content:"url(x.png)"', $got );
		$this->assertStringContainsString( "content:'a url(y.png) b'", $got );
		$this->assertStringContainsString( '/* url(z.png) */', $got );
		$this->assertStringContainsString( 'url("' . $this->uploads_url . '/elementor/css/rel.png")', $got );
	}

	public function test_image_set_bare_strings_become_absolute(): void {
		$this->image( 'a.jpg' );
		$css = '.a{background-image:image-set("../../i2w-css-test/a.jpg" 1x,\'b.png\' 2x)}.b{background:-webkit-image-set(url(c.png) 1x,url("../../i2w-css-test/a.jpg") 2x)}';
		$url = $this->css( 'elementor/css/post-20.css', $css );
		$got = (string) file_get_contents( $this->shadow_path_from( $this->stage()->apply( '<link rel="stylesheet" href="' . $url . '">' ) ) );
		$this->assertStringContainsString( 'image-set("' . $this->uploads_url . '/i2w-css-test/a.jpg.webp" 1x,"' . $this->uploads_url . '/elementor/css/b.png" 2x)', $got );
		$this->assertStringContainsString( 'url("' . $this->uploads_url . '/elementor/css/c.png") 1x,url("' . $this->uploads_url . '/i2w-css-test/a.jpg.webp") 2x', $got );
	}

	public function test_image_set_only_css_is_still_made_absolute(): void {
		$this->image( 'a.jpg' );
		$css = '.a{background:image-set("' . $this->uploads_url . '/i2w-css-test/a.jpg" 1x)}.b{background:image-set("b.png" 1x)}';
		$url = $this->css( 'elementor/css/post-21.css', $css );
		$got = (string) file_get_contents( $this->shadow_path_from( $this->stage()->apply( '<link rel="stylesheet" href="' . $url . '">' ) ) );
		$this->assertStringContainsString( 'image-set("' . $this->uploads_url . '/elementor/css/b.png" 1x)', $got );
	}

	public function test_symlinked_uploads_folder_is_an_allowed_root(): void {
		$this->image( 'a.jpg' );
		$ext = sys_get_temp_dir() . '/i2w-ext-' . bin2hex( random_bytes( 4 ) );
		mkdir( $ext );
		$f = $ext . '/s.css';
		file_put_contents( $f, '.a{background:url(' . $this->uploads_url . '/i2w-css-test/a.jpg)}' );
		touch( $f, time() - 60 );
		symlink( $ext, $this->work . '/linked' );
		$tag   = '<link rel="stylesheet" href="' . $this->uploads_url . '/i2w-css-test/linked/s.css">';
		$plain = $this->stage();
		$this->assertSame( $tag, $plain->apply( $tag ), 'Without the uploads root a link out of the content folder is refused.' );
		$stage = new StylesheetShadow( $this->rewriter(), $this->content_url, $this->content_dir, $this->shadow_dir, $this->shadow_url, null, null, $this->uploads_url, $this->work . '/linked' );
		$this->assertStringContainsString( $this->shadow_url, $stage->apply( $tag ) );
		unlink( $f );
		rmdir( $ext );
	}

	public function test_oversized_css_left_alone(): void {
		$this->image( 'a.jpg' );
		$url = $this->css( 'elementor/css/big.css', '.a{background:url(' . $this->uploads_url . '/i2w-css-test/a.jpg)}' . str_repeat( ' ', 2 * 1024 * 1024 ) );
		$tag = '<link rel="stylesheet" href="' . $url . '">';
		$this->assertSame( $tag, $this->stage()->apply( $tag ) );
	}

	public function test_unreadable_source_left_alone(): void {
		$tag = '<link rel="stylesheet" href="' . $this->uploads_url . '/elementor/css/missing.css">';
		$this->assertSame( $tag, $this->stage()->apply( $tag ) );
	}

	public function test_unwritable_shadow_dir_leaves_links_and_never_throws(): void {
		$this->image( 'a.jpg' );
		$url   = $this->css( 'elementor/css/post-11.css', '.a{background:url(' . $this->uploads_url . '/i2w-css-test/a.jpg)}' );
		$tag   = '<link rel="stylesheet" href="' . $url . '">';
		$stage = new StylesheetShadow( $this->rewriter(), $this->content_url, $this->content_dir, '/proc/nope/css', 'https://x.test/css' );
		$this->assertSame( $tag, $stage->apply( $tag ) );
	}

	// ---------- tag handling ----------

	public function test_entities_scheme_relative_and_attribute_preservation(): void {
		$this->image( 'a.jpg' );
		$url  = $this->css( 'elementor/css/post-12.css', '.a{background:url(' . $this->uploads_url . '/i2w-css-test/a.jpg)}' );
		$http = preg_replace( '~^https?:~', '', $url );
		$out  = $this->stage()->apply( '<link id="x-css" rel=STYLESHEET media="print" href=\'' . $http . '?ver=1&#038;b=2&amp;c=3\' data-x="1">' );
		$this->assertMatchesRegularExpression( '~<link id="x-css" rel=STYLESHEET media="print" href=\'' . preg_quote( $this->shadow_url, '~' ) . '/[0-9a-f]{32}-\d+-0\.css\?ver=1&\#038;b=2&amp;c=3\' data-x="1">~', $out );
		$out = $this->stage()->apply( '<link rel=stylesheet href=' . $url . '>' );
		$this->assertStringContainsString( $this->shadow_url, $out );
	}

	public function test_preload_style_and_stylesheet_get_same_shadow(): void {
		$this->image( 'a.jpg' );
		$url = $this->css( 'elementor/css/post-13.css', '.a{background:url(' . $this->uploads_url . '/i2w-css-test/a.jpg)}' );
		$out = $this->stage()->apply( '<link rel="preload" as="style" href="' . $url . '"><link rel="stylesheet" href="' . $url . '"><link rel="preload" as="font" href="' . $url . '">' );
		preg_match_all( '~' . preg_quote( $this->shadow_url, '~' ) . '/[0-9a-f]{32}-\d+-\d+\.css~', $out, $m );
		$this->assertCount( 2, $m[0] );
		$this->assertSame( $m[0][0], $m[0][1] );
		$this->assertStringContainsString( 'as="font" href="' . $url . '"', $out );
	}

	public function test_at_most_three_new_stylesheets_per_request(): void {
		$this->image( 'a.jpg' );
		$tags = '';
		for ( $i = 0; $i < 5; $i++ ) {
			$tags .= '<link rel="stylesheet" href="' . $this->css( "elementor/css/many-$i.css", '.a{background:url(' . $this->uploads_url . '/i2w-css-test/a.jpg)}/*' . $i . '*/' ) . '">';
		}
		$out = $this->stage()->apply( $tags );
		$this->assertSame( 3, substr_count( $out, $this->shadow_url ) );
		$out = $this->stage()->apply( $out );
		$this->assertSame( 5, substr_count( $this->stage()->apply( $tags ), $this->shadow_url ), 'Later requests finish the rest.' );
	}

	public function test_skipped_regions_are_left_alone_by_the_pipeline(): void {
		$this->image( 'a.jpg' );
		$url = $this->css( 'elementor/css/post-14.css', '.a{background:url(' . $this->uploads_url . '/i2w-css-test/a.jpg)}' );
		$tag = '<link rel="stylesheet" href="' . $url . '" data-i2w-skip>';
		$this->assertSame( $tag, Plugin::build_pipeline()->process( $tag ) );
	}

	// ---------- generation wiring ----------

	public function test_batch_done_bumps_once_per_fifteen_minutes_with_a_trailing_event(): void {
		wp_clear_scheduled_hook( Generation::EVENT );
		$this->assertSame( 0, Generation::current() );
		do_action( 'i2w_batch_done', 0, 5 );
		$this->assertSame( 0, Generation::current(), 'Nothing converted: no bump.' );
		$this->assertFalse( wp_next_scheduled( Generation::EVENT ) );
		do_action( 'i2w_batch_done', 3, 5 );
		$this->assertSame( 1, Generation::current() );
		$at = (int) get_option( Generation::AT_OPTION );
		do_action( 'i2w_batch_done', 1, 0 ); // A one-image upload batch ends with an empty queue.
		do_action( 'i2w_batch_done', 3, 5 );
		$this->assertSame( 1, Generation::current(), 'All bumps are throttled, queue-empty ones too.' );
		$this->assertSame( $at + Generation::THROTTLE, wp_next_scheduled( Generation::EVENT ), 'One trailing event, no duplicates.' );
		do_action( Generation::EVENT );
		$this->assertSame( 2, Generation::current(), 'The trailing event bumps.' );
		update_option( Generation::AT_OPTION, time() - 16 * MINUTE_IN_SECONDS, true );
		do_action( 'i2w_batch_done', 1, 4 );
		$this->assertSame( 3, Generation::current() );
		wp_clear_scheduled_hook( Generation::EVENT );
	}

	public function test_generation_options_are_autoloaded(): void {
		Generation::bump();
		$all = wp_load_alloptions();
		$this->assertArrayHasKey( Generation::OPTION, $all );
		$this->assertArrayHasKey( Generation::AT_OPTION, $all );
	}

	// ---------- queries ----------

	public function test_five_stylesheets_add_no_database_queries(): void {
		global $wpdb;
		$this->image( 'a.jpg' );
		$tags = '';
		for ( $i = 0; $i < 5; $i++ ) {
			$body  = 0 === $i % 2 ? 'a{color:red}/*' . $i . '*/' : '.a{background:url(' . $this->uploads_url . '/i2w-css-test/a.jpg)}/*' . $i . '*/';
			$tags .= '<link rel="stylesheet" href="' . $this->css( "elementor/css/q-$i.css", $body ) . '">';
		}
		Generation::bump();
		$this->go_to( '/' );
		wp_get_upload_dir();
		$pipeline = Plugin::build_pipeline();
		$pipeline->process( $tags ); // Cold: creates shadows and markers.
		$before = $wpdb->num_queries;
		$cold   = $this->fresh_pipeline_run( $tags );
		$this->assertSame( $before, $wpdb->num_queries, 'Warm run: shadowed and negative-cached.' );
		$this->assertSame( 2, substr_count( $cold, $this->shadow_url ) );

		$tags2 = '<link rel="stylesheet" href="' . $this->css( 'elementor/css/q-new.css', '.a{background:url(' . $this->uploads_url . '/i2w-css-test/a.jpg)}/*new*/' ) . '">';
		$before = $wpdb->num_queries;
		$this->fresh_pipeline_run( $tags2 );
		$this->assertSame( $before, $wpdb->num_queries, 'Generating a shadow costs no query either.' );
	}

	// ---------- helpers ----------

	private function fresh_pipeline_run( string $html ): string {
		clearstatcache();
		return Plugin::build_pipeline()->process( $html );
	}

	private function rewriter(): UrlRewriter {
		return new UrlRewriter( new SiblingResolver( $this->uploads_url, $this->uploads_dir ), $this->uploads_url );
	}

	private function stage(): StylesheetShadow {
		clearstatcache();
		return new StylesheetShadow( $this->rewriter(), $this->content_url, $this->content_dir, $this->shadow_dir, $this->shadow_url );
	}

	private function image( string $name ): void {
		file_put_contents( $this->work . '/' . $name, 'x' );
		file_put_contents( $this->work . '/' . $name . '.webp', 'x' );
	}

	/** Writes a stylesheet below the uploads folder (or plugins/…) and returns its URL. */
	private function css( string $rel, string $body ): string {
		if ( str_starts_with( $rel, 'plugins/' ) ) {
			$path = $this->content_dir . '/' . $rel;
			$url  = $this->content_url . '/' . $rel;
		} else {
			$path = $this->uploads_dir . '/' . $rel;
			$url  = $this->uploads_url . '/' . $rel;
		}
		wp_mkdir_p( dirname( $path ) );
		file_put_contents( $path, $body );
		touch( $path, time() - 60 ); // A source touched in the last two seconds may be half written and is skipped.
		return $url;
	}

	private function rel( string $url ): string {
		return substr( $url, strlen( $this->content_url ) + 1 );
	}

	private function shadow_path_from( string $html ): string {
		$this->assertSame( 1, preg_match( '~' . preg_quote( $this->shadow_url, '~' ) . '/([0-9a-f]{32}-\d+-\d+\.css)~', $html, $m ), 'Output points at a shadow: ' . $html );
		return $this->shadow_dir . '/' . $m[1];
	}

	private function wipe( string $path ): void {
		if ( ! file_exists( $path ) && ! is_link( $path ) ) {
			return;
		}
		if ( is_link( $path ) || is_file( $path ) ) {
			unlink( $path );
			return;
		}
		foreach ( (array) scandir( $path ) as $f ) {
			if ( '.' !== $f && '..' !== $f ) {
				$this->wipe( $path . '/' . $f );
			}
		}
		rmdir( $path );
	}
}
