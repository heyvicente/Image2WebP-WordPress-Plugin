<?php
/**
 * One output buffer per front-end HTML page; runs the pipeline when the page is complete.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Delivery;

final class OutputBuffer {

	/** Query-string switches that mean "a page builder editor or preview is showing". */
	private const BUILDER_PARAMS = array( 'elementor-preview', 'et_fb', 'fl_builder', 'bricks', 'ct_builder' );

	private const FATAL = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

	private static ?Pipeline $pipeline = null;
	private static bool $partial       = false;
	private static bool $logged        = false;

	/** True for a front-end page request that may produce HTML. Pausing conversion does not matter here. */
	public static function shouldBuffer(): bool {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || wp_is_json_request() ) {
			return false;
		}
		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return false;
		}
		if ( 'HEAD' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared only.
			return false;
		}
		if ( is_feed() || is_robots() || is_favicon() || is_preview() || is_customize_preview() || self::isSitemap() ) {
			return false;
		}
		foreach ( self::BUILDER_PARAMS as $param ) {
			if ( isset( $_GET[ $param ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence check only.
				return false;
			}
		}
		return true;
	}

	/** Starts the buffer. Does nothing if ours is already running. */
	public static function start( Pipeline $pipeline ): void {
		if ( in_array( self::class . '::callback', ob_list_handlers(), true ) ) {
			return;
		}
		self::$pipeline = $pipeline;
		self::$partial  = false;
		self::$logged   = false;
		// Not flushable, as core does for its template buffer: a stray ob_flush() fails and the whole page is
		// still processed. Still silently off (the pass-through below is the fallback): a shutdown loop that
		// ob_get_clean()s every level, and ob_gzhandler (or a cache) nested inside ours flushing early.
		ob_start( array( self::class, 'callback' ), 0, PHP_OUTPUT_HANDLER_STDFLAGS ^ PHP_OUTPUT_HANDLER_FLUSHABLE );
	}

	/**
	 * Output handler. Only the final flush of an untouched buffer is processed.
	 *
	 * If anything else already flushed part of the page (ob_flush, a streaming plugin),
	 * that part is gone and the rest is partial HTML, so the whole request passes
	 * through unmodified. Cleans (ob_clean) discard the buffer, so they are ignored.
	 */
	public static function callback( string $buffer, int $phase ): string {
		if ( ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) !== 0 ) {
			return $buffer;
		}
		if ( ( $phase & PHP_OUTPUT_HANDLER_FINAL ) === 0 ) {
			self::$partial = true;
			return $buffer;
		}
		if ( self::$partial || null === self::$pipeline || '' === $buffer ) {
			return $buffer;
		}
		try {
			if ( ! self::isHtmlResponse( $buffer ) || self::diedWithFatal() ) {
				return $buffer;
			}
			$out   = self::$pipeline->process( $buffer );
			$error = self::$pipeline->lastError();
			if ( null !== $error ) {
				self::log( $error );
			}
			return $out;
		} catch ( \Throwable $e ) {
			self::log( $e );
			return $buffer;
		}
	}

	private static function isHtmlResponse( string $buffer ): bool {
		$type = null;
		foreach ( headers_list() as $header ) {
			if ( 0 === stripos( $header, 'content-type:' ) ) {
				$type = trim( substr( $header, 13 ) ); // The last one wins, as it does when sent.
			}
		}
		if ( null !== $type && ! preg_match( '~^(?:text/html|application/xhtml\+xml)\s*(?:;|$)~i', $type ) ) {
			return false;
		}
		// Header-less XML (feeds, sitemaps) and fragments are left alone.
		return 1 !== preg_match( '~^\s*<\?xml~i', $buffer ) && false !== stripos( $buffer, '<html' );
	}

	/** After a fatal error PHP flushes whatever was rendered; that page is cut short, so leave it. */
	private static function diedWithFatal(): bool {
		$error = error_get_last();
		return null !== $error && ( $error['type'] & self::FATAL ) !== 0;
	}

	private static function isSitemap(): bool {
		if ( '' !== (string) get_query_var( 'sitemap' ) || '' !== (string) get_query_var( 'sitemap-stylesheet' ) ) {
			return true;
		}
		$uri  = (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- only matched against a pattern.
		return 1 === preg_match( '~/(?:wp-sitemap[^/]*\.(?:xml|xsl)|[^/]*sitemap[^/]*\.xml)$~i', $uri );
	}

	/** One log line per request, however many times it fails. */
	private static function log( \Throwable $e ): void {
		if ( self::$logged ) {
			return;
		}
		self::$logged = true;
		error_log( 'Image2WebP: page output left unchanged: ' . get_class( $e ) . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}
