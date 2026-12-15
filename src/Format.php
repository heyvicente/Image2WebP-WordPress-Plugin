<?php
/**
 * Output image formats.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP;

enum Format: string {
	case Webp = 'webp';
	case Avif = 'avif';

	public function extension(): string {
		return $this->value;
	}

	public function mime(): string {
		return 'image/' . $this->value;
	}
}
