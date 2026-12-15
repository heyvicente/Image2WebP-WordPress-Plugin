<?php
/**
 * Accurate `sizes` for above-the-fold (eager) images in Elementor image widgets.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Sizing;

use Image2WebP\Delivery\HtmlScanner;
use Image2WebP\Delivery\MaskedStage;

/**
 * Priority 15: after SizesStage (which owns lazy images) and before the AVIF stage copies `sizes` into
 * its <source>. Pure apart from fromElementor(), which wires in Elementor and post meta.
 *
 * - Only pages with `data-elementor-id` are looked at (one strpos), and only the first <img> of each
 *   Elementor image widget (`data-widget_type="image.…"`, its id from `data-id`), when it has a srcset, is
 *   not lazy (`loading="lazy"` or a lazy-loader attribute), and is outside masked regions and <picture>.
 * - The document is the nearest `data-elementor-id` before the widget.
 * - At most MAX_EAGER eager images with a known layout get sizes, from the first MAX_CANDIDATES eager images
 *   of the page; later ones keep WordPress's `sizes`.
 * - A document's elements come from remember(), which keeps what Elementor rendered (already decoded, so
 *   free), else from $data, decoded at most once. Either is walked at most once per request, and only when
 *   one of its eager images needs it.
 * - When the layout is unknown, the image keeps its `sizes`. Excluded images never reach a stage.
 */
final class ElementorEagerStage implements MaskedStage {

	public const BOXED_WIDTH = 1140;
	public const TABLET_MAX  = 1024;
	public const MOBILE_MAX  = 767;

	// Anchored start tags, same quote-aware, possessive shape as HtmlScanner::TAG.
	private const DIV_AT = '~\G<div(?=[\s/>])(?:[^>"\'<]++|"[^"]*+"|\'[^\']*+\')*+>~i';
	private const IMG_AT = '~\G<(img)(?=[\s/>])((?:[^>"\'<]++|"[^"]*+"|\'[^\']*+\')*+)>~i';

	private const MARKER = 'data-widget_type="image.';

	/**
	 * Eager images given layout sizes per page, at most: only the first few images of a page are above the
	 * fold, and later eager ones keep WordPress's `sizes`. Only images whose layout is known count, so a
	 * header of unknown-layout logos does not use up the hero's place.
	 */
	public const MAX_EAGER = 10;

	/** Eager candidates read per page, at most, whether their layout turns out known or not: bounds the parse. */
	public const MAX_CANDIDATES = 40;

	/**
	 * @var array<int,array<mixed>> Post id => elements data: as Elementor rendered it, else decoded from $data.
	 * Held for the whole request (the stage lives as long as the Pipeline): one reference per rendered document
	 * to arrays Elementor keeps anyway, so the cost is the documents a request renders, nothing per image.
	 */
	private array $rendered = array();

	/** @var array<int,array<string,array<string,mixed>>> Post id => known widget layouts. */
	private array $indexes = array();

	/** @var array<int,array<string,string>> Post id => widget ids already worked out (known or not). */
	private array $known = array();

	/** @var array<int,int> Offset => post id of the Elementor documents found so far on the page being processed. */
	private array $documents = array();

	/** Offset of the next `data-elementor-id` still to read, or null when there are no more. */
	private ?int $docScan = null;

	/** @var array{0:int,1:int,2:int}|false|null Boxed width, tablet max, mobile max; false when unknown; null until read. */
	private array|false|null $devices = null;

	/**
	 * @param \Closure(int):mixed                      $data         A post's `_elementor_data` (JSON string or array), or null.
	 * @param \Closure():?array{0:int,1:int,2:int}|null $deviceSource Boxed width, tablet max and mobile max (null: unknown,
	 *                                                                  change nothing); the defaults when no source.
	 */
	public function __construct( private \Closure $data, private ?\Closure $deviceSource = null ) {}

	/**
	 * The production stage. It keeps each document's elements as Elementor renders them (the
	 * `elementor/frontend/builder_content_data` filter, last); otherwise it reads `_elementor_data` only
	 * when WordPress already holds it in memory (never a query). Device widths: elementorDevices().
	 */
	public static function fromElementor(): self {
		$stage = new self(
			static function ( int $id ): mixed {
				$cached = wp_cache_get( $id, 'post_meta' );
				if ( ! is_array( $cached ) || ! isset( $cached['_elementor_data'][0] ) ) {
					return null; // Not loaded by the render: reading it would cost a query.
				}
				return get_post_meta( $id, '_elementor_data', true );
			},
			static function (): ?array {
				return self::elementorDevices();
			}
		);
		add_filter( 'elementor/frontend/builder_content_data', array( $stage, 'remember' ), PHP_INT_MAX, 2 );
		return $stage;
	}

