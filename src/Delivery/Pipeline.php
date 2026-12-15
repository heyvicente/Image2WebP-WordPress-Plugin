<?php
/**
 * Runs the ordered page stages.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Delivery;

/**
 * Pure: no WordPress calls. Never throws; on any failure the input comes back unchanged.
 */
final class Pipeline {

	/** @var list<array{0:int,1:int,2:Stage}> Priority, insertion order, stage. */
	private array $stages = array();
	private bool $sorted  = true;
	private ?\Throwable $error = null;

	public function __construct( private ?Exclusions $exclusions = null ) {}

	/** Lower priorities run first; equal priorities run in the order added. */
	public function add( Stage $stage, int $priority ): void {
		$this->stages[] = array( $priority, count( $this->stages ), $stage );
		$this->sorted   = false;
	}

	/** The failure that made the last process() call return its input, if any. */
	public function lastError(): ?\Throwable {
		return $this->error;
	}

	/**
	 * Protects excluded tags, runs the stages in priority order, then puts the
	 * excluded tags back. Any \Throwable (or a stage that loses a protected tag or
	 * a masked region) makes this return $html exactly as given.
	 */
	public function process( string $html ): string {
		$this->error = null;
		try {
			$this->sort();
			$exclusions = $this->exclusions ?? new Exclusions();
			list( $work, $saved ) = $exclusions->protect( $html );
			// A run of MaskedStages shares one mask of the regions no stage edits, instead of each stage
			// masking and restoring the whole page itself.
			$token  = null;
			$masked = array();
			foreach ( $this->stages as $entry ) {
				$stage = $entry[2];
				if ( $stage instanceof MaskedStage ) {
					if ( null === $token ) {
						$token  = HtmlScanner::token( $work );
						$masked = array();
						$work   = HtmlScanner::mask( $work, $token, $masked, 'i2w-pl', HtmlScanner::MASKED );
					}
					$work = $stage->applyMasked( $work );
					continue;
				}
				if ( null !== $token ) {
					$work  = HtmlScanner::unmask( $work, $token, $masked, 'i2w-pl' );
					$token = null;
				}
				$work = $stage->apply( $work );
			}
			if ( null !== $token ) {
				$work = HtmlScanner::unmask( $work, $token, $masked, 'i2w-pl' );
			}
			foreach ( array_keys( $saved ) as $placeholder ) {
				$placeholder = (string) $placeholder;
				if ( str_contains( $work, $placeholder ) ) {
					continue;
				}
				if ( false === stripos( $work, $placeholder ) ) {
					throw new \UnexpectedValueException( 'A stage removed a protected tag.' );
				}
				// A stage changed the placeholder's letter case (e.g. upper-cased the page): put it back.
				$work = str_ireplace( $placeholder, $placeholder, $work );
			}
			return $exclusions->restore( $work, $saved );
		} catch ( \Throwable $e ) {
			// The placeholders never leave this method, so returning the input is the restored page.
			$this->error = $e;
			return $html;
		}
	}

	private function sort(): void {
		if ( $this->sorted ) {
			return;
		}
		usort(
			$this->stages,
			static fn( array $a, array $b ): int => array( $a[0], $a[1] ) <=> array( $b[0], $b[1] )
		);
		$this->sorted = true;
	}
}
