<?php
/**
 * Elementor layout maths: how much of the page an image widget spans, per device.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Sizing;

/**
 * Pure: reads a decoded `_elementor_data` tree, no WordPress or Elementor calls. Never throws.
 *
 * A fraction is the widget's share of the content width: of the boxed width when the top-level
 * section/container is boxed, else of the viewport. Anything this cannot be sure of is unknown (null),
 * so the page keeps WordPress's own `sizes`. Every guess errs wide: gaps and padding are ignored,
 * which can only make the image a little larger than needed, never blurry.
 *
 * Rules, checked against Elementor 4.4 (includes/elements/{section,column,container}.php,
 * includes/controls/groups/flex-container.php and assets/css/frontend.css):
 * - Sections are boxed unless `layout` is `full_width`; a boxed section may set its own px `content_width`.
 * - Columns: `_inline_size` (%), else `_column_size` as Elementor's `elementor-col-N` classes render it
 *   (33 → 1/3, 66 → 2/3, 16 → 1/6, 14 → 1/7, 12 → 1/8, 11 → 1/9, 83 → 5/6; others as %). Tablet: `_inline_size_tablet`, else desktop
 *   (the desktop value reaches down to tablet). Mobile: `_inline_size_mobile`, else 100 (columns stack).
 * - Containers: `content_width` defaults to `boxed` for every container (parent or nested; the editor
 *   stores `full` on the nested ones it creates). Only `full` containers have a `width`, which defaults
 *   to 100%. Tablet inherits desktop; on mobile Elementor resets `--width` to 100% unless `width_mobile`.
 * - `flex_direction` defaults to '' (column) for every container: `.e-con.e-flex { --flex-direction: column }`.
 *   A child of a row container needs an explicit % width (`content_width` full), else it is unknown.
 *   A child of a column container fills it unless it sets a % width. Grid containers are unknown.
 * - On a device where the parent is a row, or in a section column's widget wrap (a wrapping flex row), a
 *   child (container or widget) whose `_flex_size` is `grow` or `custom` is unknown: flex sets its width.
 *   A widget with a negative left or right `_margin` is unknown.
 * - Widgets fill their column unless `_element_width` is `initial` with a % custom width ('inherit' is
 *   full width, 'auto' is unknown). In a row container a widget needs that custom width.
 * - Only `image` widgets are indexed. Their own `width` control in % scales the image; any other unit,
 *   or a laptop/extra/widescreen value on any setting read here, is unknown. With no `width`, the image
 *   shows at most its own width attribute (`capped`).
 * - Elementor v4 atomic elements and any other elType are unknown, and so is everything inside them.
 */
final class ElementorLayout {

	private const MAX_DEPTH = 32;

	/** Breakpoints this maths does not model; a value set for one makes the element unknown. */
	private const EXTRA = array( '_laptop', '_tablet_extra', '_mobile_extra', '_widescreen' );

	/** Parent kinds: how a child's own width relates to its parent. */
	private const FILL = 0; // Column, widget wrap, column-direction container: children fill it.
	private const ROW  = 1; // Row-direction container: children need an explicit % width.
	private const WRAP = 2; // A column's widget wrap: children fill it, but it is a wrapping flex row.

	/**
	 * The share of the content width an image widget spans on each device, or null when unknown.
	 *
	 * @param array<mixed> $data Decoded `_elementor_data`.
	 * @return array{desktop:float,tablet:float,mobile:float,boxed:bool,width:?int,capped:bool}|null
	 */
	public static function fractions( array $data, string $widgetId ): ?array {
		return self::index( $data, array( $widgetId ) )[ $widgetId ] ?? null;
	}

	/**
	 * Image widgets whose layout is known, by element id: every one, or only those in $only. With $only,
	 * the tree is first pruned to the branches that lead to them (a light pass), so a page of hundreds of
	 * elements costs little more than the few eager images on it.
	 *
	 * @param array<mixed>      $data Decoded `_elementor_data`.
	 * @param list<string>|null $only Widget ids wanted; null for all.
	 * @return array<string,array{desktop:float,tablet:float,mobile:float,boxed:bool,width:?int,capped:bool}>
	 */
	public static function index( array $data, ?array $only = null ): array {
		$out = array();
		try {
			if ( null !== $only ) {
				$data = self::prune( $data, array_fill_keys( $only, true ), 0 );
			}
			foreach ( $data as $el ) {
				if ( is_array( $el ) ) {
					self::top( $el, $out );
				}
			}
		} catch ( \Throwable ) {
			return array();
		}
		return $out;
	}

