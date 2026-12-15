<?php
/**
 * Plugin entry point.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP;

use Image2WebP\Encoder\Capabilities;

final class Plugin {

	/**
	 * Registers every hook. Later tasks add their registrations here.
	 */
	public static function boot(): void {
		$capabilities = Capabilities::cached();
		$problems     = Requirements::problems(
			PHP_VERSION,
			(string) get_bloginfo( 'version' ),
			$capabilities->supports( Format::Webp )
		);

		if ( [] === $problems ) {
			Sizing\ExtraSizes::register();
		}

		if ( [] !== $problems ) {
			add_action(
				'admin_notices',
				static function () use ( $problems ): void {
					self::render_problems( $problems );
				}
			);
		}
	}

	/**
	 * Shows what is wrong, to people who can manage plugins only.
	 *
	 * @param list<string> $problems Plain-language problems.
	 */
	public static function render_problems( array $problems ): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Image2WebP', 'image2webp' ) . '</strong></p><ul>';
		foreach ( $problems as $problem ) {
			echo '<li>' . esc_html( $problem ) . '</li>';
		}
		echo '</ul></div>';
	}
}
