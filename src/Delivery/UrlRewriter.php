<?php
/**
 * Swaps uploads image URLs in text for their converted siblings.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Delivery;

use Image2WebP\Format;

/**
 * Pure: no WordPress calls. Anything it cannot resolve is left exactly as it was.
 */
final class UrlRewriter {

	private string $host;
	private string $pattern;

	/** @var array<string,string> */
	private array $memo = array();

	/**
	 * @param \Closure|null $skip fn(string $url): bool, given the unescaped URL.
	 */
	public function __construct( private SiblingResolver $resolver, string $baseUrl, private ?\Closure $skip = null ) {
		$parts = parse_url( $baseUrl );
		$host  = strtolower( (string) ( $parts['host'] ?? '' ) );
		if ( isset( $parts['port'] ) ) {
			$host .= ':' . $parts['port'];
		}
		$this->host = $host;

		$slash = '(?:\\\\?/)'; // "/" or the JSON-escaped "\/".
		$path  = '';
		foreach ( explode( '/', trim( (string) ( $parts['path'] ?? '' ), '/' ) ) as $segment ) {
			if ( '' !== $segment ) {
				$path .= $slash . preg_quote( $segment, '~' );
			}
		}

		// Built once. The run of path characters is possessive (linear time, no PCRE
		// backtracking stack) and stops at quotes, spaces, parentheses, commas, ";", "&",
		// "?" and "#", so each URL in a srcset or style is matched alone. The callback
		// then requires the run to END in .jpg/.jpeg/.png, which also leaves
		// "a.jpg.webp", "a.jpg.bak" and "a.jpg/foo" untouched.
		$this->pattern = '~(?<![\w.:/\\\\@%\~-])(?:https?:)?' . $slash . $slash
			. preg_quote( $host, '~' ) . $path . $slash
			. '(?:[^\s"\'<>(),;&\\\\?#]++|\\\\/)++~i';
	}

	public function rewrite( string $text, Format $f = Format::Webp ): string {
		if ( '' === $this->host || false === stripos( $text, $this->host ) ) {
			return $text;
		}
		$out = preg_replace_callback(
			$this->pattern,
			function ( array $m ) use ( $f ): string {
				$url = $m[0];
				if ( ! preg_match( '~\.(?:jpe?g|png)$~i', $url ) ) {
					return $url;
				}
				$key = $f->value . "\0" . $url;
				if ( isset( $this->memo[ $key ] ) ) {
					return $this->memo[ $key ];
				}
				$result = $url;
				if ( null === $this->skip || ! ( $this->skip )( str_replace( '\\/', '/', $url ) ) ) {
					$result = $this->resolver->sibling( $url, $f ) ?? $url;
				}
				$this->memo[ $key ] = $result;
				return $result;
			},
			$text
		);
		return $out ?? $text; // On a PCRE error keep the page unchanged.
	}
}
