<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Integration\Sizing;

use Image2WebP\Delivery\AvifStage;
use Image2WebP\Delivery\Pipeline;
use Image2WebP\Delivery\SiblingResolver;
use Image2WebP\Delivery\UrlRewriter;
use Image2WebP\Plugin;
use Image2WebP\Sizing\AttachmentLookup;
use Image2WebP\Sizing\SizesStage;
use WP_UnitTestCase;

final class SizesStageTest extends WP_UnitTestCase {

	private string $work;
	private string $base;

	/** @var list<int> */
	private array $uploaded = [];

	public function set_up(): void {
		parent::set_up();
		wp_cache_flush();
		$this->work = sys_get_temp_dir() . '/i2w-sizes-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->work );
		$this->base = (string) wp_get_upload_dir()['baseurl'];
	}

	public function tear_down(): void {
		foreach ( $this->uploaded as $id ) {
			$dir = dirname( (string) get_attached_file( $id ) );
			foreach ( glob( $dir . '/*.avif' ) ?: [] as $f ) {
				unlink( $f );
			}
			wp_delete_attachment( $id, true );
		}
		foreach ( glob( $this->work . '/*' ) ?: [] as $f ) {
			unlink( $f );
		}
		rmdir( $this->work );
		parent::tear_down();
	}

	private function stage(): SizesStage {
		return new SizesStage( $this->base, new AttachmentLookup() );
	}

	private function upload( int $width = 2000 ): int {
		$path = $this->work . '/pic' . $width . '-' . bin2hex( random_bytes( 3 ) ) . '.jpg';
		$src  = imagecreatefromjpeg( dirname( __DIR__, 2 ) . '/fixtures/calibration/photo-large-33772.jpg' );
		imagejpeg( imagescale( $src, $width, (int) round( $width * 2 / 3 ) ), $path, 85 );
		$id               = self::factory()->attachment->create_upload_object( $path );
		$this->uploaded[] = $id;
		return $id;
	}

	/** URL of one named size of an attachment. */
	private function sizeUrl( int $id, string $size ): string {
		$meta = wp_get_attachment_metadata( $id );
		return dirname( wp_get_attachment_url( $id ) ) . '/' . $meta['sizes'][ $size ]['file'];
	}

	private function queries(): int {
		global $wpdb;
		return $wpdb->num_queries;
	}

	// ---------- sizes on images that already have a srcset ----------

	public function test_lazy_img_with_srcset_gets_auto(): void {
		$out = $this->stage()->apply( '<img loading="lazy" srcset="a.jpg 300w, b.jpg 600w" sizes="(max-width: 800px) 100vw, 800px" src="a.jpg">' );
		$this->assertStringContainsString( 'sizes="auto, (max-width: 800px) 100vw, 800px"', $out );
	}

	public function test_auto_not_duplicated(): void {
		foreach ( [ 'auto, 100vw', 'AUTO, 100vw', 'auto,100vw', ' auto ,100vw', 'auto' ] as $sizes ) {
			$tag = '<img loading="lazy" srcset="a.jpg 300w, b.jpg 600w" sizes="' . $sizes . '" src="a.jpg">';
			$this->assertSame( $tag, $this->stage()->apply( $tag ), $sizes );
		}
	}

	public function test_eager_img_sizes_untouched(): void {
		$tag = '<img srcset="a.jpg 300w, b.jpg 600w" sizes="(max-width: 800px) 100vw, 800px" src="a.jpg" width="800">';
		$this->assertSame( $tag, $this->stage()->apply( $tag ) );
		$tag = '<img loading="eager" srcset="a.jpg 300w, b.jpg 600w" sizes="50vw" src="a.jpg">';
		$this->assertSame( $tag, $this->stage()->apply( $tag ) );
	}

	public function test_eager_img_without_sizes_gets_fixed_value_only_when_width_known(): void {
		$out = $this->stage()->apply( '<img srcset="a.jpg 300w, b.jpg 600w" src="a.jpg" width="640">' );
		$this->assertStringContainsString( ' sizes="(max-width: 640px) 100vw, 640px"', $out );
		$this->assertStringNotContainsString( 'auto', $out );
		foreach ( [ '<img srcset="a.jpg 300w, b.jpg 600w" src="a.jpg">', '<img srcset="a.jpg 300w, b.jpg 600w" src="a.jpg" width="50%">' ] as $tag ) {
			$this->assertSame( $tag, $this->stage()->apply( $tag ) );
		}
	}

