<?php
/**
 * Serves WebP inside builder-generated stylesheets, through swapped shadow copies.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Delivery;

use Image2WebP\Encoder\AtomicWriter;

/**
 * Elementor, Divi and others write image URLs into static CSS files. For a local stylesheet under wp-content
 * that references convertible uploads images, a copy with the URLs swapped lives in the shadow folder, named
 * by source path, modification time and Generation, so it refreshes by itself. A stylesheet with nothing to
 * swap gets an empty ".none" marker file in the same place, so that decision costs a stat, not a read.
 *
 * Warm path per link: one stat of the source and one or two of the shadow or marker. No file is read and no
 * database query is made. Never throws; anything it cannot handle leaves the link as it was.
 */
final class StylesheetShadow implements Stage {

	/** New stylesheets analysed per request; the rest wait for later requests. */
	private const MAX_NEW_PER_REQUEST = 3;
	private const MAX_BYTES           = 2097152;
	private const KEEP_SECONDS        = 604800;
	private const KEEP_NEWEST         = 5;

	private const TAG  = '~<link(?=[\s/>])(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>~i';
	private const ATTR = '~([^\s"\'<>/=]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+)))?~';
	// Comments and quoted strings first (left untouched), then @import, image-set() with bare strings, and url().
	private const CSS_URL = '~/\*(?:[^*]|\*(?!/))*+(?:\*/|$)'
		. '|@import\s*(["\'])((?:[^"\'\\\\\n]|\\\\[0-9a-f]{1,6}\s?|\\\\.)*)\1'
		. '|(?:-webkit-)?image-set\(((?:[^()"\']++|"(?:[^"\\\\\n]|\\\\.)*+"|\'(?:[^\'\\\\\n]|\\\\.)*+\'|url\((?:[^)"\']++|"(?:[^"\\\\\n]|\\\\.)*+"|\'(?:[^\'\\\\\n]|\\\\.)*+\')*+\))*+)\)'
		. '|url\(\s*(?:"((?:[^"\\\\\n]|\\\\[0-9a-f]{1,6}\s?|\\\\.)*)"|\'((?:[^\'\\\\\n]|\\\\[0-9a-f]{1,6}\s?|\\\\.)*)\'|((?:[^)\s"\'\\\\]|\\\\[0-9a-f]{1,6}\s?|\\\\.)*))\s*\)'
		. '|"(?:[^"\\\\\n]|\\\\.)*+"|\'(?:[^\'\\\\\n]|\\\\.)*+\'~is';

	private string $host;
	private string $port;
	private string $path;
	private string $origin;
	private string $contentDir;
	private string $uploadsPath = '';
	private string $uploadsDir  = '';
	private ?bool $writable     = null;
	private string $shadowDir;
	private string $pluginDir;
	private int $budget = self::MAX_NEW_PER_REQUEST;
	private ?int $generationValue = null;

	/** @var array<string,?string> href => shadow file name. */
	private array $hrefMemo = array();

	/**
	 * @param \Closure|null $generation fn(): int, the shadow-name counter; defaults to Generation::current().
	 */
	public function __construct(
		private UrlRewriter $rewriter,
		string $contentUrl,
		string $contentDir,
		string $shadowDir,
		private string $shadowUrl,
		private ?\Closure $generation = null,
		?string $pluginDir = null,
		?string $uploadsUrl = null,
		?string $uploadsDir = null
	) {
		$parts            = parse_url( $contentUrl );
		$this->host       = strtolower( (string) ( $parts['host'] ?? '' ) );
		$this->port       = isset( $parts['port'] ) ? (string) $parts['port'] : '';
		$this->path       = rtrim( (string) ( $parts['path'] ?? '' ), '/' );
		$this->origin     = (string) ( $parts['scheme'] ?? 'https' ) . '://' . $this->host . ( '' !== $this->port ? ':' . $this->port : '' );
		$this->contentDir = rtrim( $contentDir, '/\\' );
		$this->shadowDir  = rtrim( $shadowDir, '/\\' );
		$pluginDir        = rtrim( $pluginDir ?? dirname( __DIR__, 2 ), '/\\' );
		// Only meaningful when the plugin lives inside the content folder (a checkout that holds WordPress would exclude everything).
		$this->pluginDir = str_starts_with( $pluginDir, $this->contentDir . '/' ) ? $pluginDir : '';
		$this->shadowUrl  = rtrim( $shadowUrl, '/' );
		if ( null !== $uploadsUrl && null !== $uploadsDir ) {
			$this->uploadsPath = rtrim( (string) ( parse_url( $uploadsUrl )['path'] ?? '' ), '/' );
			$this->uploadsDir  = rtrim( $uploadsDir, '/\\' );
		}
	}

