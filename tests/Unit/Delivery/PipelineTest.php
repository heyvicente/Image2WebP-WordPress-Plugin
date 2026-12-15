<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Unit\Delivery;

use Image2WebP\Delivery\MaskedStage;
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

	/** @param list<string> $seen What applyMasked() received, in order. */
	private function masked( \Closure $fn, array &$seen ): MaskedStage {
		return new class( $fn, $seen ) implements MaskedStage {
			/** @param list<string> $seen */
			public function __construct( private \Closure $fn, private array &$seen ) {}

			public function apply( string $html ): string {
				throw new \LogicException( 'The pipeline calls applyMasked().' );
			}

			public function applyMasked( string $work ): string {
				$this->seen[] = $work;
				return ( $this->fn )( $work );
			}
		};
	}

	public function test_masked_stages_share_one_mask(): void {
		$seen = array();
		$p    = new Pipeline();
		$p->add( $this->masked( fn( string $h ): string => str_replace( '<p>', '<p class="a">', $h ), $seen ), 10 );
		$p->add( $this->masked( fn( string $h ): string => str_replace( '<p class="a">', '<p class="a b">', $h ), $seen ), 15 );
		$html = '<html><script>var s = "<p>";</script><!-- <p> --><p>x</p></html>';
		$this->assertSame( '<html><script>var s = "<p>";</script><!-- <p> --><p class="a b">x</p></html>', $p->process( $html ) );
		$this->assertCount( 2, $seen );
		$this->assertStringNotContainsString( 'var s', $seen[0], 'Scripts are masked.' );
		$this->assertStringNotContainsString( '<!-- <p> -->', $seen[0], 'Comments are masked.' );
		$this->assertSame( str_replace( '<p>x', '<p class="a">x', $seen[0] ), $seen[1], 'The second stage gets the first one\'s masked output: one mask.' );
	}

	public function test_plain_stage_between_masked_ones_sees_the_whole_page(): void {
		$seen  = array();
		$plain = array();
		$p     = new Pipeline();
		$p->add( $this->masked( fn( string $h ): string => $h . '<i>1</i>', $seen ), 10 );
		$p->add(
			$this->stage(
				function ( string $h ) use ( &$plain ): string {
					$plain[] = $h;
					return $h . '<i>2</i>';
				}
			),
			20
		);
		$p->add( $this->masked( fn( string $h ): string => $h . '<i>3</i>', $seen ), 30 );
		$out = $p->process( '<script>x</script>' );
		$this->assertSame( '<script>x</script><i>1</i><i>2</i><i>3</i>', $out );
		$this->assertSame( array( '<script>x</script><i>1</i>' ), $plain );
	}

	public function test_masked_stage_that_drops_or_copies_a_region_makes_the_page_unchanged(): void {
		foreach ( array( fn( string $h ): string => (string) preg_replace( '~<!--.*?-->~', '', $h ), fn( string $h ): string => $h . $h ) as $fn ) {
			$seen = array();
			$p    = new Pipeline();
			$p->add( $this->masked( $fn, $seen ), 10 );
			$html = '<html><script>x</script><p>a</p></html>';
			$this->assertSame( $html, $p->process( $html ) );
			$this->assertInstanceOf( \UnexpectedValueException::class, $p->lastError() );
		}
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
