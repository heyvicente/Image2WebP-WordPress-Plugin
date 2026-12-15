<?php
/**
 * Shields tags that must keep their original image URLs from the rewriter.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Delivery;

/**
 * Pure: no WordPress calls. Protected tags are swapped for placeholders that
 * carry a per-call random token, so text already in the page can never collide.
 */
final class Exclusions {

	private const VOID           = array( 'img', 'source', 'input', 'br', 'hr', 'meta', 'link', 'area', 'embed', 'wbr', 'track', 'col', 'base', 'param' );
	// Per-element cap equals the page budget: the walk counts every tag, so a
	// smaller cap silently un-protects large skipped sections (galleries).
	private const MAX_SCAN_TAGS  = 5000;
	private const PAGE_SCAN_TAGS = 5000;
	private const MAX_SCAN_BYTES = 524288;

	// A tag with quote-aware attributes, so a ">" inside an attribute value does not end it early.
	private const TAG = '<[a-z][^\s>/]*+(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>';

	/** Tags still allowed to be scanned for close tags on this page. */
	private int $tagBudget = 0;

	/**
	 * @return array{0: string, 1: array<string,string>} Protected HTML and placeholder => original tag.
	 */
	public function protect( string $html ): array {
		$meta = false !== stripos( $html, 'og:image' ) || false !== stripos( $html, 'twitter:image' ) || false !== stripos( $html, 'icon' ) || false !== stripos( $html, 'msapplication-TileImage' );
		$skip = false !== stripos( $html, 'i2w-skip' );
		if ( ! $meta && ! $skip ) {
			return array( $html, array() );
		}

		$saved = array();
		do {
			$token = bin2hex( random_bytes( 6 ) );
		} while ( str_contains( $html, $token ) );

		$stash = static function ( string $tag ) use ( &$saved, $token ): string {
			$placeholder           = '<!--i2w:' . $token . '-' . count( $saved ) . '-->';
			$saved[ $placeholder ] = $tag;
			return $placeholder;
		};

		// Skip pass first: a skipped subtree may contain meta/icon tags, and those
		// placeholders must not end up nested inside an already-saved span.
		if ( $skip ) {
			$this->tagBudget = self::PAGE_SCAN_TAGS;
			$html            = $this->protectSkipped( $html, $stash );
		}
		if ( $meta ) {
			$html = $this->replace(
				'~<(?:meta|link)(?=[\s/>])(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>~i',
				fn( array $m ): string => $this->isMetaOrIcon( $m[0] ) ? $stash( $m[0] ) : $m[0],
				$html
			);
		}
		return array( $html, $saved );
	}

	/**
	 * Stash every element marked to skip, together with its whole subtree.
	 *
	 * No HTML parser: void and self-closed tags are stashed alone; others are
	 * followed to their matching close tag by counting same-name tags. If there is
	 * no close tag within the bound, only the opening tag is protected.
	 *
	 * Backgrounds that Elementor writes into its post CSS file are not covered here
	 * (the stylesheet shadowing stage handles those).
	 */
	private function protectSkipped( string $html, \Closure $stash ): string {
		$out    = '';
		$offset = 0;
		$last   = 0;
		while ( preg_match( '~' . self::TAG . '~i', $html, $m, PREG_OFFSET_CAPTURE, $offset ) ) {
			$tag   = $m[0][0];
			$start = $m[0][1];
			$end   = $start + strlen( $tag );
			if ( ! $this->isSkipped( $tag ) ) {
				$offset = $end;
				continue;
			}
			$span = $end;
			if ( ! str_ends_with( $tag, '/>' ) && preg_match( '~^<([a-z][^\s>/]*)~i', $tag, $n ) && ! in_array( strtolower( $n[1] ), self::VOID, true ) ) {
				$span = $this->findClose( $html, $n[1], $end ) ?? $end;
			}
			$out   .= substr( $html, $last, $start - $last ) . $stash( substr( $html, $start, $span - $start ) );
			$last   = $span;
			$offset = $span;
		}
		return $out . substr( $html, $last );
	}