	public function test_lazy_img_without_sizes(): void {
		$out = $this->stage()->apply( '<img loading="lazy" srcset="a.jpg 300w, b.jpg 600w" src="a.jpg" width="640" />' );
		$this->assertSame( '<img loading="lazy" srcset="a.jpg 300w, b.jpg 600w" src="a.jpg" width="640" sizes="auto, (max-width: 640px) 100vw, 640px" />', $out );
		$out = $this->stage()->apply( '<img loading="lazy" srcset="a.jpg 300w, b.jpg 600w" src="a.jpg">' );
		$this->assertSame( '<img loading="lazy" srcset="a.jpg 300w, b.jpg 600w" src="a.jpg" sizes="auto, 100vw">', $out );
	}

	public function test_loading_lazy_matched_case_insensitively_quoted_or_not(): void {
		foreach ( [ 'loading=lazy', 'loading="LAZY"', "loading='Lazy'", 'LOADING=lazy' ] as $attr ) {
			$out = $this->stage()->apply( '<img ' . $attr . ' srcset="a.jpg 300w, b.jpg 600w" src="a.jpg" sizes="100vw">' );
			$this->assertStringContainsString( 'sizes="auto, 100vw"', $out, $attr );
		}
	}

	public function test_original_quoting_is_kept(): void {
		$out = $this->stage()->apply( "<img loading='lazy' srcset='a.jpg 300w, b.jpg 600w' sizes='(max-width: 5px) 1px' src=a.jpg>" );
		$this->assertSame( "<img loading='lazy' srcset='a.jpg 300w, b.jpg 600w' sizes='auto, (max-width: 5px) 1px' src=a.jpg>", $out );
		$out = $this->stage()->apply( '<img loading=lazy srcset="a.jpg 300w, b.jpg 600w" sizes=100vw src="a.jpg">' );
		$this->assertSame( '<img loading=lazy srcset="a.jpg 300w, b.jpg 600w" sizes="auto, 100vw" src="a.jpg">', $out );
	}

	public function test_img_in_picture_gets_auto_but_no_srcset(): void {
		$out = $this->stage()->apply( '<picture><source srcset="a.avif"><img loading="lazy" srcset="a.jpg 300w, b.jpg 600w" sizes="100vw" src="a.jpg"></picture>' );
		$this->assertStringContainsString( 'sizes="auto, 100vw"', $out );
	}

	public function test_masked_regions_are_not_touched(): void {
		$html = '<script>var a = \'<img loading="lazy" srcset="a 1w, b 2w" src="a">\';</script><!-- <img loading="lazy" srcset="a 1w, b 2w" src="a"> -->'
			. '<noscript><img loading="lazy" srcset="a 1w, b 2w" src="a"></noscript><svg><foreignObject><img loading="lazy" srcset="a 1w, b 2w" src="a"></foreignObject></svg>'
			. '<div data-x=\'<img loading="lazy" srcset="a 1w, b 2w" src="a">\'></div>';
		$this->assertSame( $html, $this->stage()->apply( $html ) );
	}

	// ---------- bare attachment images ----------

	public function test_bare_attachment_img_gets_srcset(): void {
		$id  = $this->upload();
		$out = $this->stage()->apply( '<img src="' . wp_get_attachment_url( $id ) . '" loading="lazy">' );
		$this->assertMatchesRegularExpression( '/srcset="[^"]*-450x\d+\.jpg 450w/', $out );
		$this->assertStringContainsString( 'sizes="auto, ', $out );
		$this->assertStringStartsWith( '<img src="' . wp_get_attachment_url( $id ) . '" loading="lazy" srcset="', $out );
	}

	public function test_bare_size_file_img_resolved(): void {
		$id  = $this->upload();
		$url = $this->sizeUrl( $id, 'medium_large' );
		$out  = $this->stage()->apply( '<img src="' . $url . '" width="768" height="512">' );
		$this->assertMatchesRegularExpression( '/ srcset="[^"]*-450x\d+\.jpg 450w/', $out );
		$this->assertStringContainsString( ' sizes="(max-width: 768px) 100vw, 768px"', $out, 'Eager: no auto.' );
		$this->assertStringContainsString( $url . ' 768w', $out );
	}