	/**
	 * The elements that are, or hold, a wanted widget; each keeps only such children. Rules never look
	 * at siblings, so the layout of what is kept is unchanged.
	 *
	 * @param array<mixed>      $list
	 * @param array<string,true> $wanted
	 * @return list<array<mixed>>
	 */
	private static function prune( array $list, array $wanted, int $depth ): array {
		$kept = array();
		foreach ( $list as $el ) {
			if ( ! is_array( $el ) ) {
				continue;
			}
			$id = $el['id'] ?? null;
			if ( is_string( $id ) && isset( $wanted[ $id ] ) ) {
				$kept[] = $el;
			} elseif ( isset( $el['elements'] ) && is_array( $el['elements'] ) && array() !== $el['elements'] && $depth < self::MAX_DEPTH ) {
				$children = self::prune( $el['elements'], $wanted, $depth + 1 );
				if ( array() !== $children ) {
					$el['elements'] = $children;
					$kept[]         = $el;
				}
			}
		}
		return $kept;
	}

	/**
	 * The `sizes` value for a widget's fractions. Rounds up: too wide is safe, too narrow blurs.
	 *
	 * @param array{desktop:float,tablet:float,mobile:float,boxed:bool,width?:?int} $fractions
	 * @param int|null                                                         $cap The image's own width when it shows no wider.
	 */
	public static function sizes( array $fractions, int $boxedWidth, int $tabletMax, int $mobileMax, ?int $cap = null ): string {
		$boxed = (int) ( $fractions['width'] ?? $boxedWidth );
		$cap   = null !== $cap && $cap > 0 ? $cap : null;
		$steps = array(); // [max viewport or null, value].
		$prev  = 0;
		foreach ( array( array( $mobileMax, $fractions['mobile'] ), array( $tabletMax, $fractions['tablet'] ) ) as list( $max, $f ) ) {
			self::vwStep( $steps, $prev, $max, $f, $cap );
			$prev = $max;
		}
		if ( $fractions['boxed'] ) {
			$px      = self::up( $fractions['desktop'] * $boxed );
			$steps[] = array( null, ( null !== $cap ? min( $px, $cap ) : $px ) . 'px' );
		} else {
			self::vwStep( $steps, $prev, null, $fractions['desktop'], $cap );
		}

		// Neighbours with the same value merge into the wider one.
		$parts = array();
		$count = count( $steps );
		foreach ( $steps as $i => $s ) {
			if ( $i + 1 < $count && $steps[ $i + 1 ][1] === $s[1] ) {
				continue;
			}
			$parts[] = null === $s[0] ? $s[1] : '(max-width: ' . $s[0] . 'px) ' . $s[1];
		}
		return implode( ', ', $parts );
	}

	/**
	 * One device range in vw, split where a capped image stops growing.
	 *
	 * @param list<array{0:?int,1:string}> $steps
	 */
	private static function vwStep( array &$steps, int $from, ?int $max, float $f, ?int $cap ): void {
		$vw = self::up( $f * 100 );
		if ( null !== $cap && ( null === $max || $vw * $max / 100 > $cap ) ) {
			// Above this viewport the image is at its own width.
			$at = (int) floor( $cap * 100 / $vw );
			if ( $at > $from ) {
				$steps[] = array( $at, $vw . 'vw' );
			}
			$steps[] = array( $max, $cap . 'px' );
			return;
		}
		$steps[] = array( $max, $vw . 'vw' );
	}

	private static function up( float $x ): int {
		return (int) ceil( round( $x, 6 ) );
	}

	// ---------- the walk ----------

	/**
	 * A top-level section or container: sets boxed and the base width.
	 *
	 * @param array<mixed>        $el
	 * @param array<string,mixed> $out
	 */
	private static function top( array $el, array &$out ): void {
		$s    = self::settings( $el );
		$type = $el['elType'] ?? null;
		if ( 'section' === $type ) {
			$boxed = 'full_width' !== ( $s['layout'] ?? '' );
			$width = null;
			if ( $boxed ) {
				$w = self::slider( $s, 'content_width' );
				if ( false === $w || ( null !== $w && 'px' !== $w[0] ) ) {
					return;
				}
				$width = null === $w ? null : (int) ceil( $w[1] );
			}
			self::columns( $el, array( 1.0, 1.0, 1.0 ), $boxed, $width, 1, $out );
			return;
		}
		if ( 'container' === $type ) {
			$boxed = 'full' !== ( $s['content_width'] ?? 'boxed' );
			$width = null;
			$own   = array( 1.0, 1.0, 1.0 );
			if ( $boxed ) {
				$w = self::slider( $s, 'boxed_width' );
				if ( false === $w || ( null !== $w && 'px' !== $w[0] ) ) {
					return;
				}
				$width = null === $w ? null : (int) ceil( $w[1] );
			} else {
				$own = self::containerWidth( $s, true );
				if ( null === $own ) {
					return;
				}
			}
			self::children( $el, $own, $boxed, $width, 1, $out );
		}
		// Anything else (Elementor v4 atomic elements, unknown types) is unknown, with all it holds.
	}

