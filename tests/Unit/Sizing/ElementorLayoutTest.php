<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Unit\Sizing;

use Image2WebP\Sizing\ElementorLayout;
use PHPUnit\Framework\TestCase;

final class ElementorLayoutTest extends TestCase {

	/** @var array<int,mixed> */
	private array $sections;

	/** @var array<int,mixed> */
	private array $containers;

	protected function setUp(): void {
		$dir              = dirname( __DIR__, 2 ) . '/fixtures/elementor/';
		$this->sections   = json_decode( (string) file_get_contents( $dir . 'sections.json' ), true );
		$this->containers = json_decode( (string) file_get_contents( $dir . 'containers.json' ), true );
	}

	/** @param array<string,mixed>|null $f */
	private function assertFractions( float $d, float $t, float $m, ?array $f ): void {
		$this->assertNotNull( $f );
		$this->assertEqualsWithDelta( $d, $f['desktop'], 0.001, 'desktop' );
		$this->assertEqualsWithDelta( $t, $f['tablet'], 0.001, 'tablet' );
		$this->assertEqualsWithDelta( $m, $f['mobile'], 0.001, 'mobile' );
	}

	// ---------- sections and columns ----------

	public function test_section_column_third(): void {
		// `_column_size` 33 is the elementor-col-33 class: 33.333%. Taken as exactly a third, never less.
		$this->assertEqualsWithDelta( 1 / 3, ElementorLayout::fractions( $this->sections, 'img1' )['desktop'], 0.000001 );
	}

	public function test_column_size_classes_are_exact_fractions(): void {
		$expect = array( 11 => 1 / 9, 12 => 1 / 8, 14 => 1 / 7, 16 => 1 / 6, 20 => 0.2, 33 => 1 / 3, 66 => 2 / 3, 83 => 5 / 6, 50 => 0.5, 100 => 1.0 );
		foreach ( $expect as $size => $fraction ) {
			$data = array( array( 'id' => 's', 'elType' => 'section', 'settings' => array(), 'elements' => array( array( 'id' => 'c', 'elType' => 'column', 'settings' => array( '_column_size' => $size ), 'elements' => array( array( 'id' => 'i', 'elType' => 'widget', 'widgetType' => 'image', 'settings' => array() ) ) ) ) ) );
			$this->assertEqualsWithDelta( $fraction, ElementorLayout::fractions( $data, 'i' )['desktop'], 0.000001, (string) $size );
		}
		$inline = array( array( 'id' => 's', 'elType' => 'section', 'settings' => array(), 'elements' => array( array( 'id' => 'c', 'elType' => 'column', 'settings' => array( '_column_size' => 33, '_inline_size' => 33 ), 'elements' => array( array( 'id' => 'i', 'elType' => 'widget', 'widgetType' => 'image', 'settings' => array() ) ) ) ) ) );
		$this->assertEqualsWithDelta( 0.33, ElementorLayout::fractions( $inline, 'i' )['desktop'], 0.000001, '`_inline_size` is a literal percentage.' );
	}

	public function test_nested_inner_section(): void {
		$this->assertEqualsWithDelta( 0.25, ElementorLayout::fractions( $this->sections, 'img2' )['desktop'], 0.001 );
	}

	public function test_columns_stack_on_mobile_by_default(): void {
		$this->assertSame( 1.0, ElementorLayout::fractions( $this->sections, 'img1' )['mobile'] );
		$this->assertSame( 1.0, ElementorLayout::fractions( $this->sections, 'img2' )['mobile'] );
	}

	public function test_tablet_inherits_desktop_column_width(): void {
		$this->assertFractions( 1 / 3, 1 / 3, 1.0, ElementorLayout::fractions( $this->sections, 'img1' ) );
		$this->assertFractions( 0.25, 0.25, 1.0, ElementorLayout::fractions( $this->sections, 'img2' ) );
	}

	public function test_inline_size_overrides(): void {
		$f = ElementorLayout::fractions( $this->sections, 'img5' );
		$this->assertFractions( 0.40, 0.60, 1.0, $f );
		$this->assertSame( 1300, $f['width'], 'The section sets its own boxed width.' );
	}

	public function test_boxed_section_is_boxed(): void {
		$f = ElementorLayout::fractions( $this->sections, 'img1' );
		$this->assertTrue( $f['boxed'] );
		$this->assertNull( $f['width'], 'No own width: the kit width applies.' );
		$this->assertTrue( $f['capped'], 'An image widget without a width shows at most its own width.' );
	}

	public function test_full_width_section_not_boxed(): void {
		$this->assertFalse( ElementorLayout::fractions( $this->sections, 'img6' )['boxed'] );
	}

