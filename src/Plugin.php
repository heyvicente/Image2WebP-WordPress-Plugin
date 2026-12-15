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
		// Always, even when something below is missing: an update may be the fix. Hooks only; GitHub is
		// asked only during WordPress's own update checks and the "View details" box, never for visitors.
		( new Update\GitHubUpdater( plugin_basename( I2W_FILE ), I2W_VERSION ) )->register();
		// Also always: an image deleted while the encoder is missing must still lose its copies.
		add_action( 'delete_attachment', array( Cleanup::class, 'onDeleteAttachment' ) );

		$capabilities = Capabilities::cached();
		$problems     = Requirements::problems(
			PHP_VERSION,
			(string) get_bloginfo( 'version' ),
			$capabilities->supports( Format::Webp )
		);

		if ( [] === $problems ) {
			Sizing\ExtraSizes::register();
			self::register_queue();
			// Last, so every theme and plugin has finished printing into the buffer's reach.
			add_action( 'template_redirect', array( self::class, 'start_output_buffer' ), PHP_INT_MAX );
		}

		// The admin page stays available when only the encoder is missing: its server check and
		// "Check again" button are how the owner confirms a fix. Visitors never load any of it.
		if ( is_admin() && [] === Requirements::problems( PHP_VERSION, (string) get_bloginfo( 'version' ), true ) ) {
			Admin\Admin::register();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'image2webp', Cli\Command::class );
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

	/** Cron hook plus the upload, edit and AVIF-toggle hooks that feed the queue. */
	private static function register_queue(): void {
		// Cached size lookups go stale when an attachment's files or metadata change (no query involved).
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( Sizing\AttachmentLookup::class, 'on_meta_change' ), 10, 3 );
		}
		add_action( 'delete_attachment', array( Sizing\AttachmentLookup::class, 'invalidate' ) );
		add_action( Queue\Runner::HOOK, [ self::class, 'run_queue' ] );
		// Admin only (never visitors): reschedules a first run that was lost; see Lifecycle::self_heal().
		add_action( 'admin_init', [ Lifecycle::class, 'self_heal' ] );
		// Finished conversions: purge page caches and move the shadow-stylesheet names on, together (throttled).
		add_action( 'i2w_batch_done', [ Delivery\CachePurger::class, 'on_batch_done' ], 10, 2 );
		add_action( Delivery\CachePurger::EVENT, [ Delivery\CachePurger::class, 'purgeAll' ] );

		add_filter(
			'wp_generate_attachment_metadata',
			static function ( $metadata, $id ) {
				// Priority 20: core has already made every sub-size, so the metadata is complete.
				$id = (int) $id;
				if ( $id > 0 && in_array( (string) get_post_mime_type( $id ), [ 'image/jpeg', 'image/png' ], true ) ) {
					( new Queue\Queue() )->markPending( $id );
					Queue\Runner::schedule( 0 );
				}
				return $metadata;
			},
			20,
			2
		);

		// New image uploads wait (state "uploading") until core has made all their sizes.
		add_action(
			'add_attachment',
			static function ( $id ): void {
				( new Queue\Queue() )->markUploading( (int) $id );
			}
		);

		add_filter(
			'wp_update_attachment_metadata',
			static function ( $data, $id ) {
				if ( Sizing\ExtraSizes::$updating || ! is_array( $data ) ) {
					return $data;
				}
				$id     = (int) $id;
				$record = Conversion\Record::load( $id );
				$source = $record->sourceFile;
				if ( null === $source ) {
					return $data;
				}
				$file    = basename( (string) ( $data['file'] ?? '' ) );
				$changed = '' !== $file && $file !== $source;
				foreach ( (array) ( $data['sizes'] ?? [] ) as $size ) {
					$name = (string) ( is_array( $size ) ? ( $size['file'] ?? '' ) : '' );
					if ( '' !== $name && ! isset( $record->files[ $name ] ) ) {
						$changed = true; // A size file we have never seen, e.g. from a thumbnail-only edit.
					}
				}
				if ( $changed ) {
					( new Queue\Queue() )->markPending( $id );
					Queue\Runner::schedule( 0 );
				}
				return $data;
			},
			10,
			2
		);

		$requeue = static function (): void {
			( new Queue\Queue() )->requeueAll( false );
			Queue\Runner::schedule( 0 );
		};
		add_action(
			'update_option_' . Settings::AVIF,
			static function ( $old, $new ) use ( $requeue ): void {
				if ( ! $old && $new ) {
					$requeue();
				}
			},
			10,
			2
		);
		add_action(
			'add_option_' . Settings::AVIF,
			static function ( $option, $value ) use ( $requeue ): void {
				if ( $value ) {
					$requeue();
				}
			},
			10,
			2
		);
	}

	/** Starts the page buffer on real front-end HTML requests; the pipeline is only built then. */
	public static function start_output_buffer(): void {
		try {
			if ( Delivery\OutputBuffer::shouldBuffer() ) {
				Delivery\OutputBuffer::start( self::build_pipeline() );
			}
		} catch ( \Throwable ) {
			return; // A visitor always gets the page.
		}
	}

	/**
	 * The visitor-side pipeline. No database queries: only the cached uploads location is read.
	 *
	 * Developer filter `i2w_skip_url( bool $skip, string $url )`: return true to keep an uploads image
	 * URL as it is. WARNING: it runs inside an output-buffer display handler, so callbacks must not
	 * echo or call ob_start().
	 */
	public static function build_pipeline(): Delivery\Pipeline {
		$uploads  = wp_get_upload_dir();
		$resolver = new Delivery\SiblingResolver( (string) $uploads['baseurl'], (string) $uploads['basedir'] );
		$rewriter = new Delivery\UrlRewriter(
			$resolver,
			(string) $uploads['baseurl'],
			static fn( string $url ): bool => (bool) apply_filters( 'i2w_skip_url', false, $url )
		);
		$pipeline = new Delivery\Pipeline( new Delivery\Exclusions() );
		// Right-sizing first (priority 10): the AVIF stage then copies the new srcset and sizes into its <source>.
		// It queries only when a page has bare uploads images, and then once (cached in the object cache).
		$pipeline->add( new Sizing\SizesStage( (string) $uploads['baseurl'], new Sizing\AttachmentLookup() ), 10 );
		// Elementor pages (priority 15): accurate sizes for eager images from the page's column and container
		// widths. It reads only what Elementor already holds in memory: no query.
		if ( did_action( 'elementor/loaded' ) ) {
			$pipeline->add( Sizing\ElementorEagerStage::fromElementor(), 15 );
		}
		// AVIF markup first (priority 20), so the WebP stage then swaps the URLs it leaves behind. Both reads
		// are of options WordPress has already loaded with the autoloaded set: no database query.
		if ( ( new Settings() )->avif() && Capabilities::cached()->supports( Format::Avif ) ) {
			$pipeline->add( new Delivery\AvifStage( $resolver, $rewriter ), 20 );
		}
		$pipeline->add(
			new Delivery\StylesheetShadow(
				$rewriter,
				(string) WP_CONTENT_URL,
				(string) WP_CONTENT_DIR,
				$uploads['basedir'] . '/image2webp/css',
				$uploads['baseurl'] . '/image2webp/css',
				null,
				null,
				(string) $uploads['baseurl'],
				(string) $uploads['basedir']
			),
			25
		);
		$pipeline->add( new Delivery\WebpStage( $rewriter ), 30 );
		return $pipeline;
	}

	/** The production converter, shared by the cron runner and the admin "Convert now" action. */
	public static function make_converter(): Conversion\Converter {
		$caps    = Capabilities::cached();
		$encoder = Encoder\EncoderFactory::make( $caps );
		$tuner   = new Conversion\QualityTuner( $encoder, get_temp_dir() );
		return new Conversion\Converter( $encoder, $caps, $tuner, new Settings(), new Conversion\Stats() );
	}

	/** Cron callback: builds the production converter and works the queue. */
	public static function run_queue(): void {
		try {
			( new Queue\Runner( self::make_converter(), new Queue\LoadMonitor() ) )->run();
		} catch ( \Throwable ) {
			// Cron must never fatal; the next scheduled run tries again.
			return;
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
