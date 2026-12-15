<?php
/**
 * Maps an uploads image URL to the URL of its converted sibling file.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Delivery;

use Image2WebP\Format;

/**
 * Pure: no WordPress calls. Only ever looks at files inside the base directory.
 */
final class SiblingResolver {

	private string $host;
	private string $port;
	private string $basePath;
	private string $baseDir;
	private ?string $realBase = null;

	/** @var list<string> The uploads URL as it is usually written: https, http and protocol-relative. */
	private array $prefixes = array();

	/** @var array<string,?string> */
	private array $memo = array();

	public function __construct( string $baseUrl, string $baseDir ) {
		$parts          = parse_url( $baseUrl );
		$this->host     = strtolower( (string) ( $parts['host'] ?? '' ) );
		$this->port     = isset( $parts['port'] ) ? (string) $parts['port'] : '';
		$this->basePath = rtrim( (string) ( $parts['path'] ?? '' ), '/' );
		$this->baseDir  = rtrim( $baseDir, '/\\' );
		if ( '' !== $this->host && ! preg_match( '~[/:?#@\s]~', $this->host ) ) {
			$authority = '//' . $this->host . ( '' === $this->port ? '' : ':' . $this->port ) . $this->basePath . '/';
			// Only an ASCII lower-case host is compared byte for byte; the full parse lower-cases the URL's host.
			$this->prefixes = array( 'https:' . $authority, 'http:' . $authority, $authority );
		}
	}

	/**
	 * Sibling URL in the same form as the input (scheme, escaping, query), or null.
	 */
	public function sibling( string $url, Format $f ): ?string {
		$key = $f->value . "\0" . $url;
		if ( ! array_key_exists( $key, $this->memo ) ) {
			$this->memo[ $key ] = $this->resolve( $url, $f );
		}
		return $this->memo[ $key ];
	}

	/** @var array<string,array{0:string,1:string,2:string}|null> URL without query => [real folder, file name, lower-cased rel path], or null. */
	private array $parsed = array();

	private function resolve( string $url, Format $f ): ?string {
		$cut  = strcspn( $url, '?#' );
		$main = substr( $url, 0, $cut );
		// The URL is parsed and its folder resolved once, whatever the format: AVIF and WebP share the work.
		if ( ! array_key_exists( $main, $this->parsed ) ) {
			$this->parsed[ $main ] = $this->parse( $main );
		}
		$parsed = $this->parsed[ $main ];
		if ( null === $parsed ) {
			return null;
		}
		$ext = $f->extension();
		if ( str_ends_with( $parsed[2], '.' . $ext ) ) {
			return null;
		}
		$path = $parsed[0] . DIRECTORY_SEPARATOR . $parsed[1] . '.' . $ext;
		if ( is_link( $path ) || ! is_file( $path ) ) { // A symlinked sibling could point outside the uploads folder.
			return null;
		}
		return $main . '.' . $ext . substr( $url, $cut );
	}

	/**
	 * The real folder and file name of an uploads URL (no query), or null when it is not one, or its folder is
	 * missing or resolves outside the base directory.
	 *
	 * @return array{0:string,1:string,2:string}|null
	 */
	private function parse( string $main ): ?array {
		// Fast path: the URL starts with the uploads URL exactly as configured (the usual case). Anything else,
		// an upper-case host or JSON-escaped slashes, takes the full parse, which accepts the same URLs.
		$rel = null;
		foreach ( $this->prefixes as $prefix ) {
			if ( str_starts_with( $main, $prefix ) ) {
				$rel = str_replace( '\\/', '/', substr( $main, strlen( $prefix ) ) ); // As the full parse unescapes it.
				break;
			}
		}
		if ( null === $rel ) {
			$plain = str_replace( '\\/', '/', $main );
			if ( ! preg_match( '~^(?:https?:)?//([^/:?#@\s]+)(?::(\d+))?(/.*)?$~is', $plain, $m ) ) {
				return null;
			}
			if ( strtolower( $m[1] ) !== $this->host || ( $m[2] ?? '' ) !== $this->port ) {
				return null;
			}
			$path   = $m[3] ?? '';
			$prefix = $this->basePath . '/';
			if ( ! str_starts_with( $path, $prefix ) ) {
				return null;
			}
			$rel = substr( $path, strlen( $prefix ) );
		}
		$rel = str_contains( $rel, '%' ) ? rawurldecode( $rel ) : $rel;
		if ( '' === $rel || str_contains( $rel, "\0" ) || str_contains( $rel, '\\' ) ) {
			return null;
		}
		$walk = '/' . $rel . '/';
		if ( str_contains( $walk, '/./' ) || str_contains( $walk, '/../' ) ) {
			return null; // A "." or ".." path segment.
		}
		// The directory is resolved once (memoised); only the file itself costs stat calls per URL. A stand-in
		// extension gives the same folder and name as the sibling file would (rel + "." + extension).
		$file = $rel . '.x';
		$dir  = $this->realDir( dirname( $file ) );
		if ( null === $dir ) {
			return null;
		}
		return array( $dir, substr( basename( $file ), 0, -2 ), strtolower( $rel ) );
	}

	/** @var array<string,?string> */
	private array $dirs = array();

	/** Real path of a folder under the base directory, or null when it is missing or resolves outside it. */
	private function realDir( string $relDir ): ?string {
		if ( array_key_exists( $relDir, $this->dirs ) ) {
			return $this->dirs[ $relDir ];
		}
		$base = $this->realBase();
		$dir  = null;
		if ( null !== $base ) {
			$real = '.' === $relDir ? $base : @realpath( $this->baseDir . '/' . $relDir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing folder is the normal case.
			if ( false !== $real && ( $real === $base || str_starts_with( $real, $base . DIRECTORY_SEPARATOR ) ) && is_dir( $real ) ) {
				$dir = $real;
			}
		}
		$this->dirs[ $relDir ] = $dir;
		return $dir;
	}

	private function realBase(): ?string {
		if ( null === $this->realBase ) {
			$real           = @realpath( $this->baseDir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$this->realBase = false === $real ? '' : rtrim( $real, '/\\' );
		}
		return '' === $this->realBase ? null : $this->realBase;
	}
}
