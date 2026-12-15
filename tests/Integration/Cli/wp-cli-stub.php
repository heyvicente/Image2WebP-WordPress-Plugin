<?php
/**
 * Minimal stand-in for WP_CLI, since WP-CLI is not installed in the test environment.
 *
 * It is a class only: the WP_CLI constant stays undefined, so Plugin's `defined( 'WP_CLI' )` check never flips.
 */

declare(strict_types=1);

if ( ! class_exists( 'WP_CLI' ) ) {
	class WP_CLI {
		/** @var list<array{0:string,1:string}> */
		public static array $messages = [];
		public static bool $confirm   = true;
		/** @var list<string> */
		public static array $confirmed = [];
		/** @var array<string,string> */
		public static array $commands = [];

		public static function reset(): void {
			self::$messages  = [];
			self::$confirm   = true;
			self::$confirmed = [];
		}

		public static function log( $m ): void {
			self::$messages[] = [ 'log', (string) $m ];
		}
		public static function line( $m = '' ): void {
			self::$messages[] = [ 'line', (string) $m ];
		}
		public static function success( $m ): void {
			self::$messages[] = [ 'success', (string) $m ];
		}
		public static function warning( $m ): void {
			self::$messages[] = [ 'warning', (string) $m ];
		}
		public static function error( $m ): void {
			self::$messages[] = [ 'error', (string) $m ];
			throw new \RuntimeException( (string) $m );
		}
		public static function confirm( $question, $assoc_args = [] ): void {
			self::$confirmed[] = (string) $question;
			if ( isset( $assoc_args['yes'] ) ) {
				return;
			}
			if ( ! self::$confirm ) {
				throw new \RuntimeException( 'Declined' );
			}
		}
		public static function add_command( $name, $callable ): void {
			self::$commands[ (string) $name ] = (string) $callable;
		}

		/** @return list<string> */
		public static function texts( string $type ): array {
			return array_values( array_map( static fn( $m ) => $m[1], array_filter( self::$messages, static fn( $m ) => $m[0] === $type ) ) );
		}
		/** @return list<string> */
		public static function all(): array {
			return array_map( static fn( $m ) => $m[1], self::$messages );
		}
	}
}
