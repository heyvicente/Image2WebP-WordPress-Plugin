<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Integration\Sizing;

use Image2WebP\Plugin;
use Image2WebP\Sizing\ElementorEagerStage;
use WP_UnitTestCase;

/**
 * Real Elementor (the wpackagist dev dependency) rendering real pages.
 */
final class ElementorEagerStageTest extends WP_UnitTestCase {

	private const IMG1 = '(max-width: 767px) 100vw, (max-width: 1024px) 34vw, 380px';

	private string $work;

	/** @var list<int> */
	private array $uploaded = [];

	/** @var array<int,string> Attachment id => loading attribute to force. */
	private array $loading = [];

	public function set_up(): void {
		parent::set_up();
		if ( ! did_action( 'elementor/loaded' ) ) {
			$this->markTestSkipped( 'Elementor is not loaded: not installed (composer install brings it), or I2W_TESTS_NO_ELEMENTOR is set.' );
		}
		// A site that has run Elementor has a kit (made on activation); its CSS needs one.
		if ( ! get_option( \Elementor\Core\Kits\Manager::OPTION_ACTIVE ) ) {
			\Elementor\Core\Kits\Manager::create_default_kit();
		}
		$this->work = sys_get_temp_dir() . '/i2w-el-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->work );
		add_filter(
			'wp_get_attachment_image_attributes',
			function ( array $attr, $attachment ): array {
				$attr['loading'] = $this->loading[ $attachment->ID ] ?? 'eager';
				if ( 'eager' === $attr['loading'] ) {
					unset( $attr['loading'] );
				}
				return $attr;
			},
			10,
			2
		);
	}

	public function tear_down(): void {
		foreach ( $this->uploaded as $id ) {
			wp_delete_attachment( $id, true );
		}
		foreach ( glob( $this->work . '/*' ) ?: [] as $f ) {
			unlink( $f );
		}
		if ( is_dir( $this->work ) ) {
			rmdir( $this->work );
		}
		parent::tear_down();
	}

	private function upload(): int {
		$path = $this->work . '/el-' . bin2hex( random_bytes( 3 ) ) . '.jpg';
		$src  = imagecreatefromjpeg( dirname( __DIR__, 2 ) . '/fixtures/calibration/photo-large-33772.jpg' );
		imagejpeg( imagescale( $src, 1600, 1067 ), $path, 80 );
		$id               = self::factory()->attachment->create_upload_object( $path );
		$this->uploaded[] = $id;
		return $id;
	}

	/**
	 * An Elementor page from a fixture, with every image widget pointing at an uploaded attachment.
	 *
	 * @param array<string,int> $images Widget id => attachment id.
	 */
	private function page( string $fixture, array $images ): int {
		$data = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/elementor/' . $fixture ), true );
		$walk = static function ( array $elements ) use ( &$walk, $images ): array {
			foreach ( $elements as $i => $el ) {
				if ( isset( $images[ $el['id'] ] ) ) {
					$id                                     = $images[ $el['id'] ];
					$elements[ $i ]['settings']['image']      = array( 'id' => $id, 'url' => wp_get_attachment_url( $id ), 'source' => 'library' );
					$elements[ $i ]['settings']['image_size'] = 'large';
				}
				$elements[ $i ]['elements'] = $walk( $el['elements'] ?? array() );
			}
			return $elements;
		};
		$post = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		update_post_meta( $post, '_elementor_edit_mode', 'builder' );
		update_post_meta( $post, '_elementor_template_type', 'wp-page' );
		update_post_meta( $post, '_elementor_version', ELEMENTOR_VERSION );
		update_post_meta( $post, '_elementor_data', wp_slash( (string) wp_json_encode( $walk( $data ) ) ) );
		// The first render runs Elementor's one-time data migrations (page and kit), which write meta and so
		// empty the meta cache. Real pages have long been through them.
		\Elementor\Plugin::$instance->kits_manager->get_kit_for_frontend();
		\Elementor\Plugin::$instance->frontend->get_builder_content_for_display( $post );
		return $post;
	}

