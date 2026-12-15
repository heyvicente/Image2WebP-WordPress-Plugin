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

	public const ATTR = '~\G[\s/]*+([^\s"\'<>/=]++)(?:\s*+=\s*+(?:"([^"]*+)"|\'([^\']*+)\'|([^\s"\'=<>`][^\s>]*+)))?~';

	public const MAX_TAG_BYTES = 16384;

	/** Regions no stage looks into. */
	public const MASKED = 'noscript|svg|template|script|style|textarea|title|math';

	/** The same, plus <picture> (whose <img> a <source> controls). */
	public const MASKED_WITH_PICTURE = 'picture|' . self::MASKED;

	/**
	 * Swaps every masked region (and every HTML comment) for a comment placeholder.
	 *
	 * @param array<string,string> $saved Placeholder => original text.
	 * @param string               $names Alternation of element names to mask.
	 */
	public static function mask( string $html, string $token, array &$saved, string $prefix, string $names ): string {
		$out    = '';
		$last   = 0;
		$offset = 0;
		$n      = 0;
		while ( preg_match( '~<(?:!--|(' . $names . ')(?=[\s/>]))~i', $html, $m, PREG_OFFSET_CAPTURE, $offset ) ) {
			$start = $m[0][1];
			if ( ! isset( $m[1] ) || -1 === $m[1][1] ) { // Comment.
				$close = strpos( $html, '-->', $start + 4 );
				$end   = false === $close ? strlen( $html ) : $close + 3;
			} else {
				$end = self::elementEnd( $html, strtolower( $m[1][0] ), $start + strlen( $m[0][0] ) );
			}
			$placeholder           = '<!--' . $prefix . ':' . $token . '-' . $n++ . '-->';
			$saved[ $placeholder ] = substr( $html, $start, $end - $start );
			$out                  .= substr( $html, $last, $start - $last ) . $placeholder;
			$last                  = $end;
			$offset                = $end;
		}
		return 0 === $last && array() === $saved ? $html : $out . substr( $html, $last );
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
