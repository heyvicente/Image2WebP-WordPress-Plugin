<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Integration\Builders;

use Image2WebP\Plugin;

/**
 * Real front-end requests for the builder tests: the query is set up with go_to(), then WordPress's own
 * template loader runs (`template_redirect`, where the plugin starts its output buffer, then the theme's
 * template), and every buffer is flushed the way PHP does at the end of a request.
 */
trait FrontEndRequest {

	/** @var list<string> Converted copies, removed after each test. */
	private array $made = array();

	/** @var list<int> */
	private array $uploaded = array();

	/** Whether the plugin's output buffer was running when the last request's template was included. */
	private bool $buffered = false;

	private function set_up_requests( string $theme ): void {
		switch_theme( $theme );
		wp_enable_block_templates(); // What core does on `after_setup_theme` for a block theme.
		// Core's redirects end the request with exit(); a test request is always at its canonical address.
		remove_action( 'template_redirect', 'redirect_canonical' );
		remove_action( 'template_redirect', 'wp_redirect_admin_locations', 1000 );
		remove_action( 'template_redirect', 'wp_old_slug_redirect' );
		$this->wipe( wp_get_upload_dir()['basedir'] . '/image2webp/css' );
	}

	private function tear_down_requests(): void {
		remove_theme_support( 'block-templates' );
		foreach ( $this->uploaded as $id ) {
			wp_delete_attachment( $id, true );
		}
		foreach ( $this->made as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file );
			}
		}
		$this->wipe( wp_get_upload_dir()['basedir'] . '/image2webp/css' );
		$this->uploaded = array();
		$this->made     = array();
		unset( $_SERVER['REQUEST_METHOD'] );
	}

	/** The HTML a visitor receives for $url: WordPress's own template loader, as index.php runs it. */
	private function request( string $url ): string {
		self::fresh_process();
		$this->go_to( $url );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		add_filter( 'wp_using_themes', '__return_true' );
		$this->buffered = false;
		$spy            = function (): void {
			$this->buffered = in_array( \Image2WebP\Delivery\OutputBuffer::class . '::callback', ob_list_handlers(), true );
		};
		add_action( 'wp_before_include_template', $spy );
		$level = ob_get_level();
		ob_start();
		try {
			// Fires `template_redirect` (the plugin starts its buffer there, last), picks the theme's template,
			// fires `wp_before_include_template` (core starts its own template buffer, inside ours) and renders.
			require ABSPATH . WPINC . '/template-loader.php';
		} finally {
			remove_filter( 'wp_using_themes', '__return_true' );
			remove_action( 'wp_before_include_template', $spy );
			while ( ob_get_level() > $level + 1 ) {
				ob_end_flush(); // The end of the request: PHP flushes every buffer, innermost first.
			}
		}
		return (string) ob_get_clean();
	}

	/** What a new PHP process starts without: printed styles and scripts, cached objects, Elementor's documents. */
	private static function fresh_process(): void {
		unset( $GLOBALS['wp_styles'], $GLOBALS['wp_scripts'] );
		wp_cache_flush();
		if ( did_action( 'elementor/loaded' ) ) {
			$documents = new \ReflectionProperty( \Elementor\Plugin::$instance->documents, 'documents' );
			$documents->setValue( \Elementor\Plugin::$instance->documents, array() );
			( new \ReflectionProperty( \Elementor\Core\Files\CSS\Base::class, 'printed' ) )->setValue( null, array() );
		}
	}

	/** Uploads a JPEG of the given width (3:2), as the Media Library would. */
	private function upload( int $width = 1200 ): int {
		$dir  = get_temp_dir() . 'i2w-builders-' . bin2hex( random_bytes( 4 ) );
		$path = $dir . '/builder-' . bin2hex( random_bytes( 3 ) ) . '.jpg';
		mkdir( $dir );
		$src = imagecreatefromjpeg( dirname( __DIR__, 2 ) . '/fixtures/calibration/photo-large-33772.jpg' );
		imagejpeg( imagescale( $src, $width, (int) round( $width * 2 / 3 ) ), $path, 82 );
		$id = (int) self::factory()->attachment->create_upload_object( $path );
		unlink( $path );
		rmdir( $dir );
		$this->assertGreaterThan( 0, $id );
		$this->uploaded[] = $id;
		return $id;
	}

	/** Converts an attachment with the production converter, and remembers the copies it made. */
	private function convert( int $id ): void {
		$record = Plugin::make_converter()->convert( $id );
		$this->assertSame( 'done', $record->state, 'Converted: ' . (string) $record->error );
		$dir = dirname( (string) get_attached_file( $id ) );
		foreach ( glob( $dir . '/*.{webp,avif}', GLOB_BRACE ) ?: array() as $file ) {
			$this->made[] = $file;
		}
	}

	/**
	 * No uploads JPEG URL in $text (plain or JSON-escaped) that has a WebP copy on disk. JPEGs without one stay:
	 * a size whose WebP came out bigger keeps the original, and images on other sites are never touched.
	 */
	private static function assertNoConvertedJpegLeft( string $text ): void {
		$uploads = wp_get_upload_dir();
		preg_match_all( '~https?:(?:\\\\?/){2}[^"\'\s)&,]+?\.jpe?g(?![.\w])~i', $text, $m );
		$left = array();
		foreach ( $m[0] as $url ) {
			$url = str_replace( '\\/', '/', $url );
			if ( str_starts_with( $url, $uploads['baseurl'] . '/' ) && is_file( $uploads['basedir'] . substr( $url, strlen( $uploads['baseurl'] ) ) . '.webp' ) ) {
				$left[] = $url;
			}
		}
		self::assertSame( array(), $left, 'Converted images still served as JPEG.' );
	}

	private function wipe( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $items as $item ) {
			$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}
		rmdir( $dir );
	}
}
