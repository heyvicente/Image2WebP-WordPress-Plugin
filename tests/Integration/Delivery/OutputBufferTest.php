<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Integration\Delivery;

use Image2WebP\Delivery\OutputBuffer;
use Image2WebP\Plugin;
use WP_UnitTestCase;

final class OutputBufferTest extends WP_UnitTestCase {

	private static string $docroot = '';
	private static int $port       = 0;
	private static int $scripts    = 0;
	/** @var resource|null */
	private static $server = null;

	/** @var list<string> Files and folders to remove after each test. */
	private array $cleanup = array();

	private ?string $uri = null;

	public function set_up(): void {
		parent::set_up();
		$this->uri = $_SERVER['REQUEST_URI'] ?? null;
	}

	public function tear_down(): void {
		null === $this->uri ? $_SERVER['REQUEST_URI'] = '/' : $_SERVER['REQUEST_URI'] = $this->uri;
		unset( $_SERVER['HTTP_ACCEPT'], $_SERVER['REQUEST_METHOD'], $GLOBALS['wp_customize'] );
		set_current_screen( 'front' );
		foreach ( array_reverse( $this->cleanup ) as $path ) {
			is_dir( $path ) ? @rmdir( $path ) : @unlink( $path ); // phpcs:ignore
		}
		$this->cleanup = array();
		parent::tear_down();
	}

	// ---------- shouldBuffer ----------

	public function test_buffers_front_end_page(): void {
		$this->go_to( '/' );
		$this->assertTrue( OutputBuffer::shouldBuffer() );
	}

	public function test_404_page_is_processed(): void {
		$this->go_to( '/?p=999999' );
		$this->assertTrue( is_404() );
		$this->assertTrue( OutputBuffer::shouldBuffer() );
		$this->assertStringContainsString( '.jpg.webp', $this->render( '<html><body><img src="' . $this->makeConvertedImage( 'e404.jpg' ) . '"></body></html>' ) );
	}

	public function test_template_redirect_hook_runs_last(): void {
		$this->assertSame( PHP_INT_MAX, has_action( 'template_redirect', array( Plugin::class, 'start_output_buffer' ) ) );
	}

	public function test_pause_does_not_stop_serving(): void {
		update_option( \Image2WebP\Settings::PAUSED, '1' );
		$this->go_to( '/' );
		$this->assertTrue( OutputBuffer::shouldBuffer() );
	}

	/** @dataProvider skipped */
	public function test_skips( string $case ): void {
		$this->go_to( '/' );
		switch ( $case ) {
			case 'is_admin':
				set_current_screen( 'dashboard' );
				break;
			case 'ajax':
				add_filter( 'wp_doing_ajax', '__return_true' );
				break;
			case 'cron':
				add_filter( 'wp_doing_cron', '__return_true' );
				break;
			case 'feed':
				$this->go_to( '/?feed=rss2' );
				break;
			case 'robots':
				$this->go_to( '/?robots=1' );
				break;
			case 'sitemap_query':
				$GLOBALS['wp']->add_query_var( 'sitemap' ); // Core registers it on init; the test suite resets it between tests.
				$this->go_to( '/?sitemap=index' );
				break;
			case 'sitemap_path':
				$_SERVER['REQUEST_URI'] = '/wp-sitemap-posts-post-1.xml';
				break;
			case 'sitemap_index_path':
				$_SERVER['REQUEST_URI'] = '/wp-sitemap.xml';
				break;
			case 'preview':
				$GLOBALS['wp_query']->is_preview = true;
				break;
			case 'customize_preview':
				require_once ABSPATH . WPINC . '/class-wp-customize-manager.php';
				$manager = ( new \ReflectionClass( \WP_Customize_Manager::class ) )->newInstanceWithoutConstructor();
				( new \ReflectionProperty( $manager, 'previewing' ) )->setValue( $manager, true );
				$GLOBALS['wp_customize'] = $manager;
				break;
			case 'json_request':
				$_SERVER['HTTP_ACCEPT'] = 'application/json';
				break;
			case 'head':
				$_SERVER['REQUEST_METHOD'] = 'HEAD';
				break;
			default: // Builder editor and preview switches.
				$_GET[ $case ] = '1';
		}
		$this->assertFalse( OutputBuffer::shouldBuffer() );
	}