	/**
	 * Filter callback: keeps a document's elements as rendered. Returns them unchanged.
	 *
	 * @param mixed $data   Elements data.
	 * @param mixed $postId Document id.
	 * @return mixed
	 */
	public function remember( mixed $data, mixed $postId = 0 ): mixed {
		if ( is_array( $data ) && is_numeric( $postId ) && (int) $postId > 0 ) {
			$this->rendered[ (int) $postId ] = $data;
			unset( $this->indexes[ (int) $postId ], $this->known[ (int) $postId ] );
		}
		return $data;
	}

	/**
	 * The active kit's content width and its tablet and mobile breakpoints, read from memory only: the
	 * active-kit option and the kit's `_elementor_page_settings` as WordPress holds them once Elementor has
	 * loaded the kit for the page's CSS. Elementor's own getters are not used: on a cold kit they register
	 * every kit control and read a dozen options. Null when the kit is not in memory (layout unknown).
	 *
	 * @return array{0:int,1:int,2:int}|null
	 */
	public static function elementorDevices(): ?array {
		$defaults = array( self::BOXED_WIDTH, self::TABLET_MAX, self::MOBILE_MAX );
		try {
			$kit = self::cachedOption( 'elementor_active_kit' );
			if ( false === $kit ) {
				return $defaults; // No kit: Elementor uses its defaults too.
			}
			if ( null === $kit || ! is_numeric( $kit ) || (int) $kit <= 0 ) {
				return null;
			}
			$meta = wp_cache_get( (int) $kit, 'post_meta' );
			if ( ! is_array( $meta ) ) {
				return null;
			}
			$settings = maybe_unserialize( $meta['_elementor_page_settings'][0] ?? '' );
			$settings = is_array( $settings ) ? $settings : array();
			$out      = $defaults;
			$width    = $settings['container_width'] ?? null;
			if ( is_array( $width ) && is_numeric( $width['size'] ?? null ) && (float) $width['size'] > 0 ) {
				if ( 'px' !== ( $width['unit'] ?? 'px' ) ) {
					return null;
				}
				$out[0] = (int) ceil( (float) $width['size'] );
			}
			foreach ( array( 'viewport_tablet' => 1, 'viewport_mobile' => 2 ) as $key => $i ) {
				if ( isset( $settings[ $key ] ) && is_numeric( $settings[ $key ] ) && (int) $settings[ $key ] > 0 ) {
					$out[ $i ] = (int) $settings[ $key ];
				}
			}
			return $out[2] < $out[1] ? $out : null;
		} catch ( \Throwable ) {
			return null;
		}
	}

	/**
	 * An option's value if WordPress holds it in memory; false when known to be missing; null when unknown.
	 */
	private static function cachedOption( string $name ): mixed {
		$all = wp_cache_get( 'alloptions', 'options' );
		if ( is_array( $all ) && isset( $all[ $name ] ) ) {
			return $all[ $name ];
		}
		$value = wp_cache_get( $name, 'options' );
		if ( false !== $value ) {
			return $value;
		}
		$missing = wp_cache_get( 'notoptions', 'options' );
		return is_array( $missing ) && isset( $missing[ $name ] ) ? false : null;
	}

	public function apply( string $html ): string {
		try {
			return $this->run( $html, HtmlScanner::MASKED_WITH_PICTURE );
		} catch ( \Throwable ) {
			return $html;
		}
	}

	/**
	 * The Pipeline has masked HtmlScanner::MASKED already (comments included): only <picture> elements are
	 * left to skip, and only when the page has any.
	 */
	public function applyMasked( string $work ): string {
		try {
			return $this->run( $work, false === stripos( $work, '<picture' ) ? null : 'picture' );
		} catch ( \Throwable ) {
			return $work;
		}
	}

