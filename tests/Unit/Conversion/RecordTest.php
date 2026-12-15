<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Unit\Conversion;

use Image2WebP\Conversion\Record;
use PHPUnit\Framework\TestCase;

final class RecordTest extends TestCase {

	public function test_our_files_skips_entries_that_are_not_basenames(): void {
		$r        = new Record( 1 );
		$entry    = [ 'webp' => [ 'state' => 'converted', 'bytes' => 1, 'source_bytes' => 2 ] ];
		$r->files = [
			'a.jpg'              => $entry,
			'../../etc/b.jpg'    => $entry,
			'sub/c.jpg'          => $entry,
			'..\\..\\d.jpg'      => $entry,
			'e.jpg'              => [ 'webp' => [ 'state' => 'foreign' ] ],
		];

		$this->assertSame( [ '/up/a.jpg.webp' ], $r->ourFiles( '/up' ) );
	}

	public function test_our_files_only_have_our_format_extensions(): void {
		$entry    = [ 'state' => 'converted', 'bytes' => 1, 'source_bytes' => 2 ];
		$r        = new Record( 1 );
		$r->files = [
			'a.jpg' => [
				'webp' => $entry,
				'avif' => $entry,
				'php'  => $entry,
				''     => $entry,
				'webp/../../x' => $entry,
				0      => $entry,
			],
		];

		$this->assertSame( [ '/up/a.jpg.webp', '/up/a.jpg.avif' ], $r->ourFiles( '/up' ) );
	}
}
