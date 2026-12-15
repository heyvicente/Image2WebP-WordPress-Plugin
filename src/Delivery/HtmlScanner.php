<?php
/**
 * Shared, bounded HTML tag scanning for the stages that edit <img> tags.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Delivery;

/**
 * Pure: no WordPress calls. Every pattern is possessive so a hostile page cannot exhaust the PCRE stack.
 */
final class HtmlScanner {

	/** Lazy-load attributes: a loader that swaps them owns the image. */
	public const LAZY = '~^data-(?:lazy-)?(?:src|srcset)$|^data-original$|^data-lazy$~i';

	// Quote-aware start tag. A "<" outside a quoted value ends the attempt at once, which keeps a page full of
	// broken tags linear instead of quadratic.
	public const TAG = '~<([a-z][^\s>/<]*+)((?:[^>"\'<]++|"[^"]*+"|\'[^\']*+\')*+)>~i';

	// Only <img> start tags match: every other tag is consumed and skipped inside the pattern, which keeps a page
	// of a thousand tags from costing a PHP call each. Same quote-aware, possessive tag shape as TAG.
	// Groups: 1 the tag name as written, 2 the attributes.
	public const IMG_TAG = '~<(?!img(?=[\s/>]))[a-z][^\s>/<]*+(?:[^>"\'<]++|"[^"]*+"|\'[^\']*+\')*+>(*SKIP)(*FAIL)|<(img)((?:[^>"\'<]++|"[^"]*+"|\'[^\']*+\')*+)>~i';

	public const ATTR = '~\G[\s/]*+([^\s"\'<>/=]++)(?:\s*+=\s*+(?:"([^"]*+)"|\'([^\']*+)\'|([^\s"\'=<>`][^\s>]*+)))?~';

	public const MAX_TAG_BYTES = 16384;

	/** Regions no stage looks into. */
	public const MASKED = 'noscript|svg|template|script|style|textarea|title|math';

	/** The same, plus <picture> (whose <img> a <source> controls). */
	public const MASKED_WITH_PICTURE = 'picture|' . self::MASKED;

	/** A random token that does not occur in $html, for placeholders. */
	public static function token( string $html ): string {
		do {
			$token = bin2hex( random_bytes( 6 ) );
		} while ( str_contains( $html, $token ) );
		return $token;
	}

	/**
	 * Swaps every masked region (and every HTML comment) for a comment placeholder.
	 *
	 * @param array<string,string> $saved Placeholder => original text.
	 * @param string               $names Alternation of element names to mask.
	 */
	public static function mask( string $html, string $token, array &$saved, string $prefix, string $names ): string {
		$out  = '';
		$last = 0;
		$n    = 0;
		foreach ( self::regions( $html, $names ) as list( $start, $end ) ) {
			$placeholder           = '<!--' . $prefix . ':' . $token . '-' . $n++ . '-->';
			$saved[ $placeholder ] = substr( $html, $start, $end - $start );
			$out                  .= substr( $html, $last, $start - $last ) . $placeholder;
			$last                  = $end;
		}
		return 0 === $last && array() === $saved ? $html : $out . substr( $html, $last );
	}

	/**
	 * Puts back what mask() swapped out, in one pass. It throws when it detects that a stage lost, copied or
	 * reordered placeholders (each must still be there, once and in order). It does not catch every move: a
	 * placeholder shifted to another spot that keeps the order goes back where it now stands.
	 *
	 * @param array<string,string> $saved Placeholder => original text, in mask() order.
	 * @throws \UnexpectedValueException When a placeholder is lost, copied or out of order.
	 */
	public static function unmask( string $work, string $token, array $saved, string $prefix ): string {
		if ( array() === $saved ) {
			return $work;
		}
		$parts = explode( '<!--' . $prefix . ':' . $token . '-', $work );
		if ( count( $parts ) !== count( $saved ) + 1 ) {
			throw new \UnexpectedValueException( 'A stage lost or copied a masked region.' );
		}
		$out = $parts[0];
		$n   = 0;
		foreach ( $saved as $text ) {
			$part = $parts[ ++$n ];
			$tail = ( $n - 1 ) . '-->';
			if ( ! str_starts_with( $part, $tail ) ) {
				throw new \UnexpectedValueException( 'A stage moved a masked region.' );
			}
			$out .= $text . substr( $part, strlen( $tail ) );
		}
		return $out;
	}

