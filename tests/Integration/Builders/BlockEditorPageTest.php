<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Integration\Builders;

use WP_UnitTestCase;

/**
 * A block editor page (Image, Gallery and Cover blocks) on a block theme, requested as a visitor would, with
 * the plugin's output buffer doing its work. Every image is converted first by the production converter.
 */
final class BlockEditorPageTest extends WP_UnitTestCase {

	use FrontEndRequest;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_requests( 'twentytwentyfive' );
	}

	public function tear_down(): void {
		$this->tear_down_requests();
		parent::tear_down();
	}

	public function test_image_gallery_cover_blocks(): void {
		$image   = $this->upload();
		$gallery = array( $this->upload( 700 ), $this->upload( 700 ) );
		$cover   = $this->upload( 1100 );
		$fixed   = $this->upload( 1100 );
		foreach ( array( $image, ...$gallery, $cover, $fixed ) as $id ) {
			$this->convert( $id );
		}

		$content = self::image_block( $image, 'large' )
			. '<!-- wp:gallery {"linkTo":"none"} --><figure class="wp-block-gallery has-nested-images columns-default is-cropped">'
			. self::image_block( $gallery[0], 'large' ) . self::image_block( $gallery[1], 'large' )
			. '</figure><!-- /wp:gallery -->'
			// A Cover block shows its image as an <img>...
			. sprintf(
				'<!-- wp:cover {"url":"%1$s","id":%2$d,"dimRatio":50} --><div class="wp-block-cover"><img class="wp-block-cover__image-background wp-image-%2$d" alt="" src="%1$s" data-object-fit="cover"/><span aria-hidden="true" class="wp-block-cover__background has-background-dim"></span><div class="wp-block-cover__inner-container"><!-- wp:paragraph --><p>Cover</p><!-- /wp:paragraph --></div></div><!-- /wp:cover -->',
				esc_url( (string) wp_get_attachment_url( $cover ) ),
				$cover
			)
			// ...and with "Fixed background" on, as a CSS background on a <div>.
			. sprintf(
				'<!-- wp:cover {"url":"%1$s","id":%2$d,"hasParallax":true,"dimRatio":50} --><div class="wp-block-cover has-parallax"><div class="wp-block-cover__image-background wp-image-%2$d has-parallax" style="background-position:50%% 50%%;background-image:url(%1$s)"></div><span aria-hidden="true" class="wp-block-cover__background has-background-dim"></span><div class="wp-block-cover__inner-container"><!-- wp:paragraph --><p>Fixed</p><!-- /wp:paragraph --></div></div><!-- /wp:cover -->',
				esc_url( (string) wp_get_attachment_url( $fixed ) ),
				$fixed
			);
		$post = self::factory()->post->create( array( 'post_status' => 'publish', 'post_content' => $content ) );

		$html = $this->request( (string) get_permalink( $post ) );
		$this->assertTrue( $this->buffered );

		$name = static fn( int $id ): string => preg_quote( pathinfo( (string) get_attached_file( $id ), PATHINFO_FILENAME ), '~' );
		// Image block: src and srcset.
		$img = self::img( $html, $image );
		$this->assertMatchesRegularExpression( '~\ssrc="[^"]*/' . $name( $image ) . '-1024x683\.jpg\.webp"~', $img );
		$this->assertMatchesRegularExpression( '~\ssrcset="[^"]*/' . $name( $image ) . '-1024x683\.jpg\.webp 1024w~', $img );
		// Gallery block: both images.
		foreach ( $gallery as $id ) {
			$this->assertMatchesRegularExpression( '~\ssrc="[^"]*/' . $name( $id ) . '\.jpg\.webp"~', self::img( $html, $id ) );
		}
		$this->assertStringContainsString( '<figure class="wp-block-gallery', $html );
		// Cover block: the image, and the fixed background.
		$img = self::img( $html, $cover );
		$this->assertStringContainsString( 'wp-block-cover__image-background', $img );
		$this->assertMatchesRegularExpression( '~\ssrc="[^"]*/' . $name( $cover ) . '\.jpg\.webp"~', $img );
		$this->assertMatchesRegularExpression( '~class="wp-block-cover__image-background wp-image-' . $fixed . ' has-parallax" style="[^"]*background-image:url\([^)]*/' . $name( $fixed ) . '\.jpg\.webp\)~', $html );

		self::assertNoConvertedJpegLeft( $html );
	}

	/** The <img> tag of an attachment, found by its wp-image-ID class. */
	private static function img( string $html, int $id ): string {
		self::assertSame( 1, preg_match( '~<img\b[^>]*\sclass="[^"]*\bwp-image-' . $id . '\b[^>]*>~', $html, $m ), 'Image ' . $id . ' was rendered.' );
		return $m[0];
	}

	private static function image_block( int $id, string $size ): string {
		return sprintf(
			'<!-- wp:image {"id":%1$d,"sizeSlug":"%2$s","linkDestination":"none"} --><figure class="wp-block-image size-%2$s"><img src="%3$s" alt="" class="wp-image-%1$d"/></figure><!-- /wp:image -->',
			$id,
			$size,
			esc_url( (string) wp_get_attachment_image_url( $id, $size ) )
		);
	}
}
