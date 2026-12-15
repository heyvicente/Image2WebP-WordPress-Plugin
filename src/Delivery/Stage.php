<?php
/**
 * One step of the output pipeline.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Delivery;

interface Stage {

	/** Takes the page HTML and returns it transformed. May throw; the pipeline then keeps the original page. */
	public function apply( string $html ): string;
}