	/** @return array<string,array{0:string}> */
	public static function skipped(): array {
		$cases = array( 'is_admin', 'ajax', 'cron', 'feed', 'robots', 'sitemap_query', 'sitemap_path', 'sitemap_index_path', 'preview', 'customize_preview', 'json_request', 'head', 'elementor-preview', 'et_fb', 'fl_builder', 'bricks', 'ct_builder' );
		return array_combine( $cases, array_map( static fn( string $c ): array => array( $c ), $cases ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_skips_rest_requests(): void {
		define( 'REST_REQUEST', true );
		$this->go_to( '/' );
		$this->assertFalse( OutputBuffer::shouldBuffer() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_skips_wp_cli(): void {
		define( 'WP_CLI', true );
		$this->go_to( '/' );
		$this->assertFalse( OutputBuffer::shouldBuffer() );
	}

	// ---------- callback in WordPress ----------

	public function test_end_to_end_rewrites_attachment_image(): void {
		$file = DIR_TESTDATA . '/images/canola.jpg';
		$id   = self::factory()->attachment->create_upload_object( $file );
		$this->assertGreaterThan( 0, $id );
		$path = get_attached_file( $id );
		file_put_contents( $path . '.webp', 'webp' ); // The converted sibling.
		$this->cleanup[] = $path . '.webp';
		$post            = self::factory()->post->create_and_get( array( 'post_content' => wp_get_attachment_image( $id, 'full' ) ) );

		$this->go_to( get_permalink( $post ) );
		$html = $this->render( '<html><body>' . apply_filters( 'the_content', $post->post_content ) . '</body></html>' );

		$this->assertStringContainsString( basename( $path ) . '.webp', $html );
		$this->assertStringNotContainsString( basename( $path ) . '"', $html );
		wp_delete_attachment( $id, true );
	}

	public function test_callback_adds_no_database_queries(): void {
		global $wpdb;
		$img = $this->makeConvertedImage( 'noquery.jpg' );
		$this->go_to( '/' );
		wp_get_upload_dir(); // Warm the options the way any page render already has.
		$before = $wpdb->num_queries;
		$html   = $this->render( '<html><body><img src="' . $img . '" srcset="' . $img . ' 300w" sizes="100vw"><div style="background-image:url(' . $img . ')"></div></body></html>' );
		$this->assertSame( $before, $wpdb->num_queries, 'No bare image: no lookup.' );
		$this->assertStringContainsString( 'noquery.jpg.webp', $html );
	}

	public function test_bare_uploads_image_adds_at_most_one_query(): void {
		global $wpdb;
		$img = $this->makeConvertedImage( 'onequery.jpg' );
		$this->go_to( '/' );
		wp_get_upload_dir();
		$before = $wpdb->num_queries;
		$html   = $this->render( '<html><body><img src="' . $img . '"><img src="' . $img . '"></body></html>' );
		$this->assertSame( 1, $wpdb->num_queries - $before, 'The attachment lookup is one query, however many bare images.' );
		$this->assertStringContainsString( 'onequery.jpg.webp', $html );
		$before = $wpdb->num_queries;
		$this->render( '<html><body><img src="' . $img . '"><img src="' . $img . '"></body></html>' );
		$this->assertSame( 0, $wpdb->num_queries - $before, 'The second page is served from the object cache.' );
	}

	public function test_avif_on_wraps_images_with_no_database_queries(): void {
		global $wpdb;
		if ( ! \Image2WebP\Encoder\Capabilities::cached()->supports( \Image2WebP\Format::Avif ) ) {
			$this->markTestSkipped( 'This server cannot write AVIF.' );
		}
		$img = $this->makeConvertedImage( 'avifquery.jpg', true );
		( new \Image2WebP\Settings() )->setAvif( true );
		$this->go_to( '/' );
		wp_get_upload_dir();
		$before = $wpdb->num_queries;
		$html   = $this->render( '<html><body><img src="' . $img . '" srcset="' . $img . ' 300w" sizes="100vw"><div style="background-image:url(' . $img . ')"></div></body></html>' );
		$this->assertSame( $before, $wpdb->num_queries );
		$this->assertStringContainsString( '<picture style="display:contents"><source type="image/avif" srcset="' . $img . '.avif 300w" sizes="100vw"><img src="' . $img . '.webp"', $html );
		$this->assertStringContainsString( ';background-image:image-set(', $html );
	}

	public function test_avif_off_adds_no_picture_markup(): void {
		$img = $this->makeConvertedImage( 'avifoff.jpg', true );
		( new \Image2WebP\Settings() )->setAvif( false );
		$html = $this->render( '<html><body><img src="' . $img . '"></body></html>' );
		$this->assertStringNotContainsString( '<picture', $html );
		$this->assertStringContainsString( 'avifoff.jpg.webp', $html );
	}

	public function test_avif_option_is_autoloaded(): void {
		( new \Image2WebP\Settings() )->setAvif( true );
		wp_cache_delete( 'alloptions', 'options' );
		$this->assertArrayHasKey( \Image2WebP\Settings::AVIF, wp_load_alloptions( true ) );
		( new \Image2WebP\Settings() )->setAvif( false );
		wp_cache_delete( 'alloptions', 'options' );
		$this->assertArrayHasKey( \Image2WebP\Settings::AVIF, wp_load_alloptions( true ), 'Off is stored as a value too, so the read is a cache hit.' );
	}

	public function test_set_avif_repairs_a_row_stored_without_autoload(): void {
		global $wpdb;
		update_option( \Image2WebP\Settings::AVIF, '1', false );
		wp_cache_delete( 'alloptions', 'options' );
		$this->assertSame( 'off', $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", \Image2WebP\Settings::AVIF ) ) );
		$settings = new \Image2WebP\Settings();
		$this->assertFalse( $settings->avif(), 'A non-autoloaded row reads as off.' );
		$settings->setAvif( true );
		wp_cache_delete( 'alloptions', 'options' );
		$this->assertTrue( ( new \Image2WebP\Settings() )->avif() );
	}

	public function test_skip_url_filter_keeps_chosen_urls_and_memo_stays_correct(): void {
		$keep = $this->makeConvertedImage( 'keep-me.jpg' );
		$swap = $this->makeConvertedImage( 'swap-me.jpg' );
		$seen = array();
		add_filter(
			'i2w_skip_url',
			static function ( $skip, $url ) use ( &$seen ) {
				$seen[] = $url;
				return $skip || str_contains( $url, 'keep-me' );
			},
			10,
			2
		);
		$page = '<html><body><img src="' . $keep . '"><img src="' . $swap . '"><img src="' . $keep . '"><img src="' . $swap . '"></body></html>';
		$out  = $this->render( $page );

		$this->assertSame( 2, substr_count( $out, 'keep-me.jpg"' ) );
		$this->assertSame( 0, substr_count( $out, 'keep-me.jpg.webp' ) );
		$this->assertSame( 2, substr_count( $out, 'swap-me.jpg.webp' ) );
		$this->assertSame( array( $keep, $swap ), $seen, 'Each distinct URL is asked about once, unescaped.' );
	}

	// ---------- the buffer itself (separate PHP processes, so real headers and fatals) ----------

	public function test_callback_ignores_non_html(): void {
		$out = $this->run_php( 'header("Content-Type: application/json"); echo "{\"a\":\"<html>\"}";' );
		$this->assertSame( '{"a":"<html>"}', $out );
		$this->assertStringNotContainsString( 'MARK', $this->run_php( 'header("Content-Type: application/xml"); echo "<html>";' ) );
		$this->assertStringNotContainsString( 'MARK', $this->run_php( 'header("Content-Type: text/plain"); echo "<html>";' ) );
	}

	public function test_content_type_check_is_case_insensitive_and_allows_charset(): void {
		foreach ( array( 'text/html', 'text/html; charset=UTF-8', 'TEXT/HTML;charset=utf-8', 'Text/Html ; charset=iso-8859-1', 'application/xhtml+xml' ) as $type ) {
			$this->assertStringContainsString( 'MARK', $this->run_php( 'header(' . var_export( 'Content-Type: ' . $type, true ) . '); echo "<html>";' ), $type );
		}
		$this->assertStringContainsString( 'MARK', $this->run_php( 'echo "<HTML>";' ), 'No header yet means WordPress default (HTML).' );
	}

	public function test_callback_ignores_fragments_and_headerless_xml(): void {
		$this->assertSame( '<p>frag</p>', $this->run_php( 'echo "<p>frag</p>";' ) );
		$this->assertStringNotContainsString( 'MARK', $this->run_php( 'echo "<?xml version=\"1.0\"?><rss><html/></rss>";' ) );
	}

	public function test_stray_ob_flush_mid_template_still_gets_the_page_processed(): void {
		$out = $this->run_php( 'echo "<html>a"; @ob_flush(); echo "b</html>";' );
		$this->assertSame( '<html>ab</html>MARK', $out );
	}

	public function test_a_flush_that_does_get_through_leaves_the_rest_of_the_page_unprocessed(): void {
		$out = $this->run_php( 'OutputBuffer::callback("<html>a", PHP_OUTPUT_HANDLER_FLUSH); echo "b</html>";' );
		$this->assertStringNotContainsString( 'MARK', $out );
		$this->assertStringContainsString( 'b</html>', $out );
	}

	public function test_an_earlier_non_fatal_error_does_not_stop_processing(): void {
		$out = $this->run_php( '@$undefined; trigger_error("x", E_USER_WARNING); echo "<html>ok</html>";' );
		$this->assertStringEndsWith( 'MARK', $out );
		$this->assertStringContainsString( '<html>ok</html>', $out );
	}

	public function test_ob_clean_is_ignored_and_the_rest_is_processed(): void {
		$out = $this->run_php( 'echo "junk"; ob_clean(); echo "<html>ok</html>";' );
		$this->assertSame( '<html>ok</html>MARK', $out );
	}

	public function test_fatal_mid_render_still_sends_the_page_unprocessed(): void {
		$out = $this->run_php( 'echo "<html><body>half"; i2w_no_such_function();', true );
		$this->assertStringContainsString( '<html><body>half', $out );
		$this->assertStringContainsString( 'i2w_no_such_function', $out );
		$this->assertStringNotContainsString( 'MARK', $out );
	}

	public function test_a_failing_pipeline_sends_the_page_and_logs_once(): void {
		$log = tempnam( sys_get_temp_dir(), 'i2wlog' );
		$out = $this->run_php(
			'ini_set("error_log", ' . var_export( $log, true ) . ');'
			. ' echo "<html>x</html>";'
			. ' OutputBuffer::callback("<html>x</html>", PHP_OUTPUT_HANDLER_FINAL);'
			. ' OutputBuffer::callback("<html>x</html>", PHP_OUTPUT_HANDLER_FINAL);',
			false,
			true
		);
		$lines = array_filter( explode( "\n", (string) file_get_contents( $log ) ) );
		unlink( $log );
		$this->assertSame( '<html>x</html>', $out );
		$this->assertCount( 1, $lines );
		$this->assertStringContainsString( 'RuntimeException: stage failed', current( $lines ) );
	}

	// ---------- helpers ----------

	/** Pushes a page through a real buffer started with the production pipeline. */
	private function render( string $html ): string {
		ob_start();
		OutputBuffer::start( Plugin::build_pipeline() );
		echo $html; // phpcs:ignore
		ob_end_flush();
		return (string) ob_get_clean();
	}

	/** Creates uploads/i2w-test/$name and its .webp sibling; returns the file URL. */
	private function makeConvertedImage( string $name, bool $avif = false ): string {
		$u   = wp_get_upload_dir();
		$dir = $u['basedir'] . '/i2w-test';
		wp_mkdir_p( $dir );
		file_put_contents( $dir . '/' . $name, 'x' );
		file_put_contents( $dir . '/' . $name . '.webp', 'x' );
		array_push( $this->cleanup, $dir, $dir . '/' . $name, $dir . '/' . $name . '.webp' );
		if ( $avif ) {
			file_put_contents( $dir . '/' . $name . '.avif', 'x' );
			$this->cleanup[] = $dir . '/' . $name . '.avif';
		}
		return $u['baseurl'] . '/i2w-test/' . $name;
	}

	/**
	 * Runs $body on a PHP built-in web server (so headers, flushes and fatals are real) with the
	 * output buffer started. The pipeline's only stage appends MARK, or throws when $failing.
	 */
	private function run_php( string $body, bool $show_errors = false, bool $failing = false ): string {
		$autoload = dirname( __DIR__, 3 ) . '/src/autoload.php';
		$stage    = $failing
			? 'throw new RuntimeException("stage failed");'
			: 'return $h . "MARK";';
		$script   = "<?php\n"
			. 'use Image2WebP\\Delivery\\{OutputBuffer, Pipeline, Stage};' . "\n"
			. 'require ' . var_export( $autoload, true ) . ";\n"
			. 'ini_set("display_errors", ' . var_export( $show_errors ? '1' : '0', true ) . '); ini_set("html_errors", "0");' . "\n"
			. '$p = new Pipeline(); $p->add(new class implements Stage { public function apply(string $h): string { ' . $stage . ' } }, 1);' . "\n"
			. "OutputBuffer::start(\$p);\n"
			. $body . "\n";
		$name     = 'case' . ( ++self::$scripts ) . '.php';
		file_put_contents( self::$docroot . '/' . $name, $script );
		$body = @file_get_contents( 'http://127.0.0.1:' . self::$port . '/' . $name, false, stream_context_create( array( 'http' => array( 'ignore_errors' => true ) ) ) ); // phpcs:ignore
		$this->assertNotFalse( $body, 'The built-in web server answered.' );
		return $body;
	}

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		self::$docroot = sys_get_temp_dir() . '/i2w-ob-' . bin2hex( random_bytes( 4 ) );
		mkdir( self::$docroot );
		$probe      = stream_socket_server( 'tcp://127.0.0.1:0' );
		self::$port = (int) substr( (string) strrchr( (string) stream_socket_get_name( $probe, false ), ':' ), 1 );
		fclose( $probe );
		self::$server = proc_open(
			array( PHP_BINARY, '-S', '127.0.0.1:' . self::$port, '-t', self::$docroot ),
			array( 0 => array( 'file', '/dev/null', 'r' ), 1 => array( 'file', '/dev/null', 'w' ), 2 => array( 'file', '/dev/null', 'w' ) ),
			$pipes
		);
		for ( $i = 0; $i < 50; $i++ ) {
			$c = @fsockopen( '127.0.0.1', self::$port ); // phpcs:ignore
			if ( $c ) {
				fclose( $c );
				break;
			}
			usleep( 100000 );
		}
	}

	public static function tear_down_after_class(): void {
		if ( is_resource( self::$server ) ) {
			proc_terminate( self::$server );
			proc_close( self::$server );
		}
		array_map( 'unlink', glob( self::$docroot . '/*.php' ) ?: array() );
		@rmdir( self::$docroot ); // phpcs:ignore
		parent::tear_down_after_class();
	}
}
