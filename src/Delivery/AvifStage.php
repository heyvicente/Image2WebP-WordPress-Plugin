<?php
/**
 * AVIF markup: <picture> wrappers for images and image-set() for inline backgrounds.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Delivery;

use Image2WebP\Format;

/**
 * Pure: no WordPress calls. Runs before the WebP stage (priority 20 against 30), so the
 * original URLs it leaves behind are swapped for WebP afterwards.
 *
 * What it does, and what it deliberately leaves alone (the WebP stage still serves those):
 *
 * - An <img> whose src, or at least one srcset entry, has an AVIF sibling is wrapped in
 *   <picture><source type="image/avif" srcset="..." sizes="..."> ... </picture>. The <source> lists every srcset candidate in order with its descriptor: the AVIF URL where a sibling exists, else the original URL
 *   (which the WebP stage turns into WebP). The <picture> carries style="display:contents" so the img stays the
 *   flex/grid item. The <img> tag is not touched, byte for byte. With a src but no srcset, the source is the src's AVIF.
 * - Tags longer than 16 KB are skipped (they only get WebP).
 * - Not wrapped: an <img> with any lazy-load attribute (data-src, data-srcset, data-lazy-src,
 *   data-lazy-srcset, data-original, data-lazy). A loader swaps attributes on the <img>, but a browser
 *   would keep choosing the <source>, so wrapping would defeat the loader. With a srcset, at least one candidate must have AVIF (src alone gains nothing); with no srcset, the src's AVIF is enough. Also not wrapped: any <img> inside
 *   <picture>, <noscript>, <svg> (including <foreignObject>), <template>, <script>, <style>, <textarea>,
 *   <title>, <math>, an HTML comment, or the attribute value of another tag.
 * - Inline style="" attributes: for every `background-image` declaration, the declaration is kept as it
 *   is and a second `background-image` follows it with each AVIF-capable url() turned into
 *   image-set(url(avif) type("image/avif"), url(webp) type("image/webp")). Browsers without image-set()
 *   ignore the second declaration and keep the first, which the WebP stage turns into WebP. Layers that
 *   are not url() (gradients) stay as they were, and url() layers without an AVIF sibling stay url().
 *   For the `background` shorthand (a single layer with one url() only) a separate
 *   `background-image:image-set(...)` is appended after it and the shorthand itself is never rewritten.
 *   Left to the WebP stage: multi-layer shorthands, declarations already using image-set()/other functions
 *   around the url, and custom properties. Quotes inside the new declaration are single quotes, or
 *   double quotes in a single-quoted attribute, so the attribute is never broken (an unquoted style attribute
 *   becomes double-quoted).
 */
final class AvifStage implements MaskedStage {

	private const ENTITY_QUOTE = '&quot;|&#0*34;|&#x0*22;|&apos;|&#0*39;|&#x0*27;';

	// HtmlScanner::TAG, except that a tag other than <img> with no "url(" in its attributes is skipped inside
	// PCRE (no PHP call): tag() would return it unchanged. Same tag shape, so the tags matched are the same.
	// Groups: 1 the tag name, 2 the attributes.
	private const TAG = '~<(?!img(?=[\s/>]))[a-z][^\s>/<]*+(?:[^>"\'<u]++|u(?!rl\()|"(?:[^"u]++|u(?!rl\())*+"|\'(?:[^\'u]++|u(?!rl\())*+\')*+>(*SKIP)(*FAIL)'
		. '|<([a-z][^\s>/<]*+)((?:[^>"\'<]++|"[^"]*+"|\'[^\']*+\')*+)>~i';


	public function __construct( private SiblingResolver $resolver, private UrlRewriter $rewriter ) {}

	public function apply( string $html ): string {
		if ( ! $this->wanted( $html ) ) {
			return $html;
		}
		$token = HtmlScanner::token( $html );
		$saved = array();
		$work  = HtmlScanner::mask( $html, $token, $saved, 'i2w-av', HtmlScanner::MASKED_WITH_PICTURE );
		$out   = $this->run( $work );
		if ( null === $out ) {
			return $html; // PCRE error: keep the page as it was.
		}
		return HtmlScanner::unmask( $out, $token, $saved, 'i2w-av' );
	}

