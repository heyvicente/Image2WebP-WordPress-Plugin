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
		return [ $path, (int) $info[0], (int) $info[1] ];
	}

	/**
	 * Sizes that would be created now: not in metadata, narrower than the original,
	 * not the same pixels as an existing size, and not already on disk.
	 *
	 * @param array<string,mixed> $meta Attachment metadata.
	 * @return array<string,array{width:int,height:int,crop:bool}>
	 */
	private static function plan( array $meta, string $path, int $sourceW, int $sourceH ): array {
		$existing = is_array( $meta['sizes'] ?? null ) ? $meta['sizes'] : [];
		$info     = pathinfo( $path );
		$wanted   = [];
		foreach ( self::SIZES as $name => $width ) {
			if ( isset( $existing[ $name ] ) || $width >= $sourceW ) {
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
			$target = $info['dirname'] . '/' . $info['filename'] . '-' . $dims[4] . 'x' . $dims[5] . '.' . ( $info['extension'] ?? '' );
			if ( file_exists( $target ) ) {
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

	/** Cheap check (no image decoding): would ensureFor create anything? */
	public static function hasMissing( int $id ): bool {
		$meta = wp_get_attachment_metadata( $id );
		$src  = self::sourceInfo( $id );
		return is_array( $meta ) && null !== $src && [] !== self::plan( $meta, $src[0], $src[1], $src[2] );
	}

	/**
	 * Creates any missing in-between size narrower than the original upload.
	 *
	 * @return list<string> Names of the sizes created now.
	 */
	public static function ensureFor( int $id ): array {
		$meta = wp_get_attachment_metadata( $id );
		$src  = self::sourceInfo( $id );
		if ( ! is_array( $meta ) || null === $src ) {
			return [];
		}
		[ $path, $sourceW, $sourceH ] = $src;
		$wanted                       = self::plan( $meta, $path, $sourceW, $sourceH );
		if ( [] === $wanted ) {
			return [];
		}

		$editor = wp_get_image_editor( $path );
		if ( is_wp_error( $editor ) ) {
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
