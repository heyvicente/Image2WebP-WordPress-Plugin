<?php
/**
 * Plugin Name:       Image2WebP
 * Description:       Converts your Media Library images to WebP (optionally AVIF) in the background and serves the smaller copies on any page builder.
 * Version:           0.1.0
 * Requires at least: 7.2
 * Requires PHP:      8.5.12
 * Tested up to:      7.2
 * Author:            Vicente
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       image2webp
 * Update URI:        https://github.com/heyvicente/Image2WebP-WordPress-Plugin
 *
 * This file is the version gate. It must stay parseable on old PHP versions
 * (no modern syntax), so it can show a clear notice instead of a white screen.
 *
 * @package Image2WebP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'I2W_VERSION', '0.1.0' );
define( 'I2W_FILE', __FILE__ );
define( 'I2W_DIR', plugin_dir_path( __FILE__ ) );
define( 'I2W_MIN_PHP', '8.5.12' );
define( 'I2W_MIN_WP', '7.2' );

global $wp_version;

if ( version_compare( PHP_VERSION, I2W_MIN_PHP, '<' ) || version_compare( $wp_version, I2W_MIN_WP, '<' ) ) {
	add_action( 'admin_notices', 'i2w_requirements_notice' );
	return;
}

/**
 * Tells the site owner why the plugin is switched off.
 *
 * @return void
 */
function i2w_requirements_notice() {
	global $wp_version;

	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}

	$message = sprintf(
		/* translators: 1: required PHP version, 2: current PHP version, 3: required WordPress version, 4: current WordPress version. */
		'Image2WebP needs PHP %1$s or newer (this site runs %2$s) and WordPress %3$s or newer (this site runs %4$s). The plugin is switched off until the site is updated.',
		I2W_MIN_PHP,
		PHP_VERSION,
		I2W_MIN_WP,
		$wp_version
	);

	printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $message ) );
}

require_once I2W_DIR . 'src/autoload.php';

register_activation_hook( __FILE__, array( 'Image2WebP\\Lifecycle', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Image2WebP\\Lifecycle', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'Image2WebP\\Plugin', 'boot' ) );
