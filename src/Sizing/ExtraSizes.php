<?php
/**
 * In-between image sizes that keep every srcset step small.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Sizing;

final class ExtraSizes {

	public const SIZES = [
		'i2w-450'  => 450,
		'i2w-640'  => 640,
		'i2w-1280' => 1280,
	];

	/** True while this plugin writes attachment metadata, so its own writes can be ignored. */
	public static bool $updating = false;

	/** Registers the sizes (new uploads get them from core) and hides them from size pickers. */
	public static function register(): void {
		foreach ( self::SIZES as $name => $width ) {
			add_image_size( $name, $width, 0, false );
		}
		/*
		 * Elementor's image-size control builds its list in
		 * Group_Control_Image_Size::get_all_image_sizes(), which applies this same
		 * core filter, so one hook covers the block editor, the classic editor and Elementor.
		 */
		add_filter( 'image_size_names_choose', [ self::class, 'hide_from_pickers' ], PHP_INT_MAX );
	}

	/**
	 * @param array<string,string> $sizes Size slug => label.
	 * @return array<string,string>
	 */
	public static function hide_from_pickers( $sizes ) {
		if ( ! is_array( $sizes ) ) {
			return $sizes;
		}
		return array_diff_key( $sizes, self::SIZES );
	}

	/**
	 * Original upload's path and pixel size (the source for the extra sizes).
	 *
	 * @return array{0:string,1:int,2:int}|null
	 */
	public static function sourceInfo( int $id ): ?array {
		$path = wp_get_original_image_path( $id );
		if ( ! is_string( $path ) || '' === $path ) {
			$path = get_attached_file( $id );
		}
		if ( ! is_string( $path ) || ! is_file( $path ) ) {
			return null;
		}
		$info = wp_getimagesize( $path );
		if ( ! is_array( $info ) || $info[0] < 1 || $info[1] < 1 ) {
			return null;
		}
		$w = (int) $info[0];
		$h = (int) $info[1];
		if ( 'image/jpeg' === ( $info['mime'] ?? '' ) ) {
			$orientation = (int) ( wp_read_image_metadata( $path )['orientation'] ?? 1 );
			if ( $orientation >= 5 && $orientation <= 8 ) {
				[ $w, $h ] = [ $h, $w ]; // Core rotates these upright before resizing.
			}
		}
		return [ $path, $w, $h ];
	}

	/**
	 * Sizes that would be created now: not in metadata, narrower than the original,
	 * not the same pixels as an existing size, and not already on disk.
	 *
	 * @param array<string,mixed> $meta   Attachment metadata.
	 * @param list<string>        $skip   Size names already attempted.
	 * @param \WP_Image_Editor|null $editor When given, it names the target files exactly as it will.
	 * @return array<string,array{width:int,height:int,crop:bool}>
	 */
	private static function plan( array $meta, string $path, int $sourceW, int $sourceH, array $skip = [], ?\WP_Image_Editor $editor = null ): array {
		$existing = is_array( $meta['sizes'] ?? null ) ? $meta['sizes'] : [];
		$wanted   = [];
		foreach ( self::SIZES as $name => $width ) {
			if ( isset( $existing[ $name ] ) || in_array( $name, $skip, true ) || $width >= $sourceW ) {
				continue;
			}
			$dims = image_resize_dimensions( $sourceW, $sourceH, $width, 0, false );
			if ( ! $dims ) {
				continue;
			}
			foreach ( $existing as $size ) {
				if ( (int) ( $size['width'] ?? 0 ) === (int) $dims[4] && (int) ( $size['height'] ?? 0 ) === (int) $dims[5] ) {
					continue 2;
				}
			}
			// A size file WordPress made earlier (e.g. after Regenerate Thumbnails) is never overwritten.
			if ( file_exists( self::targetPath( $path, $dims[4] . 'x' . $dims[5], $editor ) ) ) {
				continue;
			}
			$wanted[ $name ] = [
				'width'  => $width,
				'height' => 0,
				'crop'   => false,
			];
		}
		return $wanted;
	}

	/** Where the editor will write a size: its own naming, or the same rules replicated without one. */
	private static function targetPath( string $path, string $suffix, ?\WP_Image_Editor $editor ): string {
		if ( null !== $editor ) {
			return $editor->generate_filename( $suffix );
		}
		$info = pathinfo( $path );
		$ext  = strtolower( $info['extension'] ?? '' );
		$mime = (string) wp_check_filetype( $path )['type'];
		if ( '' !== $mime ) {
			$map = wp_get_image_editor_output_format( $path, $mime );
			if ( isset( $map[ $mime ] ) ) {
				$out = array_search( $map[ $mime ], wp_get_mime_types(), true );
				if ( is_string( $out ) ) {
					$ext = explode( '|', $out )[0];
				}
			}
		}
		return $info['dirname'] . '/' . $info['filename'] . '-' . $suffix . '.' . $ext;
	}

	/**
	 * Cheap (no image decoding): names of the sizes that ensureFor would try now.
	 *
	 * @param list<string> $skip Sizes already attempted.
	 * @return list<string>
	 */
	public static function missing( int $id, array $skip = [] ): array {
		$meta = wp_get_attachment_metadata( $id );
		$src  = self::sourceInfo( $id );
		if ( ! is_array( $meta ) || null === $src ) {
			return [];
		}
		return array_keys( self::plan( $meta, $src[0], $src[1], $src[2], $skip ) );
	}

	/**
	 * Creates any missing in-between size narrower than the original upload.
	 *
	 * @param list<string> $skip Sizes already attempted.
	 * @return list<string> Names of the sizes created now.
	 */
	public static function ensureFor( int $id, array $skip = [] ): array {
		$meta = wp_get_attachment_metadata( $id );
		$src  = self::sourceInfo( $id );
		if ( ! is_array( $meta ) || null === $src ) {
			return [];
		}
		$path = $src[0];
		if ( [] === self::plan( $meta, $path, $src[1], $src[2], $skip ) ) {
			return [];
		}

		$editor = wp_get_image_editor( $path );
		if ( is_wp_error( $editor ) ) {
			return [];
		}
		$editor->maybe_exif_rotate(); // Upright, as core does before it resizes.
		$size   = $editor->get_size();
		$wanted = self::plan( $meta, $path, (int) $size['width'], (int) $size['height'], $skip, $editor );
		if ( [] === $wanted ) {
			return [];
		}
		$made = $editor->multi_resize( $wanted );
		if ( ! is_array( $made ) || [] === $made ) {
			return [];
		}

		$meta['sizes'] = is_array( $meta['sizes'] ?? null ) ? $meta['sizes'] : [];
		foreach ( $made as $name => $data ) {
			if ( ! isset( $wanted[ $name ] ) ) {
				continue;
			}
			unset( $data['path'] );
			if ( empty( $data['filesize'] ) ) {
				$file = dirname( $path ) . '/' . $data['file'];
				if ( is_file( $file ) ) {
					$data['filesize'] = (int) filesize( $file );
				}
			}
			$meta['sizes'][ $name ] = $data;
		}

		$was            = self::$updating;
		self::$updating = true;
		try {
			wp_update_attachment_metadata( $id, $meta );
		} finally {
			self::$updating = $was;
		}
		return array_values( array_intersect( array_keys( $wanted ), array_keys( $made ) ) );
	}
}