	/**
	 * The columns of a section, then what each column holds.
	 *
	 * @param array<mixed>                     $el
	 * @param array{0:float,1:float,2:float}   $base
	 * @param array<string,mixed>              $out
	 */
	private static function columns( array $el, array $base, bool $boxed, ?int $width, int $depth, array &$out ): void {
		foreach ( self::elements( $el, $depth ) as $col ) {
			if ( ! is_array( $col ) || 'column' !== ( $col['elType'] ?? null ) ) {
				continue;
			}
			$s  = self::settings( $col );
			$d  = self::number( $s['_inline_size'] ?? null ) ?? self::columnSize( $s['_column_size'] ?? null );
			$t  = self::number( $s['_inline_size_tablet'] ?? null ) ?? $d;
			$m  = self::number( $s['_inline_size_mobile'] ?? null ) ?? 100.0;
			if ( null === $d || null === $t || max( $d, $t, $m ) > 100 || self::hasExtra( $s, '_inline_size' ) ) {
				continue;
			}
			$f = array( $base[0] * $d / 100, $base[1] * $t / 100, $base[2] * $m / 100 );
			foreach ( self::elements( $col, $depth + 1 ) as $child ) {
				$type = is_array( $child ) ? $child['elType'] ?? null : null;
				if ( 'section' === $type ) { // Inner section: fills the column.
					self::columns( $child, $f, $boxed, $width, $depth + 2, $out );
				} elseif ( 'widget' === $type ) {
					self::widget( $child, $f, array( self::WRAP, self::WRAP, self::WRAP ), $boxed, $width, $out );
				} elseif ( 'container' === $type ) {
					self::child( $child, $f, array( self::WRAP, self::WRAP, self::WRAP ), $boxed, $width, $depth + 2, $out );
				}
			}
		}
	}

	/**
	 * The children of a container whose own fractions are $own.
	 *
	 * @param array<mixed>                   $el
	 * @param array{0:float,1:float,2:float} $own
	 * @param array<string,mixed>            $out
	 */
	private static function children( array $el, array $own, bool $boxed, ?int $width, int $depth, array &$out ): void {
		$s = self::settings( $el );
		if ( 'grid' === ( $s['container_type'] ?? 'flex' ) || self::hasExtra( $s, 'flex_direction' ) ) {
			return;
		}
		$d     = self::kind( $s['flex_direction'] ?? '' );
		$t     = self::kind( $s['flex_direction_tablet'] ?? '', $d );
		$m     = self::kind( $s['flex_direction_mobile'] ?? '', $t );
		$kinds = array( $d, $t, $m );
		foreach ( self::elements( $el, $depth ) as $child ) {
			$type = is_array( $child ) ? $child['elType'] ?? null : null;
			if ( 'widget' === $type ) {
				self::widget( $child, $own, $kinds, $boxed, $width, $out );
			} elseif ( 'container' === $type ) {
				self::child( $child, $own, $kinds, $boxed, $width, $depth + 1, $out );
			}
		}
	}

	/**
	 * A nested container inside a parent of the given kinds.
	 *
	 * @param array<mixed>                   $el
	 * @param array{0:float,1:float,2:float} $base
	 * @param array{0:int,1:int,2:int}       $kinds
	 * @param array<string,mixed>            $out
	 */
	private static function child( array $el, array $base, array $kinds, bool $boxed, ?int $width, int $depth, array &$out ): void {
		$s = self::settings( $el );
		if ( self::flexes( $s, $kinds ) ) {
			return;
		}
		if ( 'full' === ( $s['content_width'] ?? 'boxed' ) ) {
			$w = self::containerWidth( $s, false );
		} else {
			$w = array( null, null, null ); // A boxed container has no width control: 100%.
		}
		if ( null === $w ) {
			return;
		}
		$f = array();
		foreach ( array( 0, 1, 2 ) as $i ) {
			if ( null === $w[ $i ] ) {
				if ( self::ROW === $kinds[ $i ] && 2 !== $i ) {
					return; // No explicit width in a row: flex decides.
				}
				$w[ $i ] = 1.0; // Fills a column container; on mobile, Elementor resets the width to 100%.
			}
			$f[ $i ] = $base[ $i ] * $w[ $i ];
		}
		self::children( $el, $f, $boxed, $width, $depth, $out );
	}