	public function apply( string $html ): string {
		if ( '' === $this->host || false === stripos( $html, '<link' ) ) {
			return $html;
		}
		$out = preg_replace_callback(
			self::TAG,
			fn( array $m ): string => $this->tag( $m[0] ),
			$html
		);
		return $out ?? $html;
	}

	/** Shadow URL for a stylesheet href (original query kept), or null when the link should stay as it is. */
	public function shadowFor( string $href ): ?string {
		$name = $this->shadowName( $href );
		return null === $name ? null : $this->shadowUrl . '/' . $name . substr( $href, strcspn( $href, '?#' ) );
	}

	private function tag( string $tag ): string {
		if ( ! preg_match_all( self::ATTR, substr( $tag, 5 ), $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return $tag;
		}
		$rel  = '';
		$as   = '';
		$href = null;
		foreach ( $found as $a ) {
			$name = strtolower( $a[1][0] );
			if ( 'integrity' === $name ) {
				return $tag; // A hash of the original file: the copy would fail it.
			}
			if ( 'rel' !== $name && 'as' !== $name && 'href' !== $name ) {
				continue;
			}
			$at = null;
			foreach ( array( 2, 3, 4 ) as $g ) {
				if ( isset( $a[ $g ] ) && $a[ $g ][1] >= 0 ) {
					$at = $a[ $g ];
					break;
				}
			}
			if ( null === $at ) {
				continue;
			}
			if ( 'rel' === $name ) {
				$rel = strtolower( $at[0] );
			} elseif ( 'as' === $name ) {
				$as = strtolower( trim( $at[0] ) );
			} elseif ( null === $href ) {
				$href = array( $at[0], $at[1] + 5 );
			}
		}
		if ( null === $href || '' === $href[0] ) {
			return $tag;
		}
		$tokens = preg_split( '~\s+~', trim( $rel ) ) ?: array();
		if ( ! in_array( 'stylesheet', $tokens, true ) && ! ( in_array( 'preload', $tokens, true ) && 'style' === $as ) ) {
			return $tag;
		}
		try {
			$new = $this->shadowFor( $href[0] );
		} catch ( \Throwable ) {
			$new = null;
		}
		return null === $new ? $tag : substr_replace( $tag, $new, $href[1], strlen( $href[0] ) );
	}

	/** File name of the shadow for an href, or null. */
	private function shadowName( string $href ): ?string {
		if ( array_key_exists( $href, $this->hrefMemo ) ) {
			return $this->hrefMemo[ $href ];
		}
		$cut  = strcspn( $href, '?#' );
		$main = html_entity_decode( substr( $href, 0, $cut ), ENT_QUOTES | ENT_HTML5 );
		$name = null;

		if ( preg_match( '~^(?:https?:)?//([^/:?#@\s]+)(?::(\d+))?(/.*)?$~is', $main, $m ) ) {
			if ( strtolower( $m[1] ) === $this->host && ( $m[2] ?? '' ) === $this->port ) {
				$name = $this->forPath( $m[3] ?? '' );
			}
		} elseif ( str_starts_with( $main, '/' ) && ! str_starts_with( $main, '//' ) ) {
			$name = $this->forPath( $main );
		}
		$this->hrefMemo[ $href ] = $name;
		return $name;
	}

	private function forPath( string $path ): ?string {
		$prefix = $this->path . '/';
		$root   = $this->contentDir;
		$urlBase = $this->path;
		if ( ! str_starts_with( $path, $prefix ) ) {
			if ( '' === $this->uploadsPath || ! str_starts_with( $path, $this->uploadsPath . '/' ) ) {
				return null;
			}
			$prefix = $this->uploadsPath . '/'; // Uploads outside the content folder (Bedrock and similar).
			$root   = $this->uploadsDir;
			$urlBase = $this->uploadsPath;
		}
		$enc = substr( $path, strlen( $prefix ) );
		$rel = rawurldecode( $enc );
		if ( '' === $rel || str_contains( $rel, "\0" ) || str_contains( $rel, '\\' ) || ! str_ends_with( strtolower( $rel ), '.css' ) ) {
			return null;
		}
		foreach ( explode( '/', $rel ) as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment || 'wp-includes' === $segment || 'wp-admin' === $segment ) {
				return null;
			}
		}
		$file = $root . '/' . $rel;
		if ( $this->excluded( $file ) ) {
			return null;
		}
		if ( array_key_exists( $file, $this->fileMemo ) ) {
			return $this->fileMemo[ $file ];
		}

		$mtime = @filemtime( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing file is the normal case.
		$name  = null;
		if ( false !== $mtime ) {
			$base = md5( $file ) . '-' . $mtime . '-' . $this->generation();
			if ( is_file( $this->shadowDir . '/' . $base . '.css' ) ) {
				$name = $base . '.css';
			} elseif ( ! is_file( $this->shadowDir . '/' . $base . '.none' ) && $this->budget > 0 && $mtime < time() - 2 ) {
				// A source changed in the last two seconds may be half written: look again on a later request.
				--$this->budget;
				$name = $this->generate( $file, $base, $urlBase . ( str_contains( $enc, '/' ) ? '/' . dirname( $enc ) : '' ) );
			}
		}
		$this->fileMemo[ $file ] = $name;
		return $name;
	}

	/** @var array<string,?string> */
	private array $fileMemo = array();

	private function excluded( string $file ): bool {
		return str_starts_with( $file, $this->shadowDir . '/' )
			|| ( '' !== $this->pluginDir && str_starts_with( $file, $this->pluginDir . '/' ) )
			|| str_contains( $file, '/plugins/image2webp/' );
	}

	private function generation(): int {
		return $this->generationValue ??= null !== $this->generation ? (int) ( $this->generation )() : Generation::current();
	}

	/** Builds the shadow (or the marker) for one source file. Returns the shadow file name or null. */
	private function generate( string $file, string $base, string $dirPath ): ?string {
		if ( ! $this->shadowDirWritable() ) {
			return null; // Before any read: a disk that cannot be written to must cost nothing.
		}
		$real  = realpath( $file );
		$roots = array_filter( array( realpath( $this->contentDir ), '' !== $this->uploadsDir ? realpath( $this->uploadsDir ) : false ) );
		if ( false === $real || ! is_file( $real ) || $this->excluded( $real ) ) {
			return null;
		}
		$inside = false;
		foreach ( $roots as $root ) {
			$inside = $inside || str_starts_with( $real, $root . DIRECTORY_SEPARATOR );
		}
		$shadowReal = realpath( $this->shadowDir );
		if ( ! $inside || ( false !== $shadowReal && str_starts_with( $real, $shadowReal . DIRECTORY_SEPARATOR ) ) ) {
			return null;
		}

		$none = $this->shadowDir . '/' . $base . '.none';
		$size = filesize( $real );
		if ( false === $size || $size > self::MAX_BYTES ) {
			return $this->mark( $file, $none );
		}
		$css = file_get_contents( $real ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		clearstatcache( true, $real );
		if ( false === $css || strlen( $css ) !== filesize( $real ) ) {
			return null; // Being written right now: try again later, without a marker.
		}

		$full    = $this->absolutize( $css, $dirPath );
		$swapped = $this->rewriter->rewrite( $full, \Image2WebP\Format::Webp );
		if ( $swapped === $full ) {
			return $this->mark( $file, $none );
		}

		$name = $base . '.css';
		try {
			AtomicWriter::write(
				$this->shadowDir . '/' . $name,
				static function ( string $tmp ) use ( $swapped ): void {
					$written = @file_put_contents( $tmp, $swapped ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
					if ( strlen( $swapped ) !== $written ) {
						throw new \RuntimeException( 'Short write.' ); // Never publish a truncated stylesheet.
					}
				}
			);
		} catch ( \Throwable ) {
			return null;
		}
		$this->prune( $file, $name );
		return $name;
	}

	/** Once per request: the shadow folder exists (with its index.php) and can be written to. */
	private function shadowDirWritable(): bool {
		if ( null === $this->writable ) {
			$this->writable = ( is_dir( $this->shadowDir ) || wp_mkdir_p( $this->shadowDir ) ) && is_writable( $this->shadowDir );
			if ( $this->writable && ! is_file( $this->shadowDir . '/index.php' ) ) {
				@file_put_contents( $this->shadowDir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}
		return $this->writable;
	}

	/** Writes the empty "nothing to swap" marker. Always returns null: the link stays as it is. */
	private function mark( string $file, string $none ): ?string {
		if ( @touch( $none ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions
			$this->prune( $file, basename( $none ) );
		}
		return null;
	}

	/**
	 * Removes this stylesheet's other shadows and markers that are over 7 days old or not among the newest
	 * five. Newer ones stay: page caches keep HTML that points at them. The file just written stays always.
	 */
	private function prune( string $file, string $keep ): void {
		$limit = time() - self::KEEP_SECONDS;
		$found = array();
		foreach ( (array) glob( $this->shadowDir . '/' . md5( $file ) . '-*' ) as $path ) {
			$name = basename( (string) $path );
			$time = preg_match( '~\.(?:css|none)$~', $name ) ? @filemtime( $path ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false !== $time ) {
				$found[ $name ] = $time;
			}
		}
		uksort(
			$found,
			static fn( string $a, string $b ): int => array( $found[ $b ], $b ) <=> array( $found[ $a ], $a )
		);
		$rank = 0;
		foreach ( $found as $name => $time ) {
			++$rank;
			if ( $name !== $keep && ( $time < $limit || $rank > self::KEEP_NEWEST ) ) {
				@unlink( $this->shadowDir . '/' . $name ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
	}

	/** Makes every relative url() and @import target absolute, because the copy lives in another folder. */
	private function absolutize( string $css, string $dirPath ): string {
		if ( false === stripos( $css, 'url(' ) && false === stripos( $css, '@import' ) && false === stripos( $css, 'image-set' ) ) {
			return $css;
		}
		$out = preg_replace_callback(
			self::CSS_URL,
			function ( array $m ) use ( $dirPath ): string {
				$first = $m[0][0];
				if ( '/' === $first || '"' === $first || "'" === $first ) {
					return $m[0]; // A comment or a plain string: never touched.
				}
				if ( '' !== ( $m[3] ?? '' ) || 'i' === strtolower( $first ) || '-' === $first ) {
					return $this->imageSet( $m[0], $m[3] ?? '', $dirPath );
				}
				if ( '' !== ( $m[1] ?? '' ) ) {
					$raw = $m[2];
				} else {
					$raw = '' !== ( $m[4] ?? '' ) ? $m[4] : ( '' !== ( $m[5] ?? '' ) ? $m[5] : ( $m[6] ?? '' ) );
				}
				$value = $this->unescape( $raw );
				$new   = $this->resolve( $value, $dirPath );
				if ( null === $new || ( $new === $value && ! str_contains( $raw, '\\' ) ) ) {
					return $m[0];
				}
				if ( '' !== ( $m[1] ?? '' ) ) {
					return '@import ' . $m[1] . addcslashes( $new, '"\'\\' ) . $m[1];
				}
				return 'url("' . addcslashes( $new, '"\\' ) . '")';
			},
			$css
		);
		return $out ?? $css;
	}

	/** image-set(): bare strings become absolute, nested url() tokens are handled as anywhere else. */
	private function imageSet( string $whole, string $inner, string $dirPath ): string {
		$open = substr( $whole, 0, (int) strpos( $whole, '(' ) + 1 );
		$new  = preg_replace_callback(
			'~url\((?:[^)"\']++|"(?:[^"\\\\\n]|\\\\.)*+"|\'(?:[^\'\\\\\n]|\\\\.)*+\')*+\)|"((?:[^"\\\\\n]|\\\\.)*+)"|\'((?:[^\'\\\\\n]|\\\\.)*+)\'~i',
			function ( array $m ) use ( $dirPath ): string {
				if ( 'u' === strtolower( $m[0][0] ) ) {
					return $this->absolutize( $m[0], $dirPath );
				}
				$raw = '' !== ( $m[1] ?? '' ) ? $m[1] : ( $m[2] ?? '' );
				$new = $this->resolve( $this->unescape( $raw ), $dirPath );
				return null === $new ? $m[0] : '"' . addcslashes( $new, '"\\' ) . '"';
			},
			$inner
		);
		return $open . ( $new ?? $inner ) . ')';
	}

	/** The absolute form of a url() value, or null to leave the token alone. */
	private function resolve( string $value, string $dirPath ): ?string {
		$value = trim( $value );
		if ( '' === $value || '#' === $value[0] || str_starts_with( $value, '//' ) || preg_match( '~[\s"\'()<>\x00-\x1f]~', $value ) ) {
			return null;
		}
		if ( preg_match( '~^([a-z][a-z0-9+.\-]*):~i', $value, $s ) ) {
			return in_array( strtolower( $s[1] ), array( 'http', 'https' ), true ) ? $value : null;
		}
		if ( '/' === $value[0] ) {
			return str_starts_with( $value, $this->path . '/' ) ? $this->origin . $value : null;
		}
		$cut  = strcspn( $value, '?#' );
		$main = substr( $value, 0, $cut );
		if ( '' === $main ) {
			return null;
		}
		$parts = array();
		foreach ( explode( '/', $dirPath . '/' . $main ) as $segment ) {
			if ( '' === $segment || '.' === $segment ) {
				continue;
			}
			if ( '..' === $segment ) {
				array_pop( $parts );
				continue;
			}
			$parts[] = $segment;
		}
		$trailing = str_ends_with( $main, '/' ) ? '/' : '';
		return $this->origin . '/' . implode( '/', $parts ) . $trailing . substr( $value, $cut );
	}

	/** CSS escapes: "\2e " and "\." forms. */
	private function unescape( string $raw ): string {
		if ( ! str_contains( $raw, '\\' ) ) {
			return $raw;
		}
		return (string) preg_replace_callback(
			'~\\\\(?:([0-9a-f]{1,6})\s?|(.))~is',
			static function ( array $m ): string {
				if ( '' !== $m[1] ) {
					$cp = hexdec( $m[1] );
					return ( 0 === $cp || $cp > 0x10FFFF || ( $cp >= 0xD800 && $cp <= 0xDFFF ) ) ? '' : (string) mb_chr( (int) $cp, 'UTF-8' );
				}
				return $m[2] ?? '';
			},
			$raw
		);
	}
}
