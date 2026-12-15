<?php
declare(strict_types=1);

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

// Point the WordPress test suite at our config.
define( 'WP_TESTS_CONFIG_FILE_PATH', __DIR__ . '/wp-tests-config.php' );

$i2w_tests_dir = dirname( __DIR__ ) . '/vendor/wp-phpunit/wp-phpunit';

require_once $i2w_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		require dirname( __DIR__ ) . '/image2webp.php';
		// Elementor (a Composer dev dependency from wpackagist) for the Elementor tests, when installed.
		// I2W_TESTS_NO_ELEMENTOR=1 leaves it out, to check the plugin on a site without Elementor.
		$elementor = dirname( __DIR__ ) . '/vendor/wpackagist-plugin/elementor/elementor.php';
		if ( is_file( $elementor ) && ! getenv( 'I2W_TESTS_NO_ELEMENTOR' ) ) {
			require $elementor;
			// Keep the tests offline: Elementor's remote info (promotions, feedback) comes back empty, at once.
			add_filter( 'pre_transient_elementor_remote_info_api_data_' . ELEMENTOR_VERSION, static fn() => array( 'pro_widgets' => array() ) );
			add_filter(
				'pre_http_request',
				static function ( $pre, $args, string $url ) {
					$host = (string) wp_parse_url( $url, PHP_URL_HOST );
					return 'elementor.com' === $host || str_ends_with( $host, '.elementor.com' ) ? new WP_Error( 'offline', 'Tests are offline.' ) : $pre;
				},
				10,
				3
			);
		}
	}
);

require $i2w_tests_dir . '/includes/bootstrap.php';
