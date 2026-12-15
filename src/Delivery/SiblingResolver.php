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

	/** @var array<string,?string> */
	private array $memo = array();

	public function __construct( string $baseUrl, string $baseDir ) {
		$parts          = parse_url( $baseUrl );
		$this->host     = strtolower( (string) ( $parts['host'] ?? '' ) );
		$this->port     = isset( $parts['port'] ) ? (string) $parts['port'] : '';
		$this->basePath = rtrim( (string) ( $parts['path'] ?? '' ), '/' );
		$this->baseDir  = rtrim( $baseDir, '/\\' );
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

	private function resolve( string $url, Format $f ): ?string {
		$cut  = strcspn( $url, '?#' );
		$main = substr( $url, 0, $cut );
		$tail = substr( $url, $cut );
		$ext  = $f->extension();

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
		$rel = rawurldecode( substr( $path, strlen( $prefix ) ) );
		if ( '' === $rel || str_contains( $rel, "\0" ) || str_contains( $rel, '\\' ) ) {
			return null;
		}
		foreach ( explode( '/', $rel ) as $segment ) {
			if ( '.' === $segment || '..' === $segment ) {
				return null;
			}
		}
		if ( str_ends_with( strtolower( $rel ), '.' . $ext ) ) {
			return null;
		}

		// The directory is resolved once (memoised); only the file itself costs stat calls per URL.
		$file = $rel . '.' . $ext;
		$dir  = $this->realDir( dirname( $file ) );
		if ( null === $dir ) {
			return null;
		}
		$path = $dir . DIRECTORY_SEPARATOR . basename( $file );
		if ( is_link( $path ) || ! is_file( $path ) ) { // A symlinked sibling could point outside the uploads folder.
			return null;
		}
		return $main . '.' . $ext . $tail;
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