	public function test_image_widget_percent_width_multiplies_and_uncaps(): void {
		$f = ElementorLayout::fractions( $this->sections, 'img6' );
		$this->assertFractions( 0.5, 0.5, 0.5, $f );
		$this->assertFalse( $f['capped'] );
	}

	public function test_image_widget_px_width_is_unknown(): void {
		$this->assertNull( ElementorLayout::fractions( $this->sections, 'img11' ) );
	}

	public function test_widget_custom_percent_width(): void {
		$f = ElementorLayout::fractions( $this->sections, 'img12' );
		$this->assertFractions( 0.25, 0.25, 0.25, $f );
		$this->assertTrue( $f['capped'], 'An empty image width setting counts as unset.' );
	}

	public function test_only_image_widgets(): void {
		$this->assertNull( ElementorLayout::fractions( $this->sections, 'h1' ) );
		$this->assertNull( ElementorLayout::fractions( $this->sections, 'c1' ) );
		$this->assertNull( ElementorLayout::fractions( $this->sections, 'nope' ) );
	}

	// ---------- containers ----------

	public function test_container_percent_width(): void {
		$f = ElementorLayout::fractions( $this->containers, 'img3' );
		$this->assertEqualsWithDelta( 0.5, $f['desktop'], 0.001 );
		$this->assertFractions( 0.5, 0.5, 1.0, $f );
		$this->assertTrue( $f['boxed'], 'Top-level containers are boxed by default.' );
	}

	public function test_container_mobile_width(): void {
		$this->assertFractions( 0.5, 0.5, 0.5, ElementorLayout::fractions( $this->containers, 'img13' ) );
	}

	public function test_container_without_explicit_width_is_unknown(): void {
		$this->assertNull( ElementorLayout::fractions( $this->containers, 'img4' ) );
	}

	public function test_boxed_child_of_row_is_unknown(): void {
		$this->assertNull( ElementorLayout::fractions( $this->containers, 'img15' ) );
	}

	public function test_column_container_children_fill_it(): void {
		$this->assertFractions( 1.0, 1.0, 1.0, ElementorLayout::fractions( $this->containers, 'img7' ) );
		$this->assertFractions( 1.0, 1.0, 1.0, ElementorLayout::fractions( $this->containers, 'img14' ) );
	}

	public function test_full_width_not_boxed(): void {
		$this->assertFalse( ElementorLayout::fractions( $this->containers, 'img7' )['boxed'] );
	}

	public function test_px_container_width_is_unknown(): void {
		$this->assertNull( ElementorLayout::fractions( $this->containers, 'img8' ) );
	}

	public function test_responsive_direction_and_widget_width(): void {
		$f = ElementorLayout::fractions( $this->containers, 'img16' );
		$this->assertFractions( 0.125, 0.125, 0.5, $f );
		$this->assertSame( 1200, $f['width'] );
	}

	/** A boxed row container holding one child (container or widget) with the given settings. */
	private static function inRow( string $type, array $settings, array $row = array( 'flex_direction' => 'row' ) ): array {
		$img   = array( 'id' => 'i', 'elType' => 'widget', 'widgetType' => 'image', 'settings' => 'widget' === $type ? $settings : array() );
		$child = 'widget' === $type ? $img : array( 'id' => 'k', 'elType' => 'container', 'settings' => $settings + array( 'content_width' => 'full' ), 'elements' => array( $img ) );
		return array( array( 'id' => 'r', 'elType' => 'container', 'settings' => $row, 'elements' => array( $child ) ) );
	}

	public function test_flex_grow_or_custom_in_a_row_is_unknown(): void {
		$pct    = array( 'width' => array( 'unit' => '%', 'size' => 30 ) );
		$custom = array( '_element_width' => 'initial', '_element_custom_width' => array( 'unit' => '%', 'size' => 30 ) );
		$this->assertEqualsWithDelta( 0.3, ElementorLayout::fractions( self::inRow( 'container', $pct ), 'i' )['desktop'], 0.001 );
		$this->assertEqualsWithDelta( 0.3, ElementorLayout::fractions( self::inRow( 'widget', $custom ), 'i' )['desktop'], 0.001 );
		foreach ( array( 'grow', 'custom' ) as $size ) {
			foreach ( array( '_flex_size', '_flex_size_tablet', '_flex_size_mobile' ) as $key ) {
				$this->assertNull( ElementorLayout::fractions( self::inRow( 'container', $pct + array( $key => $size ) ), 'i' ), "container $key $size" );
				$this->assertNull( ElementorLayout::fractions( self::inRow( 'widget', $custom + array( $key => $size ) ), 'i' ), "widget $key $size" );
			}
		}
		$this->assertNotNull( ElementorLayout::fractions( self::inRow( 'container', $pct + array( '_flex_size' => 'none' ) ), 'i' ), 'none keeps the width' );
		$this->assertNotNull( ElementorLayout::fractions( self::inRow( 'container', $pct + array( '_flex_size' => 'shrink' ) ), 'i' ), 'shrink only narrows' );
	}