	/** The Pipeline has masked HtmlScanner::MASKED already: only <picture> elements are left to set aside. */
	public function applyMasked( string $work ): string {
		if ( ! $this->wanted( $work ) ) {
			return $work;
		}
		try {
			$saved = array();
			$token = '';
			$own   = $work;
			if ( false !== stripos( $own, '<picture' ) ) {
				$token = HtmlScanner::token( $own );
				$own   = HtmlScanner::mask( $own, $token, $saved, 'i2w-av', 'picture' );
			}
			$out = $this->run( $own );
			// On failure the stage's input goes on unchanged, so the stages after it (WebP) still run.
			return null === $out ? $work : HtmlScanner::unmask( $out, $token, $saved, 'i2w-av' );
		} catch ( \Throwable ) {
			return $work;
		}
	}

	private function wanted( string $html ): bool {
		return false !== stripos( $html, '<img' ) || ( false !== stripos( $html, 'url(' ) && false !== stripos( $html, 'style' ) );
	}

	private function run( string $work ): ?string {
		return preg_replace_callback(
			self::TAG,
			function ( array $m ): string {
				// Cheap exit for every tag that is neither an img nor carries a style attribute.
				if ( 0 !== strcasecmp( $m[1], 'img' ) && false === stripos( $m[2], 'style' ) ) {
					return $m[0];
				}
				return $this->tag( $m[0], strtolower( $m[1] ), $m[2] );
			},
			$work
		);
	}

	// ---------- tags ----------

	private function tag( string $tag, string $name, string $attrs ): string {
		$isImg = 'img' === $name;
		if ( strlen( $tag ) > HtmlScanner::MAX_TAG_BYTES || ( ! $isImg && ( false === stripos( $attrs, 'url(' ) || false === stripos( $attrs, 'style' ) ) ) ) {
			return $tag;
		}
		if ( str_contains( $attrs, '<' ) ) {
			return $tag; // Probably swallowed text after a stray quote; leave it.
		}
		$list = HtmlScanner::parseAttrs( $attrs );

		$style = null;
		foreach ( $list as $a ) {
			if ( 'style' === $a['name'] && null !== $a['value'] ) {
				$style = $a;
				break;
			}
		}
		if ( null !== $style && false !== stripos( $style['value'], 'url(' ) ) {
			$new = $this->styleValue( $style['value'], $style['quote'] );
			if ( null !== $new ) {
				$q = '' === $style['quote'] ? '"' : $style['quote'];
				// Replace the value (and its quotes) only; every other byte of the tag stays.
				$from  = '' === $style['quote'] ? $style['vstart'] : $style['vstart'] - 1;
				$to    = '' === $style['quote'] ? $style['vend'] : $style['vend'] + 1;
				$attrs = substr( $attrs, 0, $from ) . $q . $new . $q . substr( $attrs, $to );
				$tag   = '<' . substr( $tag, 1, strlen( $name ) ) . $attrs . '>';
			}
		}
		return $isImg ? $this->wrap( $tag, $list ) : $tag;
	}

	// ---------- <img> ----------

	/**
	 * @param list<array{name:string,value:?string,quote:string,vstart:int,vend:int}> $list
	 */
	private function wrap( string $tag, array $list ): string {
		$src    = null;
		$srcset = null;
		$sizes  = null;
		foreach ( $list as $a ) {
			if ( str_starts_with( $a['name'], 'data-' ) && preg_match( HtmlScanner::LAZY, $a['name'] ) ) {
				return $tag; // A lazy-loader owns this image.
			}
			if ( 'src' === $a['name'] && null === $src ) {
				$src = $a;
			} elseif ( 'srcset' === $a['name'] && null === $srcset ) {
				$srcset = $a;
			} elseif ( 'sizes' === $a['name'] && null === $sizes ) {
				$sizes = $a;
			}
		}

		// The source keeps every candidate of the img's srcset, in order, with its descriptor: the AVIF URL where
		// one exists, else the original (the WebP stage swaps that to WebP; `type` only gates browser support).
		$avifSrc = null !== $src && null !== $src['value'] ? $this->avif( $src['value'] ) : null;
		$hasSet  = null !== $srcset && null !== $srcset['value'] && '' !== trim( $srcset['value'] );
		if ( $hasSet ) {
			preg_match_all( '~\s*+([^\s,][^\s]*?)(?:\s++([^,\s][^,]*?))?\s*+(?:,|$)~', (string) $srcset['value'], $mm, PREG_SET_ORDER );
			$entries = array();
			$any     = false; // With a srcset the browser ignores src, so only a candidate with AVIF makes the picture useful.
			foreach ( $mm as $e ) {
				$avif      = $this->avif( $e[1] );
				$any       = $any || null !== $avif;
				$entries[] = ( $avif ?? $e[1] ) . ( isset( $e[2] ) && '' !== $e[2] ? ' ' . $e[2] : '' );
			}
			if ( ! $any || array() === $entries ) {
				return $tag;
			}
			$set = implode( ', ', $entries );
		} else {
			if ( null === $avifSrc ) {
				return $tag;
			}
			$set    = $avifSrc;
			$sizes  = null;
			$srcset = null;
		}

		$q      = null !== $srcset ? ( '' === $srcset['quote'] ? '"' : $srcset['quote'] ) : '"';
		$source = '<source type="image/avif" srcset=' . $q . $set . $q;
		if ( null !== $sizes && null !== $sizes['value'] && null !== $srcset ) {
			$sq      = '' === $sizes['quote'] ? '"' : $sizes['quote'];
			$source .= ' sizes=' . $sq . $sizes['value'] . $sq;
		}
		// display:contents drops the picture's own box, so the img stays the flex/grid item (Gallery block, Elementor v4).
		return '<picture style="display:contents">' . $source . '>' . $tag . '</picture>';
	}

