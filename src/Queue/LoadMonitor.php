<?php
/**
 * Tells gentle mode when the server is already busy.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Queue;

final class LoadMonitor {

	private const THRESHOLD = 0.75;

	/**
	 * @param \Closure|null $loadavg Returns the load averages (array) or false; defaults to sys_getloadavg.
	 * @param int|null      $cores   CPU core count; detected when null.
	 */
	public function __construct(
		private readonly ?\Closure $loadavg = null,
		private readonly ?int $cores = null,
		private readonly ?\Closure $coreDetector = null
	) {}

	/** Busy when the 1-minute load is above 75% of the cores. Never busy when load is unknown. */
	public function isBusy(): bool {
		$load = null !== $this->loadavg
			? ( $this->loadavg )()
			: ( function_exists( 'sys_getloadavg' ) ? sys_getloadavg() : false );
		if ( ! is_array( $load ) || ! isset( $load[0] ) || ! is_numeric( $load[0] ) ) {
			return false;
		}
		$cores = $this->cores ?? ( null !== $this->coreDetector ? ( $this->coreDetector )() : self::detectCores() );
		if ( null === $cores || $cores < 1 ) {
			// Unknown core count: never claim busy, or gentle mode would stall forever.
			return false;
		}
		return (float) $load[0] > $cores * self::THRESHOLD;
	}

	private static function detectCores(): ?int {
		if ( '' !== (string) ini_get( 'open_basedir' ) ) {
			return null; // /proc is probably off limits, and probing it would raise a warning.
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$info = is_readable( '/proc/cpuinfo' ) ? @file_get_contents( '/proc/cpuinfo' ) : false;
		if ( is_string( $info ) ) {
			$count = preg_match_all( '/^processor\s*:/m', $info );
			if ( is_int( $count ) && $count > 0 ) {
				return $count;
			}
		}
		return null;
	}
}