	/**
	 * Offset just after the close tag matching an open tag that ends at $from, or null.
	 *
	 * Every tag is consumed whole (quote-aware), so a "</div>" inside an attribute
	 * value never counts. Comments and script/style bodies are stepped over. Scanning
	 * stops at a per-element bound and at the page-wide tag budget.
	 */
	private function findClose( string $html, string $name, int $from ): ?int {
		$want  = strtolower( $name );
		$depth = 1;
		$pos   = $from;
		$limit = $from + self::MAX_SCAN_BYTES;
		$local = 0;
		while ( $local < self::MAX_SCAN_TAGS && $this->tagBudget > 0
			&& preg_match( '~<(?:(!--)|(/?)([a-z][^\s>/]*+))~i', $html, $m, PREG_OFFSET_CAPTURE, $pos ) ) {
			--$this->tagBudget;
			++$local;
			$at = $m[0][1];
			if ( $at > $limit ) {
				return null;
			}
			if ( -1 !== $m[1][1] ) { // Comment.
				$end = strpos( $html, '-->', $at + 4 );
				if ( false === $end ) {
					return null;
				}
				$pos = $end + 3;
				continue;
			}
			$tn    = strtolower( $m[3][0] );
			$after = $at + strlen( $m[0][0] );
			if ( ! preg_match( '~(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>~A', $html, $t, 0, $after ) ) {
				return null;
			}
			$pos     = $after + strlen( $t[0] );
			$closing = '/' === $m[2][0];
			$self    = str_ends_with( $t[0], '/>' );

			if ( ( 'script' === $tn || 'style' === $tn ) && ! $closing && ! $self ) {
				$c = stripos( $html, '</' . $tn, $pos );
				$g = false === $c ? false : strpos( $html, '>', $c );
				if ( false === $g ) {
					return null;
				}
				$pos = $g + 1;
				if ( $tn === $want && 1 === $depth ) {
					return $pos;
				}
				continue;
			}
			if ( $tn !== $want ) {
				continue;
			}
			if ( $closing ) {
				if ( 0 === --$depth ) {
					return $pos;
				}
			} elseif ( ! $self ) {
				++$depth;
			}
		}
		return null;
	}

	/**
	 * @param array<string,string> $saved
	 */
	public function restore( string $html, array $saved ): string {
		return array() === $saved ? $html : strtr( $html, $saved );
	}

	private function replace( string $pattern, \Closure $cb, string $html ): string {
		return preg_replace_callback( $pattern, $cb, $html ) ?? $html;
	}

	private function attr( string $tag, string $name ): ?string {
		if ( ! preg_match( '~[\s"\'/]' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>"\']+))~i', $tag, $m ) ) {
			return null;
		}
		return $m[1] !== '' ? $m[1] : ( ( $m[2] ?? '' ) !== '' ? $m[2] : ( $m[3] ?? '' ) );
	}

	private function isMetaOrIcon( string $tag ): bool {
		if ( 0 === stripos( $tag, '<meta' ) ) {
			foreach ( array( 'property', 'name' ) as $name ) {
				$v = $this->attr( $tag, $name );
				if ( null !== $v && preg_match( '~^\s*(?:og:image|twitter:image|msapplication-TileImage)~i', $v ) ) {
					return true;
				}
			}
			return false;
		}
		$rel = $this->attr( $tag, 'rel' );
		if ( null === $rel ) {
			return false;
		}
		foreach ( preg_split( '~\s+~', strtolower( trim( $rel ) ) ) ?: array() as $token ) {
			if ( str_ends_with( $token, 'icon' ) || str_ends_with( $token, 'icon-precomposed' ) ) {
				return true;
			}
		}
		return false;
	}

	private function isSkipped( string $tag ): bool {
		if ( false === stripos( $tag, 'i2w-skip' ) ) {
			return false;
		}
		if ( preg_match( '~[\s"\'/]data-i2w-skip(?![\w-])~i', $tag ) ) {
			return true;
		}
		$class = $this->attr( $tag, 'class' );
		return null !== $class && (bool) preg_match( '~(?<![\w-])i2w-skip(?![\w-])~i', $class );
	}
}