	public function test_flex_grow_only_counts_where_the_parent_is_a_row(): void {
		$pct = array( 'width' => array( 'unit' => '%', 'size' => 30 ), '_flex_size_mobile' => 'grow' );
		$f   = ElementorLayout::fractions( self::inRow( 'container', $pct, array( 'flex_direction' => 'row', 'flex_direction_mobile' => 'column' ) ), 'i' );
		$this->assertNotNull( $f, 'Mobile is a column there: grow does not widen it.' );
		$this->assertNull( ElementorLayout::fractions( self::inRow( 'container', array( 'width' => array( 'unit' => '%', 'size' => 30 ), '_flex_size' => 'grow' ), array( 'flex_direction' => 'row', 'flex_direction_mobile' => 'column' ) ), 'i' ) );
		$column = array( array( 'id' => 'r', 'elType' => 'container', 'settings' => array(), 'elements' => array( array( 'id' => 'i', 'elType' => 'widget', 'widgetType' => 'image', 'settings' => array( '_flex_size' => 'grow' ) ) ) ) );
		$this->assertNotNull( ElementorLayout::fractions( $column, 'i' ), 'In a column container grow changes height, not width.' );
	}

	public function test_flex_grow_in_a_column_widget_wrap_is_unknown(): void {
		$section = static fn( array $widget, string $type = 'widget' ): array => array( array( 'id' => 's', 'elType' => 'section', 'settings' => array(), 'elements' => array( array( 'id' => 'c', 'elType' => 'column', 'settings' => array( '_column_size' => 50 ), 'elements' => array(
			'widget' === $type
				? array( 'id' => 'i', 'elType' => 'widget', 'widgetType' => 'image', 'settings' => $widget )
				: array( 'id' => 'k', 'elType' => 'container', 'settings' => $widget, 'elements' => array( array( 'id' => 'i', 'elType' => 'widget', 'widgetType' => 'image', 'settings' => array() ) ) ),
		) ) ) ) );
		$custom = array( '_element_width' => 'initial', '_element_custom_width' => array( 'unit' => '%', 'size' => 30 ) );
		$this->assertEqualsWithDelta( 0.15, ElementorLayout::fractions( $section( $custom ), 'i' )['desktop'], 0.001 );
		foreach ( array( 'grow', 'custom' ) as $size ) {
			foreach ( array( '_flex_size', '_flex_size_tablet', '_flex_size_mobile', '_flex_size_laptop' ) as $key ) {
				$this->assertNull( ElementorLayout::fractions( $section( $custom + array( $key => $size ) ), 'i' ), "widget $key $size" );
				$this->assertNull( ElementorLayout::fractions( $section( array( $key => $size ) ), 'i' ), "full-width widget $key $size" );
				$this->assertNull( ElementorLayout::fractions( $section( array( $key => $size ), 'container' ), 'i' ), "container $key $size" );
			}
		}
		$this->assertNotNull( ElementorLayout::fractions( $section( $custom + array( '_flex_size' => 'none' ) ), 'i' ) );
		$this->assertNotNull( ElementorLayout::fractions( $section( array(), 'container' ), 'i' ), 'A plain container in the wrap is known.' );
	}

	public function test_negative_side_margin_is_unknown(): void {
		$section = static fn( array $margin ): array => array( array( 'id' => 's', 'elType' => 'section', 'settings' => array(), 'elements' => array( array( 'id' => 'c', 'elType' => 'column', 'settings' => array( '_column_size' => 50 ), 'elements' => array( array( 'id' => 'i', 'elType' => 'widget', 'widgetType' => 'image', 'settings' => $margin ) ) ) ) ) );
		$this->assertNull( ElementorLayout::fractions( $section( array( '_margin' => array( 'unit' => 'px', 'top' => '0', 'right' => '0', 'bottom' => '0', 'left' => '-40' ) ) ), 'i' ) );
		$this->assertNull( ElementorLayout::fractions( $section( array( '_margin_mobile' => array( 'unit' => '%', 'top' => '', 'right' => '-5', 'bottom' => '', 'left' => '' ) ) ), 'i' ) );
		$this->assertNotNull( ElementorLayout::fractions( $section( array( '_margin' => array( 'unit' => 'px', 'top' => '-40', 'right' => '0', 'bottom' => '-10', 'left' => '20' ) ) ), 'i' ), 'Vertical or positive margins do not widen it.' );
	}