	private function render( int $post ): string {
		// Elementor loads the kit to enqueue its CSS (as on every front-end page), then renders the page.
		self::fresh_request();
		\Elementor\Plugin::$instance->kits_manager->get_kit_for_frontend();
		return \Elementor\Plugin::$instance->frontend->get_builder_content_for_display( $post );
	}

	/** Nothing in the object cache, and no document objects kept by Elementor from earlier "requests". */
	private static function fresh_request(): void {
		wp_cache_flush();
		$documents = new \ReflectionProperty( \Elementor\Plugin::$instance->documents, 'documents' );
		$documents->setValue( \Elementor\Plugin::$instance->documents, array() );
	}

	private function queries(): int {
		global $wpdb;
		return $wpdb->num_queries;
	}

	/** The <img> tag of an image widget. */
	private static function img( string $html, string $widget ): string {
		$at = strpos( $html, 'data-id="' . $widget . '"' );
		self::assertNotFalse( $at, 'Widget ' . $widget . ' was rendered.' );
		self::assertSame( 1, preg_match( '~<img\b[^>]*>~', $html, $m, 0, $at ) );
		return $m[0];
	}

	public function test_eager_widget_img_gets_layout_sizes(): void {
		$post     = $this->page( 'sections.json', array( 'img1' => $this->upload(), 'img2' => $this->upload() ) );
		$pipeline = Plugin::build_pipeline();
		$html     = $this->render( $post );
		$this->assertStringContainsString( 'sizes="(max-width: 1024px) 100vw, 1024px"', self::img( $html, 'img1' ), 'WordPress sizes before.' );

		$before = $this->queries();
		$out    = $pipeline->process( $html );
		$this->assertSame( 0, $this->queries() - $before, 'The whole pipeline, eager stage included, adds no query to a rendered Elementor page.' );
		$this->assertStringContainsString( 'sizes="' . self::IMG1 . '"', self::img( $out, 'img1' ) );
		$this->assertStringContainsString( 'sizes="(max-width: 767px) 100vw, (max-width: 1024px) 25vw, 285px"', self::img( $out, 'img2' ) );
	}

	public function test_lazy_img_untouched(): void {
		$lazy                   = $this->upload();
		$this->loading[ $lazy ] = 'lazy';
		$post                   = $this->page( 'sections.json', array( 'img1' => $lazy, 'img2' => $this->upload() ) );
		$pipeline               = Plugin::build_pipeline();
		$out                    = $pipeline->process( $this->render( $post ) );
		$img                    = self::img( $out, 'img1' );
		$this->assertStringContainsString( 'loading="lazy"', $img );
		$this->assertStringContainsString( 'sizes="auto, (max-width: 1024px) 100vw, 1024px"', $img, 'Only SizesStage touched it.' );
		$this->assertStringContainsString( '25vw', self::img( $out, 'img2' ) );
	}

	public function test_unknown_layout_keeps_wp_sizes(): void {
		$post     = $this->page( 'sections.json', array( 'img11' => $this->upload() ) );
		$pipeline = Plugin::build_pipeline();
		$out      = $pipeline->process( $this->render( $post ) );
		$this->assertStringContainsString( 'sizes="(max-width: 1024px) 100vw, 1024px"', self::img( $out, 'img11' ) );
	}

	public function test_excluded_img_untouched(): void {
		$skip = $this->upload();
		add_filter(
			'wp_get_attachment_image_attributes',
			static function ( array $attr, $attachment ) use ( $skip ): array {
				if ( $attachment->ID === $skip ) {
					$attr['class'] .= ' i2w-skip';
				}
				return $attr;
			},
			20,
			2
		);
		$post = $this->page( 'sections.json', array( 'img1' => $skip ) );
		$out  = Plugin::build_pipeline()->process( $this->render( $post ) );
		$this->assertStringContainsString( 'sizes="(max-width: 1024px) 100vw, 1024px"', self::img( $out, 'img1' ) );
	}

