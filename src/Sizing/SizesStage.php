<?php
/**
 * Right-sizing: `sizes="auto"` on lazy images and a srcset for bare Media Library images.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Sizing;

use Image2WebP\Delivery\HtmlScanner;
use Image2WebP\Delivery\Stage;

/**
 * Runs first (priority 10), so the AVIF stage copies the new srcset and sizes into its <source>.
 *
 * - An <img> with a srcset and loading=lazy gets `sizes` starting with `auto` (added when missing, prefixed
 *   when present, never duplicated).
 * - An eager <img> with a srcset and no `sizes` gets `(max-width: Wpx) 100vw, Wpx` when its width is known.
 *   Existing eager `sizes` are left alone.
 * - A "bare" <img> (src under the uploads URL, no srcset, no lazy-loader attribute, not inside <picture>)
 *   gets a srcset from its attachment's metadata. All bare images of a page cost one query at most
 *   (see AttachmentLookup); at most 200 distinct files are looked at per page and the rest stay as they were.
 * - Regions the AVIF stage skips (script, svg, template, noscript, comments ...) are never edited.
 *   <img> tags inside <picture> keep their srcset (a <source> decides there) but still get `auto`.
 */
class SizesStage implements Stage {

	// Only <img> start tags reach the callback: every other tag is consumed and skipped inside the pattern, which
	// keeps a page of a thousand tags from costing a PHP call each. Same quote-aware, possessive tag shape as HtmlScanner::TAG.
	private const IMG_TAG = '~<(?!img(?=[\s/>]))[a-z][^\s>/<]*+(?:[^>"\'<]++|"[^"]*+"|\'[^\']*+\')*+>(*SKIP)(*FAIL)|<(img)((?:[^>"\'<]++|"[^"]*+"|\'[^\']*+\')*+)>~i';

	private const IMAGE_EXT = '~\.(?:jpe?g|png|gif|webp|avif)$~i';

	public function __construct( private string $baseUrl, private AttachmentLookup $lookup ) {}

	public function apply( string $html ): string {
		try {
			return $this->run( $html );
		} catch ( \Throwable ) {
			return $html;
		}
	}

