<?php
/**
 * A stage that can work on a page whose masked regions are already swapped out.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Delivery;

/**
 * The Pipeline masks HtmlScanner::MASKED regions (and comments) once for a run of these stages, instead of
 * each stage masking and restoring the whole page itself.
 */
interface MaskedStage extends Stage {

	/**
	 * Like apply(), for a page whose HtmlScanner::MASKED regions and comments are comment placeholders.
	 * Every placeholder must come back unchanged and in the same order.
	 */
	public function applyMasked( string $work ): string;
}