	/** @param string|null $skip Alternation of elements whose <img> tags are left alone (with comments); null for none. */
	private function run( string $html, ?string $skip ): string {
		$first = strpos( $html, 'data-elementor-id="' );
		if ( false === $first ) {
			return $html;
		}
		// Each image widget's first <img>, found from the widget tag: no scan of the whole page. The page is edited
		// in place, and an <img> in a masked region (script, comment, <noscript>, <picture> ...) is skipped.
		$regions         = null;
		$this->documents = array();
		$this->docScan   = $first;
		$found           = array(); // <img> offset => [tag, name, attributes, post id, widget id, attributes info].
		$wanted          = array(); // Post id => widget ids.
		$next            = strpos( $html, self::MARKER );
		while ( false !== $next && count( $found ) < self::MAX_CANDIDATES ) {
			$marker = $next;
			$next   = strpos( $html, self::MARKER, $marker + strlen( self::MARKER ) );
			// The first <img> after the marker and before the next one (a bounded look-ahead: a page of image
			// widgets without <img> costs one pass, not one per widget), checked cheaply before its widget is.
			$from   = $marker + strlen( self::MARKER );
			$window = false === $next ? substr( $html, $from ) : substr( $html, $from, $next - $from );
			$at     = stripos( $window, '<img' );
			if ( false === $at || 1 !== preg_match( self::IMG_AT, $html, $m, 0, $from + $at ) ) {
				continue;
			}
			$at   += $from;
			$attrs = $m[2];
			if ( false === stripos( $attrs, 'srcset' ) || false !== stripos( $attrs, 'loading="lazy"' ) || strlen( $m[0] ) > HtmlScanner::MAX_TAG_BYTES ) {
				continue;
			}
			$widget = $this->widgetAt( $html, $marker );
			if ( null === $widget || ! $this->inside( $html, $widget[1], $at ) ) {
				continue;
			}
			list( $start, , $id ) = $widget;
			$info = $this->inspect( HtmlScanner::parseAttrs( $attrs ) );
			if ( null === $info ) {
				continue;
			}
			$regions ??= null === $skip ? array() : HtmlScanner::regions( $html, $skip );
			$hidden    = $this->masked( $regions, $marker, $marker + 1 ) || $this->masked( $regions, $at, $at + strlen( $m[0] ) );
			$post      = $hidden ? null : $this->documentAt( $html, $start );
			if ( null !== $post ) {
				$found[ $at ]             = array( $m[0], $m[1], $attrs, $post, $id, $info );
				$wanted[ $post ][ $id ] = $id;
			}
		}

		$replace = array();
		$sized   = 0;
		foreach ( $found as $at => list( $tag, $name, $attrs, $post, $id, $info ) ) {
			$fractions = $this->index( $post, $wanted[ $post ] )[ $id ] ?? null;
			if ( null === $fractions ) {
				continue;
			}
			if ( ++$sized > self::MAX_EAGER ) {
				break;
			}
			$this->devices ??= null !== $this->deviceSource ? ( ( $this->deviceSource )() ?? false ) : array( self::BOXED_WIDTH, self::TABLET_MAX, self::MOBILE_MAX );
			if ( false === $this->devices ) {
				break; // The site's widths are unknown: keep every image as it is.
			}
			list( $boxed, $tablet, $mobile ) = $this->devices;
			$sizes = ElementorLayout::sizes( $fractions, $boxed, $tablet, $mobile, $fractions['capped'] ? $info['width'] : null );
			$text  = $this->withSizes( $name, $attrs, $info, $sizes );
			if ( null !== $text ) {
				$replace[ $at ] = array( $text, strlen( $tag ) );
			}
		}
		if ( array() === $replace ) {
			return $html;
		}

		$out  = '';
		$last = 0;
		foreach ( $replace as $at => list( $text, $length ) ) {
			$out .= substr( $html, $last, $at - $last ) . $text;
			$last = $at + $length;
		}
		return $out . substr( $html, $last );
	}