	private function run( string $html ): string {
		if ( false === stripos( $html, '<img' ) ) {
			return $html;
		}
		do {
			$token = bin2hex( random_bytes( 6 ) );
		} while ( str_contains( $html, $token ) );

		$saved = array();
		$work  = HtmlScanner::mask( $html, $token, $saved, 'i2w-sz', HtmlScanner::MASKED );
		$pics  = $this->pictureRanges( $work );

		if ( ! preg_match_all( self::IMG_TAG, $work, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}
		// Each <img> becomes its new text, or waits (null) for the one lookup of the page's bare images.
		$replace  = array();
		$deferred = array();
		$paths    = array();
		foreach ( $all as $i => $m ) {
			$tag = $m[0][0];
			if ( strlen( $tag ) > HtmlScanner::MAX_TAG_BYTES ) {
				continue;
			}
			// Already has srcset and sizes and is not lazy: nothing to do, no parse needed.
			if ( false !== stripos( $m[2][0], 'srcset=' ) && false !== stripos( $m[2][0], 'sizes=' ) && false === stripos( $m[2][0], 'lazy' ) ) {
				continue;
			}
			$list = HtmlScanner::parseAttrs( $m[2][0] );
			$info = $this->inspect( $list );
			if ( $info['srcset'] ) {
				$edit = $this->sizesEdit( $info, $info['width'] );
				if ( null !== $edit ) {
					$replace[ $i ] = $this->build( $tag, $m[1][0], $m[2][0], $edit, '', $info['end'] );
				}
				continue;
			}
			if ( $info['loader'] || $info['srcsetAttr'] || null === $info['src'] || $this->inside( $pics, $m[0][1] ) ) {
				continue;
			}
			$path = $this->uploadsPath( $info['src'] );
			if ( null === $path || ( ! isset( $paths[ $path ] ) && count( $paths ) >= AttachmentLookup::MAX_PATHS ) ) {
				continue;
			}
			$paths[ $path ] = true;
			$deferred[ $i ] = array( $tag, $m[1][0], $m[2][0], $info, $path );
		}

		if ( array() !== $deferred ) {
			$ids = $this->lookup->idsFor( array_keys( $paths ) );
			foreach ( $deferred as $i => $d ) {
				if ( isset( $ids[ $d[4] ] ) ) {
					$replace[ $i ] = $this->backfill( $d, $ids[ $d[4] ] );
				}
			}
		}
		if ( array() === $replace ) {
			return $html;
		}

		ksort( $replace );
		$out  = '';
		$last = 0;
		foreach ( $replace as $i => $text ) {
			$at    = $all[ $i ][0][1];
			$out  .= substr( $work, $last, $at - $last ) . $text;
			$last  = $at + strlen( $all[ $i ][0][0] );
		}
		$out .= substr( $work, $last );
		return array() === $saved ? $out : strtr( $out, $saved );
	}

	// ---------- the three tag cases ----------

	/**
	 * @param array{0:string,1:string,2:string,3:array<string,mixed>,4:string} $d
	 */
	private function backfill( array $d, int $id ): string {
		list( $tag, $name, $attrs, $info, $path ) = $d;
		$meta = $this->lookup->metaFor( $id );
		$size = $this->matchSize( $meta, $path );
		if ( null === $size ) {
			return $tag;
		}
		$src = $this->plainUrl( $info['src'] );
		if ( ! function_exists( 'wp_calculate_image_srcset' ) ) {
			return $tag;
		}
		$set = wp_calculate_image_srcset( $size, $src, $meta, $id );
		if ( ! is_string( $set ) || '' === $set ) {
			return $tag;
		}
		$info['srcset'] = true;
		$width          = $info['width'] ?? $size[0];
		$edit           = $this->sizesEdit( $info, $width );
		return $this->build( $tag, $name, $attrs, $edit, ' srcset="' . $this->esc( $set ) . '"', $info['end'] );
	}

	/**
	 * What to do with `sizes` for an img that has (or just got) a srcset.
	 *
	 * @param array<string,mixed> $info
	 * @return array{0:?array{0:int,1:int,2:string},1:string}|null  [replace range + value, appended attribute] or null for no change.
	 */
	private function sizesEdit( array $info, ?int $width ): ?array {
		$sizes = $info['sizes']; // Attribute entry or null.
		$blank = null === $sizes || null === $sizes['value'] || '' === trim( (string) $sizes['value'] );
		$fixed = null !== $width ? '(max-width: ' . $width . 'px) 100vw, ' . $width . 'px' : null;
		$keep = false; // True when the value is existing attribute text, which is already escaped.
		if ( $info['lazy'] ) {
			if ( ! $blank && 1 === preg_match( '~^\s*+auto\s*+(?:,|$)~i', (string) $sizes['value'] ) ) {
				return null;
			}
			$keep  = ! $blank;
			$value = $blank ? 'auto, ' . ( $fixed ?? '100vw' ) : 'auto, ' . ltrim( (string) $sizes['value'] );
		} else {
			if ( ! $blank || null === $fixed ) {
				return null;
			}
			$value = $fixed;
		}
		$text = $keep ? $value : $this->esc( $value );
		if ( null === $sizes ) {
			return array( null, ' sizes="' . $text . '"' );
		}
		// Replace the existing value (and its quotes); a value that was left unquoted now needs quotes.
		$q    = '' === $sizes['quote'] ? '"' : $sizes['quote'];
		$from = '' === $sizes['quote'] ? $sizes['vstart'] : $sizes['vstart'] - 1;
		$to   = '' === $sizes['quote'] ? $sizes['vend'] : $sizes['vend'] + 1;
		return array( array( $from, $to, $q . $text . $q ), '' );
	}

	/**
	 * @param array{0:?array{0:int,1:int,2:string},1:string}|null $edit
	 */
	private function build( string $tag, string $name, string $attrs, ?array $edit, string $extra, int $end ): string {
		$append = $extra . ( null !== $edit ? $edit[1] : '' );
		if ( '' === $append && ( null === $edit || null === $edit[0] ) ) {
			return $tag;
		}
		// The insertion point is after the last attribute, so it comes after any replaced value: apply it first.
		if ( '' !== $append ) {
			$attrs = substr( $attrs, 0, $end ) . $append . substr( $attrs, $end );
		}
		if ( null !== $edit && null !== $edit[0] ) {
			$attrs = substr( $attrs, 0, $edit[0][0] ) . $edit[0][2] . substr( $attrs, $edit[0][1] );
		}
		return '<' . $name . $attrs . '>';
	}

	// ---------- helpers ----------

	/**
	 * @param list<array{name:string,value:?string,quote:string,vstart:int,vend:int}> $list
	 * @return array{src:?string,srcset:bool,srcsetAttr:bool,sizes:?array<string,mixed>,lazy:bool,loader:bool,width:?int}
	 */
	private function inspect( array $list ): array {
		$info = array( 'src' => null, 'srcset' => false, 'srcsetAttr' => false, 'sizes' => null, 'lazy' => false, 'loader' => false, 'width' => null, 'end' => 0 );
		foreach ( $list as $a ) {
			$info['end'] = max( $info['end'], $a['vend'] + ( '' === $a['quote'] ? 0 : 1 ) );
			$n           = $a['name'];
			if ( 'src' === $n && null === $info['src'] && null !== $a['value'] ) {
				$info['src'] = $a['value'];
			} elseif ( 'srcset' === $n && ! $info['srcsetAttr'] ) {
				$info['srcsetAttr'] = true;
				$info['srcset']     = null !== $a['value'] && '' !== trim( $a['value'] );
			} elseif ( 'sizes' === $n && null === $info['sizes'] ) {
				$info['sizes'] = $a;
			} elseif ( 'loading' === $n && null !== $a['value'] ) {
				$info['lazy'] = 'lazy' === strtolower( trim( $a['value'] ) );
			} elseif ( 'width' === $n && null !== $a['value'] && 1 === preg_match( '~^\s*+(\d{1,5})\s*+$~', $a['value'], $w ) && (int) $w[1] > 0 ) {
				$info['width'] = (int) $w[1];
			} elseif ( 1 === preg_match( HtmlScanner::LAZY, $n ) ) {
				$info['loader'] = true;
			}
		}
		if ( 0 === $info['end'] ) {
			$info['end'] = PHP_INT_MAX; // No attributes: substr() clamps to the end.
		}
		return $info;
	}

	/** The path under the uploads URL (decoded, no query or fragment) of an image src, or null. */
	private function uploadsPath( string $src ): ?string {
		$src = trim( $src );
		if ( ! str_starts_with( $src, $this->baseUrl . '/' ) ) {
			return null;
		}
		$rel = substr( $src, strlen( $this->baseUrl ) + 1 );
		$rel = strtok( $rel, '?#' );
		if ( ! is_string( $rel ) || '' === $rel || str_contains( $rel, '..' ) || 1 !== preg_match( self::IMAGE_EXT, $rel ) ) {
			return null;
		}
		return str_contains( $rel, '%' ) ? rawurldecode( $rel ) : $rel;
	}

	/** The src without query or fragment, percent-decoded as the metadata file names are. */
	private function plainUrl( string $src ): string {
		$url = (string) strtok( trim( $src ), '?#' );
		return str_contains( $url, '%' ) ? rawurldecode( $url ) : $url;
	}

	/**
	 * Width and height of the metadata size (or the full-size file) whose file is the src file.
	 *
	 * @param array<string,mixed> $meta
	 * @return array{0:int,1:int}|null
	 */
	private function matchSize( array $meta, string $path ): ?array {
		$file = basename( $path );
		if ( isset( $meta['file'], $meta['width'], $meta['height'] ) && is_string( $meta['file'] ) && basename( $meta['file'] ) === $file ) {
			return array( (int) $meta['width'], (int) $meta['height'] );
		}
		foreach ( is_array( $meta['sizes'] ?? null ) ? $meta['sizes'] : array() as $s ) {
			if ( is_array( $s ) && isset( $s['file'], $s['width'], $s['height'] ) && $s['file'] === $file ) {
				return array( (int) $s['width'], (int) $s['height'] );
			}
		}
		return null;
	}

	/** @return list<array{0:int,1:int}> Offset ranges of <picture> elements. */
	private function pictureRanges( string $work ): array {
		$ranges = array();
		if ( false === stripos( $work, '<picture' ) ) {
			return $ranges;
		}
		$offset = 0;
		while ( preg_match( '~<picture(?=[\s/>])~i', $work, $m, PREG_OFFSET_CAPTURE, $offset ) ) {
			$start    = $m[0][1];
			$end      = HtmlScanner::elementEnd( $work, 'picture', $start + 8 );
			$ranges[] = array( $start, $end );
			$offset   = $end;
		}
		return $ranges;
	}

	/** @param list<array{0:int,1:int}> $ranges */
	private function inside( array $ranges, int $at ): bool {
		foreach ( $ranges as $r ) {
			if ( $at >= $r[0] && $at < $r[1] ) {
				return true;
			}
		}
		return false;
	}

	private function esc( string $value ): string {
		return function_exists( 'esc_attr' ) ? esc_attr( $value ) : htmlspecialchars( $value, ENT_QUOTES, 'UTF-8', false );
	}
}
