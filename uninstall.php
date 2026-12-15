<?php
/**
 * Removes everything Image2WebP made: WebP/AVIF copies, extra sizes, the uploads/image2webp folder,
 * post meta, options, transients and scheduled events. Originals and WordPress's own sizes stay.
 *
 * Like image2webp.php, the top of this file must parse on old PHP: it bails before loading src/.
 *
 * @package Image2WebP
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( version_compare( PHP_VERSION, '8.5.12', '<' ) ) {
	return; // The plugin never ran here, so there is nothing of ours to remove.
}

require_once __DIR__ . '/src/autoload.php';

if ( function_exists( 'set_time_limit' ) ) {
	@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- may be disabled by the host.
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $i2w_site ) {
		switch_to_blog( (int) $i2w_site );
		call_user_func( array( 'Image2WebP\\Cleanup', 'run' ), PHP_INT_MAX );
		restore_current_blog();
	}

	global $wpdb;
	foreach ( array( '_site_transient_i2w_', '_site_transient_timeout_i2w_' ) as $i2w_prefix ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $wpdb->esc_like( $i2w_prefix ) . '%' ) );
	}
	wp_cache_flush();
} else {
	call_user_func( array( 'Image2WebP\\Cleanup', 'run' ), PHP_INT_MAX );
}
