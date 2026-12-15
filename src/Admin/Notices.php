<?php
/**
 * Admin notices: results of actions, and a hint about other image optimisers.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Admin;

final class Notices {

	/** Plugin basename => display name of optimisers that also make or deliver WebP. */
	public const CONFLICTING = array(
		'ewww-image-optimizer/ewww-image-optimizer.php'         => 'EWWW Image Optimizer',
		'webp-express/webp-express.php'                         => 'WebP Express',
		'shortpixel-image-optimiser/wp-shortpixel.php'          => 'ShortPixel',
		'litespeed-cache/litespeed-cache.php'                   => 'LiteSpeed Cache',
		'image-optimization/image-optimization.php'             => 'Image Optimizer by Elementor',
		'imagify/imagify.php'                                   => 'Imagify',
		'wp-smushit/wp-smush.php'                               => 'Smush',
		'webp-converter-for-media/webp-converter-for-media.php' => 'Converter for Media',
		'webp-uploads/load.php'                                 => 'Modern Image Formats',
	);

	/** User meta: basenames of optimisers this user has dismissed the hint for. */
	public const DISMISSED_META = 'i2w_dismissed_conflicts';

	/** Query argument carrying a message key (never message text). */
	public const ARG = 'i2w_notice';

	/** Screens the notices appear on. */
	private const SCREENS = array( 'plugins', 'plugins-network', 'upload', 'media_page_image2webp', 'dashboard' );

	public static function register(): void {
		add_action( 'admin_notices', array( self::class, 'flash' ) );
		add_action( 'admin_notices', array( self::class, 'conflict' ) );
		add_action( 'network_admin_notices', array( self::class, 'conflict' ) ); // The network Plugins screen.
		add_action( 'admin_post_i2w_dismiss_conflicts', array( self::class, 'dismiss' ) );
	}

	/**
	 * Every message an action can leave behind: key => [ type, text ]. Only these keys are ever shown.
	 *
	 * @return array<string, array{0:string, 1:string}>
	 */
	public static function messages(): array {
		return array(
			'saved'          => array( 'success', __( 'Settings saved.', 'image2webp' ) ),
			'started'        => array( 'success', __( 'Conversion started.', 'image2webp' ) ),
			'paused'         => array( 'info', __( 'Conversion paused. Nothing is lost; press Start to carry on.', 'image2webp' ) ),
			'reoptimizing'   => array( 'success', __( 'All images are lined up to be converted again.', 'image2webp' ) ),
			'redetected'     => array( 'success', __( 'Checked your server again.', 'image2webp' ) ),
			'converted'      => array( 'success', __( 'That image has been converted.', 'image2webp' ) ),
			'convert_failed' => array( 'error', __( 'That image could not be converted this time. It will be tried again later.', 'image2webp' ) ),
			'convert_failed_memory' => array( 'error', __( 'This server does not have enough memory to convert that image.', 'image2webp' ) ),
			'convert_gave_up' => array( 'error', __( 'That image could not be converted and has been marked as failed. The reason is in the Media Library column.', 'image2webp' ) ),
			'no_webp'        => array( 'error', __( 'This server can\'t make WebP images yet. Ask your host to enable Imagick or GD with WebP, then use Check again.', 'image2webp' ) ),
			'queued'         => array( 'info', __( 'Queued — conversion is already running.', 'image2webp' ) ),
			'already_done'   => array( 'info', __( 'Already converted. To convert it again, use Re-optimize all.', 'image2webp' ) ),
			'not_image'      => array( 'error', __( 'Only JPEG and PNG images can be converted.', 'image2webp' ) ),
		);
	}

	/** Shows the result of the last action, from the fixed message map. */
	public static function flash(): void {
		if ( ! current_user_can( 'manage_options' ) || ! self::on_screen( array( 'upload', 'media_page_image2webp' ) ) ) {
			return;
		}
		$raw = isset( $_GET[ self::ARG ] ) ? wp_unslash( $_GET[ self::ARG ] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Display only; sanitised next and must match the fixed map.
		$key = is_string( $raw ) ? sanitize_key( $raw ) : '';
		$map = self::messages();
		if ( ! isset( $map[ $key ] ) ) {
			return;
		}
		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $map[ $key ][0] ),
			esc_html( $map[ $key ][1] )
		);
	}

	/**
	 * Optimisers that are switched on, from the site's and (on multisite) the network's plugin lists.
	 *
	 * @param array<int|string, mixed> $active  `active_plugins` option: a list of basenames.
	 * @param array<int|string, mixed> $network `active_sitewide_plugins` network option: basename => time.
	 * @return array<string, string> Basename => display name.
	 */
	public static function activeConflicts( array $active, array $network ): array {
		$names = array_merge( array_map( 'strval', array_values( $active ) ), array_map( 'strval', array_keys( $network ) ) );
		$found = array();
		foreach ( self::CONFLICTING as $basename => $name ) {
			if ( in_array( $basename, $names, true ) ) {
				$found[ $basename ] = $name;
			}
		}
		return $found;
	}

	/** Recommends turning off the other plugin's WebP feature (not the plugin). Dismissible per user. */
	public static function conflict(): void {
		if ( ! current_user_can( 'manage_options' ) || ! self::on_screen( self::SCREENS ) ) {
			return;
		}
		$network = is_multisite() ? (array) get_site_option( 'active_sitewide_plugins', array() ) : array();
		$found   = self::activeConflicts( (array) get_option( 'active_plugins', array() ), $network );
		$seen    = (array) get_user_meta( get_current_user_id(), self::DISMISSED_META, true );
		$found   = array_diff_key( $found, array_flip( array_map( 'strval', $seen ) ) );
		if ( array() === $found ) {
			return;
		}

		$names = implode( ', ', array_values( $found ) );
		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Image2WebP', 'image2webp' ) . '</strong> ';
		echo esc_html(
			sprintf(
				/* translators: %s: names of other image plugins. */
				_n(
					'%s is also active and can make or serve WebP images. To avoid doing the same work twice, turn off its WebP or image-optimisation feature. You do not need to turn off the plugin itself.',
					'%s are also active and can make or serve WebP images. To avoid doing the same work twice, turn off their WebP or image-optimisation features. You do not need to turn off the plugins themselves.',
					count( $found ),
					'image2webp'
				),
				$names
			)
		);
		if ( isset( $found['litespeed-cache/litespeed-cache.php'] ) ) {
			echo ' ' . esc_html__( 'LiteSpeed Cache: its page cache is fine to keep on; only its image optimisation and WebP settings need turning off.', 'image2webp' );
		}
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=i2w_dismiss_conflicts' ), 'i2w_dismiss_conflicts' );
		echo ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Dismiss', 'image2webp' ) . '</a></p></div>';
	}

	/** Remembers, for this user only, which optimisers they have seen the hint for. */
	public static function dismiss(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'image2webp' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'i2w_dismiss_conflicts' );
		$network = is_multisite() ? (array) get_site_option( 'active_sitewide_plugins', array() ) : array();
		$found   = array_keys( self::activeConflicts( (array) get_option( 'active_plugins', array() ), $network ) );
		$seen    = array_map( 'strval', (array) get_user_meta( get_current_user_id(), self::DISMISSED_META, true ) );
		update_user_meta( get_current_user_id(), self::DISMISSED_META, array_values( array_unique( array_merge( $seen, $found ) ) ) );

		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'upload.php' ) );
		exit;
	}

	/** @param list<string> $ids */
	private static function on_screen( array $ids ): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return null !== $screen && in_array( $screen->id, $ids, true );
	}
}