	/** The AVIF form of one uploads image URL as written in the page, or null. */
	private function avif( string $url ): ?string {
		$url = trim( $url );
		if ( '' === $url ) {
			return null;
		}
		return $this->rewriter->sibling( $url, Format::Avif );
	}

	// ---------- inline styles ----------

	/**
	 * The new style value, or null when nothing changes.
	 *
	 * @param string $quote The attribute's quote character, or '' when unquoted.
	 */
	private function styleValue( string $value, string $quote ): ?string {
		$q       = "'" === $quote ? '"' : "'";
		$changed = false;
		$out     = preg_replace_callback(
			'~(?:\([^)]*+\)|&#?\w{1,10};|"[^"]*+"|\'[^\']*+\'|[^;(&"\']++|[&(])++~',
			function ( array $m ) use ( $q, &$changed ): string {
				$extra = $this->declaration( $m[0], $q );
				if ( null === $extra ) {
					return $m[0];
				}
				$changed = true;
				return $m[0] . ';' . $extra;
			},
			$value
		);
		return $changed && null !== $out ? $out : null;
	}

	/** The `background-image:image-set(...)` declaration to add after $decl, or null. */
	private function declaration( string $decl, string $q ): ?string {
		$colon = strpos( $decl, ':' );
		if ( false === $colon || false === stripos( $decl, 'url(' ) ) {
			return null;
		}
		$name  = strtolower( trim( substr( $decl, 0, $colon ) ) );
		$value = substr( $decl, $colon + 1 );
		if ( ( 'background-image' !== $name && 'background' !== $name ) || false !== stripos( $value, 'image-set(' ) ) {
			return null;
		}

		$urlRe = '~url\(\s*+(' . self::ENTITY_QUOTE . '|"|\'|)((?:(?!' . self::ENTITY_QUOTE . ')[^\s"\'()\\\\])++)\1\s*+\)~i';

		if ( 'background' === $name ) {
			// Shorthand: a single layer only, and the shorthand itself is never rewritten.
			$plain = preg_replace( '~\([^)]*+\)~', '', $value );
			if ( null === $plain || str_contains( $plain, ',' ) || 1 !== preg_match_all( $urlRe, $value, $mm, PREG_SET_ORDER ) ) {
				return null;
			}
			$set = $this->imageSet( $mm[0][2], $q );
			if ( null === $set ) {
				return null;
			}
			return 'background-image:' . $set . ( preg_match( '~!\s*important\s*$~i', $value ) ? ' !important' : '' );
		}

		$changed = false;
		$new     = preg_replace_callback(
			$urlRe,
			function ( array $m ) use ( $q, &$changed ): string {
				$set = $this->imageSet( $m[2], $q );
				if ( null === $set ) {
					return $m[0];
				}
				$changed = true;
				return $set;
			},
			$value
		);
		return $changed && null !== $new ? 'background-image:' . ltrim( $new ) : null;
	}

	/** image-set() for one url, or null when it has no AVIF sibling. */
	private function imageSet( string $url, string $q ): ?string {
		$avif = $this->avif( $url );
		if ( null === $avif ) {
			return null;
		}
		$webp = $this->resolver->sibling( $url, Format::Webp );
		if ( null !== $webp ) {
			$second = 'url(' . $q . $webp . $q . ') type(' . $q . 'image/webp' . $q . ')';
		} else {
			$mime   = preg_match( '~\.png(?:[?#]|$)~i', $url ) ? 'image/png' : 'image/jpeg';
			$second = 'url(' . $q . $url . $q . ') type(' . $q . $mime . $q . ')';
		}
		return 'image-set(url(' . $q . $avif . $q . ') type(' . $q . 'image/avif' . $q . '), ' . $second . ')';
	}
}