	public function test_containers_page(): void {
		if ( ! \Elementor\Plugin::$instance->experiments->is_feature_active( 'container' ) ) {
			$this->markTestSkipped( 'Containers are off in this Elementor.' );
		}
		$post = $this->page( 'containers.json', array( 'img3' => $this->upload(), 'img4' => $this->upload() ) );
		$out  = Plugin::build_pipeline()->process( $this->render( $post ) );
		$this->assertStringContainsString( 'sizes="(max-width: 767px) 100vw, (max-width: 1024px) 50vw, 570px"', self::img( $out, 'img3' ) );
		$this->assertStringContainsString( 'sizes="(max-width: 1024px) 100vw, 1024px"', self::img( $out, 'img4' ), 'Row child without a width: unknown.' );
	}

	public function test_meta_fallback_reads_only_cached_meta(): void {
		$post = $this->page( 'sections.json', array( 'img1' => $this->upload() ) );
		$html = $this->render( $post );

		// Built after the render, so it never saw Elementor's data: it reads the meta WordPress already holds.
		$stage  = ElementorEagerStage::fromElementor();
		$before = $this->queries();
		$out    = $stage->apply( $html );
		$this->assertSame( 0, $this->queries() - $before );
		$this->assertStringContainsString( 'sizes="' . self::IMG1 . '"', self::img( $out, 'img1' ) );

		// Meta not in memory: no query, WordPress's sizes stay.
		wp_cache_flush();
		$stage  = ElementorEagerStage::fromElementor();
		$before = $this->queries();
		$this->assertSame( $html, $stage->apply( $html ) );
		$this->assertSame( 0, $this->queries() - $before );
	}

	public function test_kit_width_and_breakpoints(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) ); // Elementor saves kits for editors only.
		$kit = \Elementor\Plugin::$instance->kits_manager->create_new_kit( 'Test kit', array( 'container_width' => array( 'unit' => 'px', 'size' => 1300 ), 'viewport_mobile' => 799, 'viewport_tablet' => 1099 ) );
		wp_set_current_user( 0 );
		$this->assertGreaterThan( 0, $kit );

		$post     = $this->page( 'sections.json', array( 'img1' => $this->upload() ) );
		$pipeline = Plugin::build_pipeline();
		$html     = $this->render( $post );

		$before = $this->queries();
		$this->assertSame( array( 1300, 1099, 799 ), ElementorEagerStage::elementorDevices() );
		$out = $pipeline->process( $html );
		$this->assertSame( 0, $this->queries() - $before, 'Kit and breakpoints come from memory.' );
		$this->assertStringContainsString( 'sizes="(max-width: 799px) 100vw, (max-width: 1099px) 34vw, 434px"', self::img( $out, 'img1' ) );
	}

	public function test_default_kit_gives_default_widths(): void {
		$this->render( $this->page( 'sections.json', array() ) );
		$this->assertSame( array( 1140, 1024, 767 ), ElementorEagerStage::elementorDevices() );
	}

	public function test_kit_not_in_memory_changes_nothing(): void {
		$post     = $this->page( 'sections.json', array( 'img1' => $this->upload() ) );
		$pipeline = Plugin::build_pipeline();
		self::fresh_request();
		$html = \Elementor\Plugin::$instance->frontend->get_builder_content_for_display( $post );
		wp_cache_delete( (int) get_option( \Elementor\Core\Kits\Manager::OPTION_ACTIVE ), 'post_meta' );

		$before = $this->queries();
		$this->assertNull( ElementorEagerStage::elementorDevices() );
		$out = $pipeline->process( $html );
		$this->assertSame( 0, $this->queries() - $before );
		$this->assertStringContainsString( 'sizes="(max-width: 1024px) 100vw, 1024px"', self::img( $out, 'img1' ) );
	}
}
