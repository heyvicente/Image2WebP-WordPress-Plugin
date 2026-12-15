<?php
/**
 * Quality tuning constants.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Conversion;

final class Tuning {

	public const WEBP_MIN        = 50;
	public const WEBP_MAX        = 90;
	public const AVIF_MIN        = 40;
	public const AVIF_MAX        = 80;
	public const WEBP_FIXED      = 78;
	public const AVIF_FIXED      = 55;
	public const SSIM_TARGET     = 0.993;
	public const MAX_ENCODES     = 6;
	public const LUMA_WIDTH      = 512;
	public const REFERENCE_WIDTH = 1024;
	public const SMALL_WIDTH     = 300;
	public const SMALL_BUMP      = 5;
}