	/**
	 * Records an image widget's fractions.
	 *
	 * @param array<mixed>                   $el
	 * @param array{0:float,1:float,2:float} $base
	 * @param array{0:int,1:int,2:int}       $kinds
	 * @param array<string,mixed>            $out
	 */
	private static function widget( array $el, array $base, array $kinds, bool $boxed, ?int $width, array &$out ): void {
		$id = $el['id'] ?? null;
		if ( 'image' !== ( $el['widgetType'] ?? null ) || ! is_string( $id ) || '' === $id ) {
			return;
		}
		$s = self::settings( $el );
		if ( in_array( $s['_position'] ?? '', array( 'absolute', 'fixed' ), true ) || self::flexes( $s, $kinds ) || self::pulledOut( $s ) ) {
			return;
		}
		$own = self::widgetWidth( $s );
		$img = self::percents( $s, 'width' );
		if ( null === $own || null === $img ) {
			return;
		}
		$f = array();
		foreach ( array( 0, 1, 2 ) as $i ) {
			if ( null === $own[ $i ] ) {
				if ( self::ROW === $kinds[ $i ] ) {
					return;
				}
				$own[ $i ] = 1.0;
			}
			$f[ $i ] = $base[ $i ] * $own[ $i ] * ( $img[ $i ] ?? 1.0 );
		}
		$out[ $id ] = array(
			'desktop' => $f[0],
			'tablet'  => $f[1],
			'mobile'  => $f[2],
			'boxed'   => $boxed,
			'width'   => $width,
			'capped'  => null === $img[0] && null === $img[1] && null === $img[2],
		);
	}

	// ---------- settings readers ----------

	/**
	 * A `_column_size` as the share Elementor's stylesheet gives it: its `elementor-col-N` classes stand for
	 * thirds, sixths, sevenths, eighths and ninths (33 is 33.333%), so those are taken exactly.
	 */
	private static function columnSize( mixed $v ): ?float {
		$n = self::number( $v );
		if ( null === $n ) {
			return null;
		}
		return match ( floor( $n ) === $n ? (int) $n : 0 ) {
			11      => 100 / 9,
			12      => 100 / 8,
			14      => 100 / 7,
			16      => 100 / 6,
			33      => 100 / 3,
			66      => 200 / 3,
			83      => 500 / 6,
			default => $n,
		};
	}