	public function test_sizes_use_matched_width_when_no_width_attribute(): void {
		$id  = $this->upload();
		$out = $this->stage()->apply( '<img src="' . $this->sizeUrl( $id, 'medium_large' ) . '" loading="lazy">' );
		$this->assertStringContainsString( ' sizes="auto, (max-width: 768px) 100vw, 768px"', $out );
	}

	public function test_scaled_and_edited_attachments_resolve(): void {
		$id   = $this->upload();
		$file = get_post_meta( $id, '_wp_attached_file', true );
		// An edited attachment keeps the -e file as its main file; its size files strip back to it.
		$edited = preg_replace( '~\.jpg$~', '-e1700000000000.jpg', $file );
		update_post_meta( $id, '_wp_attached_file', $edited );
		$stem         = substr( $edited, 0, -4 );
		$meta         = wp_get_attachment_metadata( $id );
		$meta['file'] = $edited;
		foreach ( $meta['sizes'] as $k => $s ) {
			$meta['sizes'][ $k ]['file'] = basename( $stem ) . '-' . $s['width'] . 'x' . $s['height'] . '.jpg';
		}
		wp_update_attachment_metadata( $id, $meta );
		wp_cache_flush();
		$dir = dirname( $edited );
		$dir = '.' === $dir ? '' : $dir . '/';
		$url = $this->base . '/' . $dir . $meta['sizes']['medium_large']['file'];
		$out = $this->stage()->apply( '<img src="' . $url . '" width="768">' );
		$this->assertStringContainsString( ' srcset="', $out );
	}

	public function test_non_attachment_img_untouched(): void {
		$tag = '<img src="https://example.org/wp-content/themes/x/logo.png" loading="lazy"><img src="' . $this->base . '/2026/12/not-an-attachment-300x200.jpg" loading="lazy">';
		$this->assertSame( $tag, $this->stage()->apply( $tag ) );
	}

	public function test_unknown_size_file_is_left_alone(): void {
		$id  = $this->upload();
		$tag = '<img src="' . preg_replace( '~\.jpg$~', '-999x999.jpg', wp_get_attachment_url( $id ) ) . '" loading="lazy">';
		$this->assertSame( $tag, $this->stage()->apply( $tag ) );
	}

	public function test_images_that_must_not_get_a_srcset(): void {
		$id  = $this->upload();
		$url = wp_get_attachment_url( $id );
		foreach ( [ 'data-src', 'data-srcset', 'data-lazy-src', 'data-lazy-srcset', 'data-original', 'data-lazy' ] as $attr ) {
			$tag = '<img src="' . $url . '" loading="lazy" ' . $attr . '="x.jpg">';
			$this->assertSame( $tag, $this->stage()->apply( $tag ), $attr );
		}
		$tag = '<picture><source srcset="a.avif"><img src="' . $url . '"></picture>';
		$this->assertSame( $tag, $this->stage()->apply( $tag ) );
		$tag = '<img src="' . $url . '" srcset="">';
		$this->assertSame( $tag, $this->stage()->apply( $tag ) );
	}

	public function test_srcset_failure_leaves_tag_unchanged(): void {
		$id  = $this->upload();
		$tag = '<img src="' . wp_get_attachment_url( $id ) . '" loading="lazy">';
		add_filter( 'wp_calculate_image_srcset', '__return_false' );
		$this->assertSame( $tag, $this->stage()->apply( $tag ) );
	}

	public function test_query_string_in_src_is_ignored_and_kept(): void {
		$id  = $this->upload();
		$tag = '<img src="' . wp_get_attachment_url( $id ) . '?ver=3" loading="lazy">';
		$out = $this->stage()->apply( $tag );
		$this->assertStringContainsString( ' srcset="', $out );
		$this->assertStringContainsString( 'src="' . wp_get_attachment_url( $id ) . '?ver=3"', $out );
	}

	// ---------- queries ----------

	public function test_one_query_for_many_bare_images_and_none_after(): void {
		$ids  = [ $this->upload(), $this->upload(), $this->upload() ];
		$html = '';
		for ( $i = 0; $i < 10; $i++ ) {
			$id    = $ids[ $i % 3 ];
			$url   = 0 === $i % 2 ? wp_get_attachment_url( $id ) : $this->sizeUrl( $id, 'medium_large' );
			$html .= '<img src="' . $url . '" loading="lazy" width="300">';
		}
		wp_cache_flush();
		$before = $this->queries();
		$out    = $this->stage()->apply( $html );
		$this->assertSame( 1, $this->queries() - $before, 'Exactly one query for ten bare images.' );
		$this->assertSame( 10, substr_count( $out, ' srcset="' ) );

		$before = $this->queries();
		$this->assertSame( $out, $this->stage()->apply( $html ) );
		$this->assertSame( 0, $this->queries() - $before, 'A second pass in the same request is served from the cache.' );
	}

