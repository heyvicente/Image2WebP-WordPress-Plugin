<?php
/**
 * Media Library: the per-image saving column and the "Convert now" row action.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Admin;

use Image2WebP\Conversion\Record;
use Image2WebP\Encoder\Capabilities;
use Image2WebP\Format;

final class MediaColumn {

	private const MIMES = array( 'image/jpeg', 'image/png' );

	public static function register(): void {
		add_filter( 'manage_media_columns', array( self::class, 'add_column' ) );
		add_action( 'manage_media_custom_column', array( self::class, 'render' ), 10, 2 );
		add_filter( 'media_row_actions', array( self::class, 'row_actions' ), 10, 2 );
	}

	/**
	 * @param array<string, string> $columns
	 * @return array<string, string>
	 */
	public static function add_column( array $columns ): array {
		$columns['i2w'] = __( 'Image2WebP', 'image2webp' );
		return $columns;
	}

	/** Prints the cell. Reads post meta only, which the list table has already loaded for every row. */
	public static function render( string $column, int $id ): void {
		if ( 'i2w' !== $column ) {
			return;
		}
		echo esc_html( self::text( $id ) );
	}

	/** Plain-language status for one attachment. */
	public static function text( int $id ): string {
		if ( ! in_array( (string) get_post_mime_type( $id ), self::MIMES, true ) ) {
			return '—';
		}
		$r = Record::load( $id );
		if ( 'failed' === $r->state ) {
			if ( ! current_user_can( 'manage_options' ) ) {
				return __( 'Failed', 'image2webp' ); // The reason can name server paths; admins only.
			}
			/* translators: %s: why the conversion failed. */
			return sprintf( __( 'Failed: %s', 'image2webp' ), $r->error ?? __( 'unknown error', 'image2webp' ) );
		}
		if ( 'done' !== $r->state ) {
			return __( 'Waiting', 'image2webp' );
		}

		// WebP files only, so the figure does not change when AVIF is switched on.
		$source = 0;
		$output = 0;
		$kept   = 0;
		$other  = 0;
		foreach ( $r->files as $formats ) {
			$entry = $formats['webp'] ?? null;
			if ( ! is_array( $entry ) ) {
				continue;
			}
			if ( 'converted' === ( $entry['state'] ?? '' ) ) {
				$source += (int) ( $entry['source_bytes'] ?? 0 );
				$output += (int) ( $entry['bytes'] ?? 0 );
			} elseif ( 'kept-original' === ( $entry['state'] ?? '' ) ) {
				++$kept;
			} else {
				++$other;
			}
		}
		if ( $source > 0 ) {
			/* translators: %s: percentage of file size saved, e.g. 63. */
			return sprintf( __( '−%s%%', 'image2webp' ), number_format_i18n( max( 0, (int) round( ( 1 - $output / $source ) * 100 ) ) ) );
		}
		if ( $kept > 0 && 0 === $other ) {
			return __( 'Already small', 'image2webp' );
		}
		if ( $other > 0 ) {
			return __( 'Already has a WebP', 'image2webp' );
		}
		return '—';
	}

	/**
	 * Adds "Convert now" for admins, on JPEG/PNG images that are not converted yet.
	 *
	 * @param array<string, string> $actions
	 * @return array<string, string>
	 */
	public static function row_actions( array $actions, \WP_Post $post ): array {
		if ( ! current_user_can( 'manage_options' ) || ! in_array( $post->post_mime_type, self::MIMES, true ) ) {
			return $actions;
		}
		if ( 'done' === Record::load( $post->ID )->state || ! Capabilities::cached()->supports( Format::Webp ) ) {
			return $actions;
		}
		$url                    = wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'i2w_convert_one',
					'id'     => $post->ID,
				),
				admin_url( 'admin-post.php' )
			),
			'i2w_convert_one_' . $post->ID
		);
		$actions['i2w_convert'] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Convert now', 'image2webp' ) . '</a>';
		return $actions;
	}
}
