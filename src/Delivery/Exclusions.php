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

	// A tag with quote-aware attributes, so a ">" inside an attribute value does not end it early.
	private const TAG = '<[a-z][^\s>/]*+(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>';

	/**
	 * @return array{0: string, 1: array<string,string>} Protected HTML and placeholder => original tag.
	 */
	public function protect( string $html ): array {
		$meta = false !== stripos( $html, 'og:image' ) || false !== stripos( $html, 'twitter:image' ) || false !== stripos( $html, 'icon' );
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

		if ( $meta ) {
			$html = $this->replace(
				'~<(?:meta|link)(?=[\s/>])(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>~i',
				fn( array $m ): string => $this->isMetaOrIcon( $m[0] ) ? $stash( $m[0] ) : $m[0],
				$html
			);
		}
		if ( $skip ) {
			$html = $this->replace(
				'~' . self::TAG . '~i',
				fn( array $m ): string => $this->isSkipped( $m[0] ) ? $stash( $m[0] ) : $m[0],
				$html
			);
		}
		return array( $html, $saved );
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
				if ( null !== $v && preg_match( '~^\s*(?:og:image|twitter:image)~i', $v ) ) {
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
