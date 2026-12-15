<?php
// Config for the WordPress core test suite (see tests/bootstrap.php).

define( 'ABSPATH', dirname( __DIR__ ) . '/wordpress/' );

define( 'WP_DEBUG', true );

define( 'DB_NAME', getenv( 'WP_TESTS_DB_NAME' ) ?: 'wp_tests' );
define( 'DB_USER', getenv( 'WP_TESTS_DB_USER' ) ?: 'root' );
define( 'DB_PASSWORD', getenv( 'WP_TESTS_DB_PASSWORD' ) ?: 'root' );
define( 'DB_HOST', getenv( 'WP_TESTS_DB_HOST' ) ?: 'db' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

define( 'AUTH_KEY', 'i2w-test' );
define( 'SECURE_AUTH_KEY', 'i2w-test' );
define( 'LOGGED_IN_KEY', 'i2w-test' );
define( 'NONCE_KEY', 'i2w-test' );
define( 'AUTH_SALT', 'i2w-test' );
define( 'SECURE_AUTH_SALT', 'i2w-test' );
define( 'LOGGED_IN_SALT', 'i2w-test' );
define( 'NONCE_SALT', 'i2w-test' );

$table_prefix = 'wptests_';

define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'Test Blog' );

define( 'WP_PHP_BINARY', 'php' );
define( 'WPLANG', '' );

// `WP_TESTS_MULTISITE=1 composer test:integration -- --group ms-required` runs the multisite tests.
if ( getenv( 'WP_TESTS_MULTISITE' ) ) {
	define( 'WP_TESTS_MULTISITE', true );
}
