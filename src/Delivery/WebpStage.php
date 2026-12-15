<?php
/**
 * Swaps uploads image URLs for their WebP siblings.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Delivery;

use Image2WebP\Format;

final class WebpStage implements Stage {

	public function __construct( private UrlRewriter $rewriter ) {}

	public function apply( string $html ): string {
		return $this->rewriter->rewrite( $html, Format::Webp );
	}
}