	public function test_grid_atomic_and_extra_breakpoints_are_unknown(): void {
		foreach ( array( 'img9', 'img10', 'img17', 'img18' ) as $id ) {
			$this->assertNull( ElementorLayout::fractions( $this->containers, $id ), $id );
		}
	}

	public function test_index_covers_every_known_image_once(): void {
		$index = ElementorLayout::index( $this->containers );
		$this->assertSame( array( 'img3', 'img13', 'img7', 'img14', 'img16' ), array_keys( array_filter( $index ) ) );
	}

	public function test_malformed_data_never_throws(): void {
		$bad = array( 'x', 5, null, array( 'elType' => 'section' ), array( 'id' => 'q', 'elType' => 'section', 'elements' => 'nope', 'settings' => 'x' ), array( 'id' => 'i', 'elType' => 'widget', 'widgetType' => 'image', 'settings' => array( 'width' => 'x', '_element_width' => array() ) ) );
		$this->assertNull( ElementorLayout::fractions( $bad, 'q' ) );
		$this->assertIsArray( ElementorLayout::index( $bad ) );
		$deep = array( 'id' => 'img', 'elType' => 'widget', 'widgetType' => 'image', 'settings' => array() );
		for ( $i = 0; $i < 100; $i++ ) {
			$deep = array( 'id' => 'c' . $i, 'elType' => 'container', 'settings' => array(), 'elements' => array( $deep ) );
		}
		$this->assertNull( ElementorLayout::fractions( array( $deep ), 'img' ), 'Absurd nesting is unknown, not a stack overflow.' );
	}

	// ---------- sizes ----------

	public function test_sizes_string(): void {
		$this->assertSame(
			'(max-width: 767px) 100vw, (max-width: 1024px) 34vw, 380px',
			ElementorLayout::sizes( ElementorLayout::fractions( $this->sections, 'img1' ), 1140, 1024, 767 )
		);
	}

	public function test_sizes_rounds_up_never_down(): void {
		$this->assertSame(
			'(max-width: 767px) 100vw, (max-width: 1024px) 34vw, 380px',
			ElementorLayout::sizes( array( 'desktop' => .333, 'tablet' => .333, 'mobile' => 1.0, 'boxed' => true ), 1140, 1024, 767 )
		);
	}

	public function test_sizes_not_boxed_uses_vw_and_merges_equal_steps(): void {
		$this->assertSame(
			'(max-width: 767px) 100vw, 50vw',
			ElementorLayout::sizes( array( 'desktop' => .5, 'tablet' => .5, 'mobile' => 1.0, 'boxed' => false ), 1140, 1024, 767 )
		);
		$this->assertSame(
			'100vw',
			ElementorLayout::sizes( array( 'desktop' => 1.0, 'tablet' => 1.0, 'mobile' => 1.0, 'boxed' => false ), 1140, 1024, 767 )
		);
	}

	public function test_sizes_uses_own_boxed_width(): void {
		$this->assertSame(
			'(max-width: 767px) 100vw, (max-width: 1024px) 60vw, 520px',
			ElementorLayout::sizes( array( 'desktop' => .4, 'tablet' => .6, 'mobile' => 1.0, 'boxed' => true, 'width' => 1300 ), 1140, 1024, 767 )
		);
	}

	public function test_sizes_capped_by_image_width(): void {
		// A 300px image in a full-width column: never wider than 300px, but narrower on phones.
		$this->assertSame(
			'(max-width: 300px) 100vw, 300px',
			ElementorLayout::sizes( array( 'desktop' => 1.0, 'tablet' => 1.0, 'mobile' => 1.0, 'boxed' => true ), 1140, 1024, 767, 300 )
		);
		// A 1024px image in a third: the column is narrower everywhere.
		$this->assertSame(
			'(max-width: 767px) 100vw, (max-width: 1024px) 34vw, 380px',
			ElementorLayout::sizes( array( 'desktop' => 1 / 3, 'tablet' => 1 / 3, 'mobile' => 1.0, 'boxed' => true ), 1140, 1024, 767, 1024 )
		);
		// A 600px image: full width on small phones, then 600px; the tablet column (50vw) reaches 600px at 1200px.
		$this->assertSame(
			'(max-width: 600px) 100vw, (max-width: 767px) 600px, (max-width: 1024px) 50vw, 570px',
			ElementorLayout::sizes( array( 'desktop' => .5, 'tablet' => .5, 'mobile' => 1.0, 'boxed' => true ), 1140, 1024, 767, 600 )
		);
	}
}
