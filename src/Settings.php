<?php
/**
 * Plugin settings.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP;

use Image2WebP\Encoder\Capabilities;

final class Settings {

	public const MODE   = 'i2w_mode';
	public const AVIF   = 'i2w_avif';
	public const PAUSED = 'i2w_paused';

	/** @return 'normal'|'gentle' */
	public function mode(): string {
		return 'gentle' === get_option( self::MODE, 'normal' ) ? 'gentle' : 'normal';
	}

	/**
	 * Read from the autoloaded options only, so a site that never touched the setting costs no database
	 * query on every page (get_option() would look a missing row up). setAvif() always stores it autoloaded.
	 */
	public function avif(): bool {
		$all = wp_load_alloptions();
		return isset( $all[ self::AVIF ] ) && (bool) maybe_unserialize( $all[ self::AVIF ] );
	}

	public function paused(): bool {
		return (bool) get_option( self::PAUSED, false );
	}

	public function setMode( string $mode ): void {
		update_option( self::MODE, 'gentle' === $mode ? 'gentle' : 'normal' );
	}

	public function setAvif( bool $on ): void {
		update_option( self::AVIF, $on ? '1' : '', true ); // Autoloaded: the front end reads it on every page.
	}

	public function setPaused( bool $paused ): void {
		update_option( self::PAUSED, $paused ? '1' : '' );
	}

	/**
	 * WebP always; AVIF when switched on and this server can write it.
	 *
	 * @return list<Format>
	 */
	public function enabledFormats( Capabilities $c ): array {
		$formats = [ Format::Webp ];
		if ( $this->avif() && $c->supports( Format::Avif ) ) {
			$formats[] = Format::Avif;
		}
		return $formats;
	}
}