	/**
	 * The offset ranges [start, end) of the regions mask() would swap out, in page order.
	 *
	 * @param string $names Alternation of element names to mask.
	 * @return list<array{0:int,1:int}>
	 */
	public static function regions( string $html, string $names ): array {
		$ranges = array();
		$offset = 0;
		while ( preg_match( '~<(?:!--|(' . $names . ')(?=[\s/>]))~i', $html, $m, PREG_OFFSET_CAPTURE, $offset ) ) {
			$start = $m[0][1];
			if ( ! isset( $m[1] ) || -1 === $m[1][1] ) { // Comment.
				$close = strpos( $html, '-->', $start + 4 );
				$end   = false === $close ? strlen( $html ) : $close + 3;
			} else {
				$end = self::elementEnd( $html, strtolower( $m[1][0] ), $start + strlen( $m[0][0] ) );
			}
			$ranges[] = array( $start, $end );
			$offset   = $end;
		}
		return $ranges;
	}

	/** Offset just after the close tag of the element opened just before $from; the end of the page when it never closes. */
	public static function elementEnd( string $html, string $name, int $from ): int {
		$len = strlen( $html );
		// Finish the opening tag.
		if ( ! preg_match( '~(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>~A', $html, $t, 0, $from ) ) {
			return $len;
		}
		$pos   = $from + strlen( $t[0] );
		$depth = 1;
		$nest  = 'svg' === $name || 'template' === $name;
		$re    = $nest ? '~<(/?)' . $name . '(?=[\s/>])~i' : '~</' . $name . '(?=[\s/>])~i';
		while ( preg_match( $re, $html, $m, PREG_OFFSET_CAPTURE, $pos ) ) {
			$at    = $m[0][1];
			$close = $nest ? '/' === $m[1][0] : true;
			// Skip the rest of this tag.
			if ( ! preg_match( '~(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>~A', $html, $t, 0, $at + strlen( $m[0][0] ) ) ) {
				return $len;
			}
			$pos = $at + strlen( $m[0][0] ) + strlen( $t[0] );
			if ( $close ) {
				if ( 0 === --$depth ) {
					return $pos;
				}
			} elseif ( ! str_ends_with( $t[0], '/>' ) ) {
				++$depth;
			}
		}
		return $len;
	}

	/**
	 * Attributes of a start tag, with the offsets of each value inside $s.
	 *
	 * @return list<array{name:string,value:?string,quote:string,vstart:int,vend:int}>
	 */
	public static function parseAttrs( string $s ): array {
		$list = array();
		if ( '' === $s || false === preg_match_all( self::ATTR, $s, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return $list;
		}
		foreach ( $all as $m ) {
			$name = strtolower( $m[1][0] );
			if ( isset( $m[2] ) && -1 !== $m[2][1] ) {
				$list[] = array( 'name' => $name, 'value' => $m[2][0], 'quote' => '"', 'vstart' => $m[2][1], 'vend' => $m[2][1] + strlen( $m[2][0] ) );
			} elseif ( isset( $m[3] ) && -1 !== $m[3][1] ) {
				$list[] = array( 'name' => $name, 'value' => $m[3][0], 'quote' => "'", 'vstart' => $m[3][1], 'vend' => $m[3][1] + strlen( $m[3][0] ) );
			} elseif ( isset( $m[4] ) && -1 !== $m[4][1] ) {
				$list[] = array( 'name' => $name, 'value' => $m[4][0], 'quote' => '', 'vstart' => $m[4][1], 'vend' => $m[4][1] + strlen( $m[4][0] ) );
			} else {
				$next   = $m[0][1] + strlen( $m[0][0] );
				$list[] = array( 'name' => $name, 'value' => null, 'quote' => '', 'vstart' => $next, 'vend' => $next );
			}
		}
		return $list;
	}
}