	public function test_no_query_without_bare_uploads_images(): void {
		$html   = '<img src="https://cdn.test/a.jpg"><img src="a.jpg" srcset="a.jpg 1w, b.jpg 2w" loading="lazy"><p>No images.</p>';
		$before = $this->queries();
		$this->stage()->apply( $html );
		$this->assertSame( 0, $this->queries() - $before );
	}

	public function test_second_request_is_served_from_the_object_cache(): void {
		$id   = $this->upload();
		$html = '<img src="' . wp_get_attachment_url( $id ) . '" loading="lazy">';
		$out  = $this->stage()->apply( $html );
		$before = $this->queries();
		$this->assertSame( $out, $this->stage()->apply( $html ), 'A new stage (fresh request memo) gives the same result.' );
		$this->assertSame( 0, $this->queries() - $before );
	}

	public function test_attachment_without_metadata_costs_one_query_and_is_left_alone(): void {
		$ok  = $this->upload();
		$bad = $this->upload();
		delete_post_meta( $bad, '_wp_attachment_metadata' );
		wp_cache_flush();
		$html   = '<img src="' . wp_get_attachment_url( $ok ) . '" loading="lazy"><img src="' . wp_get_attachment_url( $bad ) . '" loading="lazy">';
		$before = $this->queries();
		$out    = $this->stage()->apply( $html );
		$this->assertSame( 1, $this->queries() - $before );
		$this->assertSame( 1, substr_count( $out, ' srcset="' ) );
		$this->assertStringEndsWith( '<img src="' . wp_get_attachment_url( $bad ) . '" loading="lazy">', $out );
	}

	public function test_changing_attachment_metadata_makes_the_next_lookup_fresh(): void {
		$id   = $this->upload();
		$html = '<img src="' . wp_get_attachment_url( $id ) . '" loading="lazy">';
		$out  = $this->stage()->apply( $html );
		$this->assertStringContainsString( ' srcset="', $out );

		$meta = wp_get_attachment_metadata( $id );
		$meta['sizes'] = [];
		wp_update_attachment_metadata( $id, $meta );
		$after_update = $this->queries();
		$this->assertSame( $html, $this->stage()->apply( $html ), 'The stale cached srcset is not served.' );
		$this->assertSame( 1, $this->queries() - $after_update, 'A fresh lookup: one query.' );
	}

	public function test_invalidation_adds_no_query(): void {
		$id     = $this->upload();
		$before = $this->queries();
		\Image2WebP\Sizing\AttachmentLookup::invalidate();
		\Image2WebP\Sizing\AttachmentLookup::on_meta_change( 1, $id, '_wp_attachment_metadata' );
		$this->assertSame( 0, $this->queries() - $before );
	}

	public function test_post_meta_cache_is_primed_so_other_code_adds_no_query(): void {
		$id = $this->upload();
		wp_cache_flush();
		$this->stage()->apply( '<img src="' . wp_get_attachment_url( $id ) . '" loading="lazy">' );
		$before = $this->queries();
		get_post_meta( $id, '_wp_attachment_image_alt', true );
		get_post_meta( $id, '_wp_attached_file', true );
		$this->assertSame( 0, $this->queries() - $before );
	}

	public function test_at_most_two_hundred_distinct_files_are_looked_up(): void {
		$id   = $this->upload();
		$url  = wp_get_attachment_url( $id );
		$html = '';
		for ( $i = 0; $i < 205; $i++ ) {
			$html .= '<img src="' . $this->base . '/2026/12/nope-' . $i . '.jpg">';
		}
		$html  .= '<img src="' . $url . '" loading="lazy">'; // The 206th distinct file: left as it was.
		$before = $this->queries();
		$out    = $this->stage()->apply( $html );
		$this->assertLessThanOrEqual( 1, $this->queries() - $before );
		$this->assertSame( $html, $out );
	}

