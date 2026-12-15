<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Unit\Delivery;

use Image2WebP\Delivery\Pipeline;
use Image2WebP\Delivery\Stage;
use PHPUnit\Framework\TestCase;

final class PipelineTest extends TestCase {

	private function stage( \Closure $fn ): Stage {
		return new class( $fn ) implements Stage {
			public function __construct( private \Closure $fn ) {}

			public function apply( string $html ): string {
				return ( $this->fn )( $html );
			}
		};
	}

	public function test_stages_run_in_priority_order(): void {
		$p = new Pipeline();
		$p->add( $this->stage( fn( string $h ): string => $h . 'A' ), 20 );
		$p->add( $this->stage( fn( string $h ): string => $h . 'B' ), 10 );
		$this->assertSame( 'xBA', $p->process( 'x' ) );
	}

	public function test_equal_priorities_run_in_the_order_added(): void {
		$p = new Pipeline();
		foreach ( array( '1', '2', '3' ) as $c ) {
			$p->add( $this->stage( fn( string $h ): string => $h . $c ), 10 );
		}
		$this->assertSame( 'x123', $p->process( 'x' ) );
	}

	public function test_exception_returns_input(): void {
		$p = new Pipeline();
		$p->add( $this->stage( fn( string $h ): string => $h . 'A' ), 10 );
		$p->add( $this->stage( static function ( string $h ): string {
			throw new \RuntimeException( 'boom' );
		} ), 20 );
		$input = '<html><meta property="og:image" content="x"><p>hi</p></html>';
		$this->assertSame( $input, $p->process( $input ) );
		$this->assertSame( 'boom', $p->lastError()?->getMessage() );
	}

	public function test_type_error_from_a_stage_returns_input(): void {
		$p = new Pipeline();
		$p->add( $this->stage( fn( string $h ) => null ), 10 ); // Returns null where a string is required.
		$this->assertSame( 'x', $p->process( 'x' ) );
		$this->assertInstanceOf( \TypeError::class, $p->lastError() );
	}

	public function test_a_clean_run_clears_the_last_error(): void {
		$fail = true;
		$p    = new Pipeline();
		$p->add( $this->stage( static function ( string $h ) use ( &$fail ): string {
			if ( $fail ) {
				throw new \RuntimeException( 'once' );
			}
			return $h;
		} ), 10 );
		$p->process( 'x' );
		$fail = false;
		$p->process( 'x' );
		$this->assertNull( $p->lastError() );
	}

	public function test_excluded_tags_untouched_by_all_stages(): void {
		$p = new Pipeline();
		$p->add( $this->stage( fn( string $h ): string => strtoupper( $h ) ), 10 );
		$html = '<html><head><meta property="og:image" content="https://ex.test/a.jpg"></head><body><p>hello</p></body></html>';
		$this->assertSame(
			'<HTML><HEAD><meta property="og:image" content="https://ex.test/a.jpg"></HEAD><BODY><P>HELLO</P></BODY></HTML>',
			$p->process( $html )
		);
	}

	public function test_skip_marked_subtrees_are_untouched(): void {
		$p = new Pipeline();
		$p->add( $this->stage( fn( string $h ): string => strtoupper( $h ) ), 10 );
		$out = $p->process( '<div data-i2w-skip><b>keep</b></div><i>go</i>' );
		$this->assertSame( '<div data-i2w-skip><b>keep</b></div><I>GO</I>', $out );
	}

	public function test_a_stage_that_drops_a_protected_tag_makes_the_page_unchanged(): void {
		$p = new Pipeline();
		$p->add( $this->stage( fn( string $h ): string => (string) preg_replace( '~<!--.*?-->~', '', $h ) ), 10 );
		$html = '<html><meta property="og:image" content="x"><p>a</p></html>';
		$this->assertSame( $html, $p->process( $html ) );
		$this->assertNotNull( $p->lastError() );
	}

	public function test_no_stages_returns_the_page_as_is(): void {
		$html = '<html><meta property="og:image" content="x"></html>';
		$this->assertSame( $html, ( new Pipeline() )->process( $html ) );
	}
}
