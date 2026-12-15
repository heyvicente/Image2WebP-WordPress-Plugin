<?php
/**
 * Environment checks.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP;

final class Requirements {

	public const MIN_PHP = '8.5.12';
	public const MIN_WP  = '7.2';

	/**
	 * Lists what is wrong with the environment, in plain language.
	 *
	 * @param string $php           Running PHP version.
	 * @param string $wp            Running WordPress version.
	 * @param bool   $webp_encoder  Whether Imagick or GD can write WebP.
	 * @return list<string> Empty when everything is fine.
	 */
	public static function problems( string $php, string $wp, bool $webp_encoder ): array {
		$problems = [];

		if ( version_compare( $php, self::MIN_PHP, '<' ) ) {
			$problems[] = sprintf( 'Image2WebP needs PHP %s or newer, but this site runs PHP %s.', self::MIN_PHP, $php );
		}

		if ( version_compare( $wp, self::MIN_WP, '<' ) ) {
			$problems[] = sprintf( 'Image2WebP needs WordPress %s or newer, but this site runs WordPress %s.', self::MIN_WP, $wp );
		}

		if ( ! $webp_encoder ) {
			$problems[] = 'This server cannot create WebP images. Ask your host to enable WebP support in Imagick or GD.';
		}

		return $problems;
	}
}
