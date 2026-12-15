<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Unit\Conversion;

use Image2WebP\Conversion\QualityTuner;
use Image2WebP\Conversion\Ssim;
use Image2WebP\Conversion\Tuning;
use Image2WebP\Format;
use Image2WebP\Tests\Unit\Fakes\FakeEncoder;
use PHPUnit\Framework\TestCase;

final class QualityTunerTest extends TestCase {
	private string $dir;
	private string $src;
	private FakeEncoder $fake;

	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/i2w-tuner-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir );
		$this->src = $this->dir . '/source.jpg';
		file_put_contents( $this->src, '0' ); // Quality 0 marks the undegraded source.
		$this->fake = new FakeEncoder();
		mkdir( $this->dir . '/tmp' );
	}

	protected function tearDown(): void {
		foreach ( glob( $this->dir . '/tmp/*' ) ?: [] as $f ) {
			unlink( $f );
		}
		rmdir( $this->dir . '/tmp' );
		unlink( $this->src );
		rmdir( $this->dir );
	}

	private function tuner( ?FakeEncoder $fake = null ): QualityTuner {
		return new QualityTuner( $fake ?? $this->fake, $this->dir . '/tmp' );
	}

	public function test_finds_lowest_passing_quality(): void {
		// Brute force: the lowest quality in range whose SSIM meets the target.
		$expected = Tuning::WEBP_MAX;
		$ref      = FakeEncoder::source();
		for ( $q = Tuning::WEBP_MIN; $q <= Tuning::WEBP_MAX; $q++ ) {
			$file = $this->dir . '/brute.q';
			file_put_contents( $file, (string) $q );
			[ $out ] = $this->fake->luma( $file, Tuning::LUMA_WIDTH );
			unlink( $file );
			if ( Ssim::compare( $ref, $out, FakeEncoder::SIDE, FakeEncoder::SIDE ) >= Tuning::SSIM_TARGET ) {
				$expected = $q;
				break;
			}
		}
		$this->assertGreaterThan( Tuning::WEBP_MIN, $expected );
		$this->assertLessThan( Tuning::WEBP_MAX, $expected );
		$this->assertSame( $expected, $this->tuner()->tune( $this->src, Format::Webp ) );
	}

	public function test_never_exceeds_max_encodes(): void {
		$this->tuner()->tune( $this->src, Format::Webp );
		$this->assertLessThanOrEqual( Tuning::MAX_ENCODES, count( $this->fake->qualities ) );
	}

	public function test_returns_max_when_nothing_passes(): void {
		$fake = new FakeEncoder( 100.0 );
		$this->assertSame( Tuning::WEBP_MAX, $this->tuner( $fake )->tune( $this->src, Format::Webp ) );
	}

	public function test_avif_uses_avif_range(): void {
		$this->tuner()->tune( $this->src, Format::Avif );
		$this->assertNotEmpty( $this->fake->qualities );
		foreach ( $this->fake->qualities as $q ) {
			$this->assertGreaterThanOrEqual( Tuning::AVIF_MIN, $q );
			$this->assertLessThanOrEqual( Tuning::AVIF_MAX, $q );
		}
	}

	public function test_cleans_up_temp_files(): void {
		$this->tuner()->tune( $this->src, Format::Webp );
		$this->assertSame( [], glob( $this->dir . '/tmp/*' ) );
	}
}