	/**
	 * True when [$start, $end) touches a masked region.
	 *
	 * @param list<array{0:int,1:int}> $regions
	 */
	private function masked( array $regions, int $start, int $end ): bool {
		foreach ( $regions as $r ) {
			if ( $r[0] >= $end ) {
				return false;
			}
			if ( $r[1] > $start ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What matters about an eager <img> with a srcset; null for any other.
	 *
	 * @param list<array{name:string,value:?string,quote:string,vstart:int,vend:int}> $list
	 * @return array{sizes:?array<string,mixed>,width:?int,end:int}|null
	 */
	private function inspect( array $list ): ?array {
		$info   = array( 'sizes' => null, 'width' => null, 'end' => 0 );
		$srcset = false;
		foreach ( $list as $a ) {
			$info['end'] = max( $info['end'], $a['vend'] + ( '' === $a['quote'] ? 0 : 1 ) );
			$n           = $a['name'];
			if ( 'srcset' === $n ) {
				$srcset = $srcset || ( null !== $a['value'] && '' !== trim( $a['value'] ) );
			} elseif ( 'sizes' === $n && null === $info['sizes'] ) {
				$info['sizes'] = $a;
			} elseif ( 'width' === $n && null !== $a['value'] && 1 === preg_match( '~^\s*+(\d{1,5})\s*+$~', $a['value'], $w ) && (int) $w[1] > 0 ) {
				$info['width'] = (int) $w[1];
			} elseif ( ( ( 'loading' === $n && 'lazy' === strtolower( trim( (string) $a['value'] ) ) ) || 1 === preg_match( HtmlScanner::LAZY, $n ) ) ) {
				return null;
			}
		}
		return $srcset ? $info : null;
	}

	/**
	 * The Elementor widget tag holding the marker at $marker.
	 *
	 * @return array{0:int,1:int,2:string}|null Tag start, offset just after the tag, widget id.
	 */
	private function widgetAt( string $html, int $marker ): ?array {
		$start = strrpos( $html, '<', $marker - strlen( $html ) );
		if ( false === $start || 1 !== preg_match( self::DIV_AT, $html, $tag, 0, $start ) ) {
			return null;
		}
		$open = $start + strlen( $tag[0] );
		if ( $open <= $marker || ! str_contains( $tag[0], 'data-element_type="widget"' ) || 1 !== preg_match( '~\sdata-id="([a-z0-9]{1,32})"~', $tag[0], $id ) ) {
			return null;
		}
		return array( $start, $open, $id[1] );
	}

	/** The id of the Elementor document (the last `data-elementor-id`) before $offset, or null. */
	private function documentAt( string $html, int $offset ): ?int {
		$post = null;
		foreach ( $this->documents( $html, $offset ) as $at => $docId ) {
			if ( $at > $offset ) {
				break;
			}
			$post = $docId;
		}
		return $post;
	}

	/**
	 * The `data-elementor-id` values of the page by offset, read up to $until: documents are found
	 * forward and once, as a backward search per image is slow and the page tail is rarely needed.
	 *
	 * @return array<int,int>
	 */
	private function documents( string $html, int $until ): array {
		while ( null !== $this->docScan && $this->docScan <= $until ) {
			$p     = $this->docScan;
			$value = $p + 19;
			if ( 1 === preg_match( '~\G(\d{1,20})"~', $html, $m, 0, $value ) ) {
				$this->documents[ $p ] = (int) $m[1];
			}
			$next          = strpos( $html, 'data-elementor-id="', $value );
			$this->docScan = false === $next ? null : $next;
		}
		return $this->documents;
	}

	/** True when no </div> between $from and $to closes the div that is open at $from. */
	private function inside( string $html, int $from, int $to ): bool {
		$between = substr( $html, $from, $to - $from );
		if ( false === stripos( $between, '</div' ) ) {
			return true;
		}
		preg_match_all( '~<(/?)div(?=[\s/>])~i', $between, $tags );
		$depth = 1;
		foreach ( $tags[1] as $close ) {
			$depth += '/' === $close ? -1 : 1;
			if ( 0 === $depth ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * A document's layout for the given widgets. Its elements are decoded at most once per request, and
	 * each widget is worked out at most once.
	 *
	 * @param array<string,string> $ids
	 * @return array<string,array<string,mixed>>
	 */
	private function index( int $postId, array $ids ): array {
		$missing = array_diff_key( $ids, $this->known[ $postId ] ?? array() );
		if ( array() === $missing ) {
			return $this->indexes[ $postId ] ?? array();
		}
		if ( ! isset( $this->rendered[ $postId ] ) ) {
			$data = ( $this->data )( $postId );
			if ( is_string( $data ) && '' !== $data ) {
				$data = json_decode( $data, true, 512 );
			}
			$this->rendered[ $postId ] = is_array( $data ) ? $data : array();
		}
		$this->indexes[ $postId ] = ElementorLayout::index( $this->rendered[ $postId ], array_values( $missing ) ) + ( $this->indexes[ $postId ] ?? array() );
		$this->known[ $postId ]   = $missing + ( $this->known[ $postId ] ?? array() );
		return $this->indexes[ $postId ];
	}

	/**
	 * The tag with its `sizes` set to $sizes, or null when it already is.
	 *
	 * @param array{sizes:?array<string,mixed>,width:?int,end:int} $info
	 */
	private function withSizes( string $name, string $attrs, array $info, string $sizes ): ?string {
		$old = $info['sizes'];
		if ( null === $old ) {
			$end = 0 === $info['end'] ? strlen( $attrs ) : $info['end'];
			return '<' . $name . substr( $attrs, 0, $end ) . ' sizes="' . $sizes . '"' . substr( $attrs, $end ) . '>';
		}
		if ( $old['value'] === $sizes ) {
			return null;
		}
		// Replace the value and its quotes; an unquoted or empty value gets double quotes.
		$from = '' === $old['quote'] ? $old['vstart'] : $old['vstart'] - 1;
		$to   = '' === $old['quote'] ? $old['vend'] : $old['vend'] + 1;
		if ( null === $old['value'] ) {
			$from = $old['vstart'];
			$to   = $old['vstart'];
			$sizes = '="' . $sizes . '"';
		} else {
			$sizes = '"' . $sizes . '"';
		}
		return '<' . $name . substr( $attrs, 0, $from ) . $sizes . substr( $attrs, $to ) . '>';
	}
}