	/**
	 * Strict budget: left out of the default suites, run with `composer test:perf`.
	 *
	 * @group perf
	 */
	public function test_fifty_bare_images_cost_under_5ms_beyond_the_query(): void {
		$urls = [];
		for ( $n = 0; $n < 5; $n++ ) {
			$id = $this->upload( 1600 );
			foreach ( wp_get_attachment_metadata( $id )['sizes'] as $name => $s ) {
				$urls[] = $this->sizeUrl( $id, $name );
			}
			$urls[] = wp_get_attachment_url( $id );
		}
		$html = '';
		for ( $i = 0; $i < 50; $i++ ) {
			$html .= '<div class="elementor-widget-container"><img width="640" height="427" src="' . $urls[ $i % count( $urls ) ] . '" class="attachment-large size-large" alt="Photo ' . $i . '" loading="lazy" /></div>';
		}
		wp_cache_flush();
		$t     = hrtime( true );
		$out   = $this->stage()->apply( $html );
		$cold  = ( hrtime( true ) - $t ) / 1e6;
		$this->assertGreaterThanOrEqual( 40, substr_count( $out, ' srcset="' ) );

		$medians = [];
		for ( $batch = 0; $batch < 3; $batch++ ) {
			$times = [];
			for ( $i = 0; $i < 30; $i++ ) { // Warm object cache: no query, a fresh stage like a new request.
				$t       = hrtime( true );
				$this->stage()->apply( $html );
				$times[] = ( hrtime( true ) - $t ) / 1e6;
			}
			sort( $times );
			$medians[] = ( $times[14] + $times[15] ) / 2;
		}
		$median = min( $medians );
		fwrite( STDERR, sprintf( "\n[perf] 50 bare attachment images: cold %.2f ms (with the one query), warm median %.2f ms\n", $cold, $median ) );
		$this->assertLessThan( 5.0, $median );
	}

	// ---------- safety ----------

	public function test_hostile_input_is_fast_and_unchanged(): void {
		$inputs = [
			str_repeat( '<img src="' . $this->base . '/a.jpg" ', 30000 ),
			str_repeat( '<img loading="lazy" srcset="a 1w, b 2w" ', 20000 ),
			'<img ' . str_repeat( 'a="b" ', 170000 ),
			str_repeat( '<img "', 170000 ),
			'<img src="' . str_repeat( '\'"', 500000 ),
		];
		$inputs[] = str_repeat( 'x', 1000000 ); // 1 MB of text.
		$inputs[] = str_repeat( '<img src="' . $this->base . '/a.jpg"', 20000 ) . str_repeat( ' ', 1000000 );
		foreach ( $inputs as $in ) {
			$t   = microtime( true );
			$out = $this->stage()->apply( $in );
			$this->assertLessThan( 2.0, microtime( true ) - $t );
			$this->assertSame( $in, $out );
		}
	}

	// ---------- pipeline ----------

	public function test_avif_stage_copies_the_new_srcset_into_its_source(): void {
		$id   = $this->upload();
		$meta = wp_get_attachment_metadata( $id );
		$dir  = dirname( (string) get_attached_file( $id ) );
		touch( (string) get_attached_file( $id ) . '.avif' );
		foreach ( $meta['sizes'] as $s ) {
			touch( $dir . '/' . $s['file'] . '.avif' );
		}
		$up       = wp_get_upload_dir();
		$resolver = new SiblingResolver( (string) $up['baseurl'], (string) $up['basedir'] );
		$rewriter = new UrlRewriter( $resolver, (string) $up['baseurl'] );
		$pipeline = new Pipeline();
		$pipeline->add( new AvifStage( $resolver, $rewriter ), 20 );
		$pipeline->add( $this->stage(), 10 ); // Added last, but priority 10 runs first.
		$out = $pipeline->process( '<img src="' . wp_get_attachment_url( $id ) . '" loading="lazy" width="500">' );

		$this->assertMatchesRegularExpression( '~<picture style="display:contents"><source type="image/avif" srcset="[^"]*-450x\d+\.jpg\.avif 450w[^"]*" sizes="auto, \(max-width: 500px\) 100vw, 500px"><img ~', $out );
		$this->assertStringContainsString( ' srcset="', substr( $out, strpos( $out, '<img ' ) ) );
	}

	public function test_production_pipeline_adds_srcset_for_bare_images(): void {
		$id  = $this->upload();
		$out = Plugin::build_pipeline()->process( '<img src="' . wp_get_attachment_url( $id ) . '" loading="lazy">' );
		$this->assertStringContainsString( ' srcset="', $out );
		$this->assertStringContainsString( 'sizes="auto, ', $out );
	}
}
