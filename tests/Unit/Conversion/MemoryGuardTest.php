<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Unit\Conversion;

use Image2WebP\Conversion\MemoryGuard;
use PHPUnit\Framework\TestCase;

final class MemoryGuardTest extends TestCase {
	public function test_small_image_fits(): void {
		$this->assertTrue( MemoryGuard::fits( 1200, 800, 128 * 1024 * 1024 ) );
	}

	public function test_phone_photo_does_not_fit_in_64mb(): void {
		$this->assertFalse( MemoryGuard::fits( 9000, 6000, 128 * 1024 * 1024 ) );
	}

	public function test_boundary_is_exclusive(): void {
		$need = 100 * 100 * 4 * 3;
		$this->assertFalse( MemoryGuard::fits( 100, 100, $need ) );
		$this->assertTrue( MemoryGuard::fits( 100, 100, $need + 1 ) );
	}
}
