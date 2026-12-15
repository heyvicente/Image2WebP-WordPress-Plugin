<?php
/**
 * Per-attachment conversion record, stored in post meta.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Conversion;

use Image2WebP\Format;

final class Record {

	public const META         = '_i2w';
	public const STATE_META   = '_i2w_state';
	public const MAX_ATTEMPTS = 3;

	public string $state     = 'pending';
	public int $attempts     = 0;
	public ?string $error    = null;
	public ?string $sourceFile = null;
	public bool $force       = false;

	/** @var array<string,int> Quality used, keyed by format value. */
	public array $quality = [];

	/** @var array<string, array<string, array{state:string, bytes:int, source_bytes:int}>> */
	public array $files = [];

	/** @var list<string> */
	public array $extraSizes = [];

	/** @var list<string> Extra size names a backfill was already tried for (success or not). */
	public array $extraSizesTried = [];

	public function __construct( public readonly int $id ) {}

	public static function load( int $id ): self {
		$r    = new self( $id );
		$data = get_post_meta( $id, self::META, true );
		if ( is_array( $data ) ) {
			$r->attempts   = (int) ( $data['attempts'] ?? 0 );
			$r->error      = isset( $data['error'] ) ? (string) $data['error'] : null;
			$r->quality    = array_map( 'intval', (array) ( $data['quality'] ?? [] ) );
			$r->files      = (array) ( $data['files'] ?? [] );
			$r->extraSizes = array_values( array_map( 'strval', (array) ( $data['extra_sizes'] ?? [] ) ) );
			$r->extraSizesTried = array_values( array_map( 'strval', (array) ( $data['extra_sizes_tried'] ?? [] ) ) );
			$r->sourceFile = isset( $data['source_file'] ) ? (string) $data['source_file'] : null;
			$r->force      = (bool) ( $data['force'] ?? false );
		}
		$state    = get_post_meta( $id, self::STATE_META, true );
		$r->state = in_array( $state, [ 'pending', 'done', 'failed' ], true ) ? $state : 'pending';
		return $r;
	}

	public function save(): void {
		$this->saveData();
		update_post_meta( $this->id, self::STATE_META, $this->state );
	}

	/** Saves the record but not the queue state (`_i2w_state`). */
	public function saveData(): void {
		update_post_meta(
			$this->id,
			self::META,
			[
				'attempts'    => $this->attempts,
				'error'       => $this->error,
				'quality'     => $this->quality,
				'files'       => $this->files,
				'extra_sizes' => $this->extraSizes,
				'extra_sizes_tried' => $this->extraSizesTried,
				'source_file' => $this->sourceFile,
				'force'       => $this->force,
			]
		);
	}

	/** True only for outputs this plugin wrote and still owns. */
	public function hasOutput( string $filename, Format $f ): bool {
		return 'converted' === ( $this->files[ $filename ][ $f->value ]['state'] ?? null );
	}

	/**
	 * Absolute paths of the sibling files this plugin wrote.
	 *
	 * @return list<string>
	 */
	public function ourFiles( string $dir ): array {
		$dir   = rtrim( $dir, '/\\' );
		$paths = [];
		foreach ( $this->files as $filename => $formats ) {
			$filename = (string) $filename;
			if ( str_contains( $filename, '/' ) || str_contains( $filename, '\\' ) || ! is_array( $formats ) ) {
				continue; // Records hold basenames only; anything else is not ours to touch.
			}
			foreach ( $formats as $value => $entry ) {
				$format = Format::tryFrom( (string) $value );
				if ( null !== $format && 'converted' === ( $entry['state'] ?? null ) ) {
					$paths[] = $dir . '/' . $filename . '.' . $format->extension();
				}
			}
		}
		return $paths;
	}
}
