<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Integration\Builders;

use Image2WebP\Encoder\Capabilities;
use Image2WebP\Format;
use Image2WebP\Settings;
use WP_UnitTestCase;

/**
 * Elementor (free, the real plugin from the dev dependencies) pages, requested as a visitor would, with the
 * plugin's output buffer doing its work. One page is built from sections, one from containers. Each has an
 * image widget, a background image (in Elementor's generated stylesheet), a background slideshow (its images
 * live in the data-settings JSON) and an image carousel. Every image is converted first by the production
 * converter.
 */
final class ElementorPageTest extends WP_UnitTestCase {

	use FrontEndRequest;

	public function set_up(): void {
		parent::set_up();
		if ( ! did_action( 'elementor/loaded' ) ) {
			$this->markTestSkipped( 'Elementor is not loaded: not installed (composer install brings it), or I2W_TESTS_NO_ELEMENTOR is set.' );
		}
		if ( ! get_option( \Elementor\Core\Kits\Manager::OPTION_ACTIVE ) ) {
			\Elementor\Core\Kits\Manager::create_default_kit();
		}
		$this->set_up_requests( 'twentytwentyfive' );
		$this->wipe( wp_get_upload_dir()['basedir'] . '/elementor' );
	}

	public function tear_down(): void {
		$this->tear_down_requests();
		$this->wipe( wp_get_upload_dir()['basedir'] . '/elementor' );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/** @return array<string,array{0:string}> */
	public static function layouts(): array {
		return array(
			'sections'   => array( 'sections.json' ),
			'containers' => array( 'containers.json' ),
		);
	}

	/** @dataProvider layouts */
	public function test_image_widget_served_webp( string $fixture ): void {
		$page = $this->page( $fixture );
		$html = $this->visit( $page );

		$img  = self::widget_img( $html, $page['widget_id'] );
		$file = pathinfo( (string) get_attached_file( $page['widget'] ), PATHINFO_FILENAME );
		$this->assertMatchesRegularExpression( '~\ssrc="[^"]*/' . $file . '-1024x683\.jpg\.webp"~', $img );
		$this->assertMatchesRegularExpression( '~\ssrcset="[^"]*\.jpg\.webp 1024w~', $img );
		$this->assertDoesNotMatchRegularExpression( '~\.jpg[\s"]~', $img, 'Every srcset candidate is WebP.' );
		self::assertNoConvertedJpegLeft( $html );
	}

	/** @dataProvider layouts */
	public function test_background_served_webp_via_shadow_css( string $fixture ): void {
		$page    = $this->page( $fixture );
		$html    = $this->visit( $page );
		$uploads = wp_get_upload_dir();
		$source  = $uploads['basedir'] . '/elementor/css/post-' . $page['post'] . '.css';

		// Elementor's default (external) print method: the background lives in uploads/elementor/css/post-N.css.
		$this->assertFileExists( $source );
		$this->assertStringContainsString( basename( (string) get_attached_file( $page['background'] ) ) . '"', (string) file_get_contents( $source ) );

		$this->assertSame( 1, preg_match( "~<link[^>]*id='elementor-post-" . $page['post'] . "-css'[^>]*>~", $html, $link ), 'The page links its Elementor stylesheet.' );
		$this->assertSame( 1, preg_match( "~href='" . preg_quote( $uploads['baseurl'], '~' ) . "/image2webp/css/([^'?]+\.css)\?ver=\d+'~", $link[0], $href ), 'The link points at the shadow copy: ' . $link[0] );
		$css = (string) file_get_contents( $uploads['basedir'] . '/image2webp/css/' . $href[1] );
		$this->assertStringContainsString( basename( (string) get_attached_file( $page['background'] ) ) . '.webp', $css );
		self::assertNoConvertedJpegLeft( $css );
	}

	public function test_background_in_inline_css_served_webp(): void {
		update_option( 'elementor_css_print_method', 'internal' );
		$page = $this->page( 'sections.json' );
		$html = $this->visit( $page );

		$this->assertStringNotContainsString( "id='elementor-post-" . $page['post'] . "-css'", $html, 'No stylesheet file in this mode.' );
		$this->assertSame( 1, preg_match( '~<style id="elementor-post-' . $page['post'] . '">(.*?)</style>~s', $html, $style ), 'Elementor prints the page CSS inline.' );
		$this->assertStringContainsString( basename( (string) get_attached_file( $page['background'] ) ) . '.webp', $style[1] );
		self::assertNoConvertedJpegLeft( $html );
	}

	/** @dataProvider layouts */
	public function test_carousel_json_settings_rewritten( string $fixture ): void {
		$page = $this->page( $fixture );
		$html = $this->visit( $page );

		// The background slideshow: Elementor's script reads its images from the data-settings JSON.
		$this->assertSame( 1, preg_match( '~data-settings="([^"]*background_slideshow_gallery[^"]*)"~', $html, $m ) );
		$settings = json_decode( html_entity_decode( $m[1], ENT_QUOTES ), true );
		$urls     = array_column( $settings['background_slideshow_gallery'], 'url' );
		$this->assertCount( 2, $urls );
		foreach ( $page['slides'] as $i => $id ) {
			$this->assertStringEndsWith( '/' . basename( (string) get_attached_file( $id ) ) . '.webp', $urls[ $i ] );
		}

		// The image carousel widget.
		$at = strpos( $html, 'data-id="car1"' );
		$this->assertNotFalse( $at );
		$this->assertSame( 2, preg_match_all( '~<img\b[^>]*class="swiper-slide-image"[^>]*>~', $html, $slides, 0, $at ) );
		foreach ( $slides[0] as $slide ) {
			$this->assertMatchesRegularExpression( '~\ssrc="[^"]*-768x512\.jpg\.webp"~', $slide );
		}
		self::assertNoConvertedJpegLeft( $html );
	}

	public function test_editor_preview_untouched(): void {
		$page  = $this->page( 'sections.json' );
		$query = array( 'elementor-preview' => $page['post'] );
		$file  = pathinfo( (string) get_attached_file( $page['widget'] ), PATHINFO_FILENAME );

		// Someone who cannot edit the page: Elementor renders it as usual, and the plugin still leaves it alone.
		$html = $this->visit( $page, $query );
		$this->assertFalse( $this->buffered );
		$this->assertStringContainsString( $file . '-1024x683.jpg"', self::widget_img( $html, 'img1' ) );
		$this->assertStringNotContainsString( '.webp', $html, 'Nothing on the page is rewritten.' );
		$this->assertStringNotContainsString( '/image2webp/css/', $html, 'No stylesheet is swapped.' );

		// The editor's own preview frame, loaded by an editor: Elementor's scripts draw the page from the
		// original image URLs. The plugin's buffer never starts.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$html = $this->visit( $page, $query );
		$this->assertTrue( \Elementor\Plugin::$instance->preview->is_preview_mode( $page['post'] ), 'Elementor is in preview mode.' );
		$this->assertFalse( $this->buffered );
		$this->assertStringNotContainsString( '.webp', $html );
		$this->assertStringNotContainsString( '<picture', $html );
		$this->assertStringNotContainsString( '/image2webp/css/', $html );

		// The same page without the switch is served WebP: the switch is what kept it out.
		wp_set_current_user( 0 );
		$this->visit( $page );
		$this->assertTrue( $this->buffered );
	}

	/** @dataProvider layouts */
	public function test_avif_mode_picture_markup_valid( string $fixture ): void {
		if ( ! Capabilities::cached()->supports( Format::Avif ) ) {
			$this->markTestSkipped( 'Neither Imagick nor GD can write AVIF on this server.' );
		}
		( new Settings() )->setAvif( true ); // Before converting, so the AVIF copies are made too.
		$page = $this->page( $fixture );
		$html = $this->visit( $page );

		$file = pathinfo( (string) get_attached_file( $page['widget'] ), PATHINFO_FILENAME );
		$this->assertMatchesRegularExpression( '~<picture style="display:contents"><source type="image/avif" srcset="[^"]*' . $file . '-1024x683\.jpg\.avif 1024w[^"]*" sizes="[^"]+"><img\b[^>]*\ssrc="[^"]*' . $file . '-1024x683\.jpg\.webp"~', $html );

		$errors = array();
		set_error_handler(
			static function ( int $level, string $message ) use ( &$errors ): bool {
				$errors[] = $message;
				return true;
			}
		);
		try {
			$doc = \Dom\HTMLDocument::createFromString( $html );
		} finally {
			restore_error_handler();
		}
		$this->assertSame( array(), $errors, 'The page parses as HTML without errors.' );

		$pictures = $doc->querySelectorAll( 'picture' );
		$this->assertGreaterThanOrEqual( 3, $pictures->length, 'The widget image and both carousel images are wrapped.' );
		foreach ( $pictures as $picture ) {
			$children = array();
			foreach ( $picture->children as $child ) {
				$children[] = strtolower( $child->localName );
			}
			$this->assertSame( array( 'source', 'img' ), $children, 'A <picture> holds its <source> then the <img>.' );
			$source = $picture->querySelector( 'source' );
			$this->assertSame( 'image/avif', $source->getAttribute( 'type' ) );
			foreach ( explode( ',', (string) $source->getAttribute( 'srcset' ) ) as $candidate ) {
				$this->assertMatchesRegularExpression( '~\.jpg\.(?:avif|webp) \d+w$~', trim( $candidate ) );
			}
			$this->assertStringEndsWith( '.jpg.webp', (string) $picture->querySelector( 'img' )->getAttribute( 'src' ) );
		}
		$this->assertSame( 0, $doc->querySelectorAll( 'picture picture' )->length, 'Never nested.' );
		self::assertNoConvertedJpegLeft( $html );
	}

	// ---------- helpers ----------

	/**
	 * A published Elementor page from a fixture: the fixture's first image widget shows an uploaded image, the
	 * first top-level section or container gets a background image and an image carousel, and the second gets
	 * a background slideshow. Every image is uploaded and converted.
	 *
	 * @return array{post:int, widget_id:string, widget:int, background:int, slides:list<int>, carousel:list<int>}
	 */
	private function page( string $fixture ): array {
		$ids = array(
			'widget_id'  => 'sections.json' === $fixture ? 'img1' : 'img3',
			'widget'     => $this->upload(),
			'background' => $this->upload( 1100 ),
			'slides'     => array( $this->upload( 500 ), $this->upload( 500 ) ),
			'carousel'   => array( $this->upload( 800 ), $this->upload( 800 ) ),
		);
		foreach ( array( $ids['widget'], $ids['background'], ...$ids['slides'], ...$ids['carousel'] ) as $id ) {
			$this->convert( $id );
		}
		$image = static fn( int $id ): array => array( 'id' => $id, 'url' => wp_get_attachment_url( $id ), 'source' => 'library' );

		$data = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/elementor/' . $fixture ), true );
		$walk = static function ( array $elements ) use ( &$walk, $ids, $image ): array {
			foreach ( $elements as $i => $el ) {
				if ( $el['id'] === $ids['widget_id'] ) {
					$elements[ $i ]['settings']['image']      = $image( $ids['widget'] );
					$elements[ $i ]['settings']['image_size'] = 'large';
				}
				$elements[ $i ]['elements'] = $walk( $el['elements'] ?? array() );
			}
			return $elements;
		};
		$data = $walk( $data );

		$data[0]['settings']['background_background']        = 'classic';
		$data[0]['settings']['background_image']             = $image( $ids['background'] );
		$data[1]['settings']['background_background']        = 'slideshow';
		$data[1]['settings']['background_slideshow_gallery'] = array_map( $image, $ids['slides'] );

		$carousel = array(
			'id'         => 'car1',
			'elType'     => 'widget',
			'widgetType' => 'image-carousel',
			'settings'   => array(
				'carousel'       => array_map( $image, $ids['carousel'] ),
				'thumbnail_size' => 'medium_large',
			),
			'elements'   => array(),
		);
		if ( 'section' === $data[0]['elType'] ) {
			$data[0]['elements'][0]['elements'][] = $carousel; // Into the section's first column.
		} else {
			$data[0]['elements'][] = $carousel;
		}

		$post = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Elementor ' . $fixture ) );
		update_post_meta( $post, '_elementor_edit_mode', 'builder' );
		update_post_meta( $post, '_elementor_template_type', 'wp-page' );
		update_post_meta( $post, '_elementor_version', ELEMENTOR_VERSION );
		update_post_meta( $post, '_elementor_data', wp_slash( (string) wp_json_encode( $data ) ) );
		$ids['post'] = $post;
		return $ids;
	}

	/**
	 * A visitor's view of the page. The first visit has Elementor write its CSS file. The shadow copy is made
	 * only once that file is a few seconds old (it might still be being written), so a later visitor gets it:
	 * the file is aged here instead of waiting.
	 *
	 * @param array{post:int}      $page
	 * @param array<string,scalar> $query
	 */
	private function visit( array $page, array $query = array() ): string {
		$url = add_query_arg( $query, (string) get_permalink( $page['post'] ) );
		$this->request( $url );
		foreach ( glob( wp_get_upload_dir()['basedir'] . '/elementor/css/*.css' ) ?: array() as $css ) {
			touch( $css, time() - 60 );
		}
		return $this->request( $url );
	}

	/** The <img> tag of an image widget. */
	private static function widget_img( string $html, string $widget ): string {
		$at = strpos( $html, 'data-id="' . $widget . '"' );
		self::assertNotFalse( $at, 'Widget ' . $widget . ' was rendered.' );
		self::assertSame( 1, preg_match( '~<img\b[^>]*>~', $html, $m, 0, $at ) );
		return $m[0];
	}
}