	/**
	 * True when, on a device where the parent is a row (or a column's widget wrap, a wrapping flex row), the
	 * element grows or has a custom flex size: flex then decides its width.
	 *
	 * @param array<string,mixed>      $s
	 * @param array{0:int,1:int,2:int} $kinds
	 */
	private static function flexes( array $s, array $kinds ): bool {
		if ( self::hasExtra( $s, '_flex_size' ) ) {
			return true;
		}
		$size = '';
		foreach ( array( '', '_tablet', '_mobile' ) as $i => $suffix ) {
			$v    = $s[ '_flex_size' . $suffix ] ?? '';
			$size = is_string( $v ) && '' !== $v ? $v : $size;
			if ( self::FILL !== $kinds[ $i ] && ( 'grow' === $size || 'custom' === $size ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * True when a widget has a negative left or right margin on any device: it then spills past its column.
	 *
	 * @param array<string,mixed> $s
	 */
	private static function pulledOut( array $s ): bool {
		foreach ( array( '', '_tablet', '_mobile', '_laptop', '_tablet_extra', '_mobile_extra', '_widescreen' ) as $suffix ) {
			$m = $s[ '_margin' . $suffix ] ?? null;
			if ( ! is_array( $m ) ) {
				continue;
			}
			foreach ( array( 'left', 'right' ) as $side ) {
				if ( isset( $m[ $side ] ) && is_numeric( $m[ $side ] ) && (float) $m[ $side ] < 0 ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * A widget's own width per device: a fraction, or null for the default (fill, or flex in a row).
	 *
	 * @param array<string,mixed> $s
	 * @return array{0:?float,1:?float,2:?float}|null Null when unknown.
	 */
	private static function widgetWidth( array $s ): ?array {
		if ( self::hasExtra( $s, '_element_width' ) || self::hasExtra( $s, '_element_custom_width' ) ) {
			return null;
		}
		$out  = array();
		$mode = '';
		$size = null;
		foreach ( array( '', '_tablet', '_mobile' ) as $i => $suffix ) {
			$m    = $s[ '_element_width' . $suffix ] ?? '';
			$mode = is_string( $m ) && '' !== $m ? $m : $mode;
			$w    = self::slider( $s, '_element_custom_width' . $suffix );
			if ( false === $w ) {
				return null;
			}
			$size = $w ?? $size;
			if ( '' === $mode ) {
				$out[ $i ] = null;
			} elseif ( 'inherit' === $mode ) {
				$out[ $i ] = 1.0;
			} elseif ( 'initial' === $mode && null !== $size && '%' === $size[0] ) {
				$out[ $i ] = $size[1] / 100;
			} else {
				return null;
			}
		}
		return $out;
	}

	/**
	 * A full-width container's own width per device, or null when not a %.
	 *
	 * @param array<string,mixed> $s
	 * @return array{0:?float,1:?float,2:?float}|null Desktop and tablet null when unset; mobile null when unset.
	 */
	private static function containerWidth( array $s, bool $topLevel ): ?array {
		$w = self::percents( $s, 'width', false );
		if ( null === $w ) {
			return null;
		}
		if ( $topLevel ) {
			return array( $w[0] ?? 1.0, $w[1] ?? 1.0, $w[2] ?? 1.0 );
		}
		return $w;
	}

	/**
	 * A responsive slider in % per device (tablet inherits desktop; mobile inherits tablet when
	 * $mobileInherits), or null when any device uses another unit.
	 *
	 * @param array<string,mixed> $s
	 * @return array{0:?float,1:?float,2:?float}|null
	 */
	private static function percents( array $s, string $key, bool $mobileInherits = true ): ?array {
		if ( self::hasExtra( $s, $key ) ) {
			return null;
		}
		$out  = array();
		$last = null;
		foreach ( array( '', '_tablet', '_mobile' ) as $i => $suffix ) {
			$w = self::slider( $s, $key . $suffix );
			if ( false === $w || ( null !== $w && '%' !== $w[0] ) ) {
				return null;
			}
			if ( null !== $w ) {
				$last = $w[1] / 100;
			} elseif ( 2 === $i && ! $mobileInherits ) {
				$last = null;
			}
			$out[ $i ] = $last;
		}
		return $out;
	}

	/**
	 * A slider value: [unit, size], null when unset, false when malformed or not positive.
	 *
	 * @param array<string,mixed> $s
	 * @return array{0:string,1:float}|null|false
	 */
	private static function slider( array $s, string $key ): array|null|false {
		if ( ! isset( $s[ $key ] ) || '' === $s[ $key ] ) {
			return null;
		}
		$v = $s[ $key ];
		if ( ! is_array( $v ) ) {
			return false;
		}
		if ( ! isset( $v['size'] ) || '' === $v['size'] ) {
			return null;
		}
		$size = self::number( $v['size'] );
		$unit = $v['unit'] ?? 'px';
		if ( null === $size || ! is_string( $unit ) ) {
			return false;
		}
		return array( $unit, $size );
	}

	/** A positive number from a setting, or null. */
	private static function number( mixed $v ): ?float {
		if ( ( is_int( $v ) || is_float( $v ) || ( is_string( $v ) && is_numeric( $v ) ) ) && (float) $v > 0 && (float) $v <= 100000 ) {
			return (float) $v;
		}
		return null;
	}

	private static function kind( mixed $direction, int $inherit = self::FILL ): int {
		if ( ! is_string( $direction ) || '' === $direction ) {
			return $inherit;
		}
		return str_starts_with( $direction, 'row' ) ? self::ROW : self::FILL;
	}

	/** @param array<string,mixed> $s */
	private static function hasExtra( array $s, string $key ): bool {
		foreach ( self::EXTRA as $suffix ) {
			$v = $s[ $key . $suffix ] ?? null;
			if ( null !== $v && '' !== $v && ! ( is_array( $v ) && ( ! isset( $v['size'] ) || '' === $v['size'] ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array<mixed> $el
	 * @return array<string,mixed>
	 */
	private static function settings( array $el ): array {
		$s = $el['settings'] ?? null;
		return is_array( $s ) ? $s : array();
	}

	/**
	 * @param array<mixed> $el
	 * @return array<mixed> Children, not yet checked to be arrays.
	 */
	private static function elements( array $el, int $depth ): array {
		$list = $el['elements'] ?? null;
		return is_array( $list ) && $depth <= self::MAX_DEPTH ? $list : array();
	}
}
