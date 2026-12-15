<?php
/**
 * The Media → Image2WebP page and the admin-post actions behind its buttons.
 *
 * Every action checks manage_options and a nonce, then redirects back with a message key
 * (see Notices::messages()); no request text is ever echoed.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Admin;

use Image2WebP\Conversion\Record;
use Image2WebP\Conversion\Stats;
use Image2WebP\Encoder\Capabilities;
use Image2WebP\Format;
use Image2WebP\Plugin;
use Image2WebP\Queue\Lock;
use Image2WebP\Queue\Queue;
use Image2WebP\Queue\Runner;
use Image2WebP\Settings;

final class SettingsPage {

	public const SLUG        = 'image2webp';
	private const FAILED_MAX = 50;

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ) );
		foreach ( array( 'save', 'start', 'pause', 'reoptimize', 'convert_one', 'redetect' ) as $action ) {
			add_action( 'admin_post_i2w_' . $action, array( self::class, $action ) );
		}
	}

	public static function add_menu(): void {
		add_media_page(
			__( 'Image2WebP', 'image2webp' ),
			__( 'Image2WebP', 'image2webp' ),
			'manage_options',
			self::SLUG,
			array( self::class, 'render' )
		);
	}

	// ---------- page ----------

	public static function render(): void {
		self::require_capability();
		$settings = new Settings();
		$caps     = Capabilities::cached();
		$queue    = new Queue();
		$total    = $queue->total();
		$done     = $queue->done();
		$left     = $queue->remaining();
		$stats    = ( new Stats() )->get();

		echo '<div class="wrap"><h1>' . esc_html__( 'Image2WebP', 'image2webp' ) . '</h1>';

		self::section_status( $settings, $queue, $total, $done, $left, $stats['bytes_saved'] );
		self::section_server( $caps );
		self::section_settings( $settings, $caps );
		self::section_actions( $settings, $left );
		self::section_failed( $queue );
		echo '</div>';
	}

	/** @param int $saved Bytes saved. */
	private static function section_status( Settings $settings, Queue $queue, int $total, int $done, int $left, int $saved ): void {
		if ( $settings->paused() ) {
			$state = __( 'Paused', 'image2webp' );
		} elseif ( $left > 0 ) {
			$state = __( 'Converting', 'image2webp' );
		} elseif ( $total > 0 ) {
			$state = __( 'All done', 'image2webp' );
		} else {
			$state = __( 'Nothing to convert yet', 'image2webp' );
		}

		echo '<h2>' . esc_html__( 'Status', 'image2webp' ) . '</h2><ul>';
		echo '<li>' . esc_html(
			sprintf(
				/* translators: 1: images converted, 2: all images. */
				__( '%1$s of %2$s images converted', 'image2webp' ),
				number_format_i18n( $done ),
				number_format_i18n( $total )
			)
		) . '</li>';
		echo '<li>' . esc_html(
			sprintf(
				/* translators: %s: amount of disk space saved, e.g. 1.5 MB. */
				__( 'Space saved: %s', 'image2webp' ),
				size_format( $saved, 1 )
			)
		) . '</li>';
		echo '<li>' . esc_html(
			sprintf(
				/* translators: %s: Paused, Converting or All done. */
				__( 'Job: %s', 'image2webp' ),
				$state
			)
		) . '</li>';
		$failed = $queue->failedCount();
		if ( $failed > 0 ) {
			echo '<li>' . esc_html(
				sprintf(
					/* translators: %s: number of images. */
					_n( '%s image could not be converted (see below).', '%s images could not be converted (see below).', $failed, 'image2webp' ),
					number_format_i18n( $failed )
				)
			) . '</li>';
		}
		echo '</ul>';
	}

	private static function section_server( Capabilities $caps ): void {
		$engine = match ( $caps->engine ) {
			'imagick' => 'Imagick',
			'gd'      => 'GD',
			default   => __( 'none found', 'image2webp' ),
		};
		$yes    = __( 'supported', 'image2webp' );
		$no     = __( 'not supported', 'image2webp' );

		echo '<h2>' . esc_html__( 'Server check', 'image2webp' ) . '</h2><ul>';
		echo '<li>' . esc_html( sprintf( /* translators: %s: Imagick or GD. */ __( 'Image tool: %s', 'image2webp' ), $engine ) ) . '</li>';
		/* translators: %s: supported or not supported. */
		echo '<li>' . esc_html( sprintf( __( 'WebP: %s', 'image2webp' ), $caps->supports( Format::Webp ) ? $yes : $no ) ) . '</li>';
		/* translators: %s: supported or not supported. */
		echo '<li>' . esc_html( sprintf( __( 'AVIF: %s', 'image2webp' ), $caps->supports( Format::Avif ) ? $yes : $no ) ) . '</li>';
		echo '</ul>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="i2w_redetect">';
		wp_nonce_field( 'i2w_redetect' );
		echo '<p>' . esc_html__( 'Changed something on your server, such as installing a new image library?', 'image2webp' ) . ' ';
		echo '<button type="submit" class="button-link">' . esc_html__( 'Check again', 'image2webp' ) . '</button></p></form>';
	}

	private static function section_settings( Settings $settings, Capabilities $caps ): void {
		$mode      = $settings->mode();
		$avif_ok   = $caps->supports( Format::Avif );
		$avif_on   = $avif_ok && $settings->avif();

		echo '<h2>' . esc_html__( 'Settings', 'image2webp' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="i2w_save">';
		wp_nonce_field( 'i2w_save' );

		echo '<fieldset><legend><strong>' . esc_html__( 'Speed', 'image2webp' ) . '</strong></legend>';
		$options = array(
			'normal' => array( __( 'Normal', 'image2webp' ), __( 'Converts as many images as it can in each run. Good for most sites.', 'image2webp' ) ),
			'gentle' => array( __( 'Gentle', 'image2webp' ), __( 'Converts one image at a time with pauses. Best for shared hosting.', 'image2webp' ) ),
		);
		foreach ( $options as $value => $text ) {
			$desc = 'i2w-mode-' . $value . '-desc';
			echo '<p><label><input type="radio" name="mode" value="' . esc_attr( $value ) . '" aria-describedby="' . esc_attr( $desc ) . '"' . checked( $mode, $value, false ) . '> ';
			echo '<strong>' . esc_html( $text[0] ) . '</strong></label><br><span class="description" id="' . esc_attr( $desc ) . '">' . esc_html( $text[1] ) . '</span></p>';
		}
		echo '</fieldset>';

		echo '<fieldset><legend><strong>' . esc_html__( 'AVIF', 'image2webp' ) . '</strong></legend>';
		echo '<p><label><input type="checkbox" name="avif" value="1" aria-describedby="i2w-avif-desc i2w-avif-note"' . checked( $avif_on, true, false ) . disabled( $avif_ok, false, false ) . '> ';
		echo esc_html__( 'Also make AVIF copies (even smaller, but slower to make)', 'image2webp' ) . '</label>';
		if ( ! $avif_ok ) {
			echo '<br><span class="description" id="i2w-avif-desc">' . esc_html__( 'Your server cannot make AVIF images, so this is switched off. WebP works as normal.', 'image2webp' ) . '</span>';
		} else {
			echo '<span id="i2w-avif-desc" hidden></span>';
		}
		echo '</p>';
		echo '<p class="description" id="i2w-avif-note">' . esc_html__( 'Good to know about AVIF: it wraps images in a <picture> tag, which can affect a few themes\' styling, so it is off by default. Images that a lazy-load plugin handles with data-src get WebP only. Scripts that swap image addresses, such as some sliders or colour swatches, may undo the change.', 'image2webp' ) . '</p>';
		echo '</fieldset>';

		submit_button( __( 'Save settings', 'image2webp' ) );
		echo '</form>';
	}

	private static function section_actions( Settings $settings, int $left ): void {
		$can = self::can_make_webp();
		echo '<h2>' . esc_html__( 'Actions', 'image2webp' ) . '</h2>';
		if ( ! $can ) {
			echo '<p class="description">' . esc_html( Notices::messages()['no_webp'][1] ) . '</p>';
		}
		echo '<div style="display:flex;gap:1em;flex-wrap:wrap">';
		if ( $settings->paused() || $left > 0 ) {
			self::button_form( 'i2w_start', __( 'Start', 'image2webp' ), 'primary', '', ! $can );
		}
		if ( ! $settings->paused() ) {
			self::button_form( 'i2w_pause', __( 'Pause', 'image2webp' ), 'secondary' );
		}
		self::button_form(
			'i2w_reoptimize',
			__( 'Re-optimize all', 'image2webp' ),
			'secondary',
			__( 'This converts every image again from the start. It can take a while on a big library. Carry on?', 'image2webp' )
		);
		echo '</div>';
	}

	private static function button_form( string $action, string $label, string $kind, string $confirm = '', bool $disabled = false ): void {
		$onsubmit = '' === $confirm ? '' : ' onsubmit="return confirm(\'' . esc_js( $confirm ) . '\');"';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . $onsubmit . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from esc_js() above.
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		wp_nonce_field( $action );
		submit_button( $label, $kind, 'submit', false, $disabled ? array( 'disabled' => 'disabled' ) : null );
		echo '</form>';
	}

	private static function section_failed( Queue $queue ): void {
		$ids = $queue->failedIds( self::FAILED_MAX );
		echo '<h2>' . esc_html__( 'Failed images', 'image2webp' ) . '</h2>';
		if ( array() === $ids ) {
			echo '<p>' . esc_html__( 'None. Every image that was tried has been converted.', 'image2webp' ) . '</p>';
			return;
		}
		update_meta_cache( 'post', $ids );
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Image', 'image2webp' ) . '</th><th>' . esc_html__( 'Why it failed', 'image2webp' ) . '</th></tr></thead><tbody>';
		foreach ( $ids as $id ) {
			$title  = get_the_title( $id );
			$title  = '' === $title ? '#' . $id : $title;
			$link   = get_edit_post_link( $id );
			$reason = Record::load( $id )->error ?? __( 'unknown error', 'image2webp' );
			echo '<tr class="i2w-failed-row"><td>';
			echo $link ? '<a href="' . esc_url( $link ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Both branches escape.
			echo '</td><td>' . esc_html( $reason ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	// ---------- actions ----------

	public static function save(): void {
		self::require_capability();
		check_admin_referer( 'i2w_save' );
		$settings = new Settings();
		$mode     = isset( $_POST['mode'] ) && is_string( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : '';
		if ( in_array( $mode, array( 'normal', 'gentle' ), true ) ) {
			$settings->setMode( $mode );
		}
		$avif_raw   = isset( $_POST['avif'] ) ? sanitize_text_field( wp_unslash( $_POST['avif'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Arrays are rejected by is_string() below.
		$wants_avif = is_string( $avif_raw ) && '' !== $avif_raw && '0' !== $avif_raw;
		$was_avif = $settings->avif();
		$settings->setAvif( $wants_avif && Capabilities::cached()->supports( Format::Avif ) );
		if ( $settings->avif() !== $was_avif ) {
			// The page markup changes (<picture> wrappers come or go): cached pages must not keep the old one.
			\Image2WebP\Delivery\CachePurger::purgeAll();
		}
		self::back( 'saved' );
	}

	/** Unpauses and makes sure a run is scheduled. */
	public static function start(): void {
		self::guard( 'i2w_start' );
		self::refuse_without_webp();
		( new Settings() )->setPaused( false );
		Runner::schedule( 0 );
		self::back( 'started' );
	}

	public static function pause(): void {
		self::guard( 'i2w_pause' );
		( new Settings() )->setPaused( true );
		self::back( 'paused' );
	}

	public static function reoptimize(): void {
		self::guard( 'i2w_reoptimize' );
		self::refuse_without_webp();
		( new Queue() )->requeueAll( true );
		Runner::schedule( 0 );
		self::back( 'reoptimizing' );
	}

	/** Forgets the stored server check, so the next page load looks again. */
	public static function redetect(): void {
		self::guard( 'i2w_redetect' );
		delete_option( Capabilities::OPTION );
		self::back( 'redetected' );
	}

	/**
	 * "Convert now" for one image. Already-converted images are left alone (use Re-optimize all).
	 * Takes the queue lock so it never races the cron runner; if the runner has it, the image is queued instead.
	 */
	public static function convert_one(): void {
		$raw = isset( $_REQUEST['id'] ) ? wp_unslash( $_REQUEST['id'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cast to an int just below; verified per attachment right after.
		$id  = is_scalar( $raw ) ? absint( $raw ) : 0;
		self::guard( 'i2w_convert_one_' . $id );
		self::refuse_without_webp();

		if ( ! in_array( (string) get_post_mime_type( $id ), array( 'image/jpeg', 'image/png' ), true ) ) {
			self::back( 'not_image' );
		}
		$queue = new Queue();
		if ( 'done' === Record::load( $id )->state ) {
			self::back( 'already_done' );
		}

		$lock = new Lock();
		if ( ! $lock->acquire() ) {
			$queue->markPending( $id );
			Runner::schedule( 0 );
			self::back( 'queued' );
		}
		$notice = 'convert_failed';
		$prior  = null;
		try {
			wp_raise_memory_limit( 'image' );
			if ( function_exists( 'set_time_limit' ) && ! in_array( 'set_time_limit', array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) ), true ) ) {
				$current = (int) ini_get( 'max_execution_time' );
				if ( $current > 0 && $current < 120 ) {
					set_time_limit( 120 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- One image can take a while on a slow host.
				}
			}
			if ( 'failed' === Record::load( $id )->state ) {
				$queue->markPending( $id ); // A failed image gets a fresh set of attempts; others keep their count.
			}
			$prior  = Record::load( $id )->attempts;
			$result = Plugin::make_converter()->convert( $id );
			$notice = 'done' === $result->state ? 'converted' : self::failure_key( $result );
		} catch ( \Throwable $e ) {
			Runner::recordCrash( $id, $e, $prior );
			$notice = self::failure_key( Record::load( $id ) );
		} finally {
			$lock->release();
		}
		self::back( $notice );
	}

	/** Fixed message key for a record that did not finish; the raw reason never goes in the URL. */
	private static function failure_key( Record $r ): string {
		if ( str_contains( strtolower( (string) $r->error ), 'memory' ) ) {
			return 'convert_failed_memory';
		}
		return 'failed' === $r->state ? 'convert_gave_up' : 'convert_failed';
	}

	private static function can_make_webp(): bool {
		return Capabilities::cached()->supports( Format::Webp );
	}

	/** Stops an action that needs a WebP encoder when the server has none. */
	private static function refuse_without_webp(): void {
		if ( ! self::can_make_webp() ) {
			self::back( 'no_webp' );
		}
	}

	// ---------- helpers ----------

	private static function require_capability(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'image2webp' ), '', array( 'response' => 403 ) );
		}
	}

	private static function guard( string $nonce_action ): void {
		self::require_capability();
		check_admin_referer( $nonce_action );
	}

	/**
	 * Redirects to the plugin page with a message key and stops (the "Convert now" row action lands here too, so its result always has a notice to show on).
	 */
	private static function back( string $notice ): never {
		$to = admin_url( 'upload.php?page=' . self::SLUG );
		wp_safe_redirect( add_query_arg( Notices::ARG, $notice, $to ) );
		exit;
	}
}
