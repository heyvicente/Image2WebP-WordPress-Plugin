<?php
declare(strict_types=1);

namespace Image2WebP\Tests\Integration\Admin;

use Image2WebP\Admin\SettingsPage;
use Image2WebP\Conversion\Record;
use Image2WebP\Conversion\Stats;
use Image2WebP\Encoder\Capabilities;
use Image2WebP\Format;
use Image2WebP\Queue\Lock;
use Image2WebP\Queue\Queue;
use Image2WebP\Queue\Runner;
use Image2WebP\Settings;
use WP_UnitTestCase;

final class SettingsPageTest extends WP_UnitTestCase {

	private string $work;

	/** @var list<int> */
	private array $uploaded = [];

	public function set_up(): void {
		parent::set_up();
		add_filter( 'pre_http_request', '__return_true' ); // No loopback requests from spawn_cron().
		$this->work = sys_get_temp_dir() . '/i2w-admin-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->work );
		foreach ( [ Settings::MODE, Settings::AVIF, Settings::PAUSED, Lock::OPTION, Stats::OPTION, Capabilities::OPTION ] as $option ) {
			delete_option( $option );
		}
		wp_clear_scheduled_hook( Runner::HOOK );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$_POST = $_GET = $_REQUEST = [];
	}

	public function tear_down(): void {
		foreach ( $this->uploaded as $id ) {
			$dir = dirname( (string) get_attached_file( $id ) );
			foreach ( glob( $dir . '/*.{webp,avif}', GLOB_BRACE ) ?: [] as $f ) {
				unlink( $f );
			}
			wp_delete_attachment( $id, true );
		}
		foreach ( glob( $this->work . '/*' ) ?: [] as $f ) {
			unlink( $f );
		}
		rmdir( $this->work );
		$_POST = $_GET = $_REQUEST = [];
		parent::tear_down();
	}

	private function caps( bool $avif ): void {
		delete_option( Capabilities::OPTION );
		Capabilities::cached(
			static fn() => new Capabilities(
				'gd',
				$avif ? [ Format::Webp, Format::Avif ] : [ Format::Webp ],
				$avif ? [ 'webp' => 'gd', 'avif' => 'gd' ] : [ 'webp' => 'gd' ]
			)
		);
	}

	private function image( string $state, string $mime = 'image/jpeg' ): int {
		$id = self::factory()->attachment->create( [ 'post_mime_type' => $mime, 'post_status' => 'inherit' ] );
		update_post_meta( $id, '_wp_attachment_metadata', [ 'file' => 'x.jpg' ] );
		update_post_meta( $id, Record::STATE_META, $state );
		return $id;
	}

	private function realUpload(): int {
		$path = $this->work . '/img-' . count( $this->uploaded ) . '.jpg';
		$im   = imagecreatetruecolor( 400, 300 );
		imagefilledrectangle( $im, 0, 0, 200, 300, imagecolorallocate( $im, 200, 40, 40 ) );
		imagejpeg( $im, $path, 90 );
		$id               = self::factory()->attachment->create_upload_object( $path );
		$this->uploaded[] = $id;
		return $id;
	}

	private function render(): string {
		ob_start();
		try {
			SettingsPage::render();
			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	/** Runs an admin-post handler and returns the URL it redirected to. */
	private function redirected( callable $handler ): string {
		$hook = static function ( $location ) {
			throw new \RuntimeException( 'redirect:' . $location );
		};
		add_filter( 'wp_redirect', $hook );
		try {
			$handler();
		} catch ( \RuntimeException $e ) {
			return substr( $e->getMessage(), strlen( 'redirect:' ) );
		} finally {
			remove_filter( 'wp_redirect', $hook );
		}
		$this->fail( 'The handler did not redirect.' );
	}

	private function post( string $action, array $fields = [] ): void {
		$_POST    = $fields + [ '_wpnonce' => wp_create_nonce( $action ) ];
		$_REQUEST = $_POST;
	}

	// ---------- page ----------

	public function test_page_shows_progress_and_server_check(): void {
		$this->caps( false );
		$this->image( 'done' );
		$this->image( 'done' );
		$this->image( 'pending' );
		( new Stats() )->add( 3000, 1000 );

		$html = $this->render();

		$this->assertStringContainsString( '2 of 3 images converted', $html );
		$this->assertStringContainsString( 'WebP: supported', $html );
		$this->assertStringContainsString( 'AVIF: not supported', $html );
		$this->assertStringContainsString( 'Converting', $html );
		$this->assertStringContainsString( 'Space saved: 2.0 KB', $html );
	}

	public function test_progress_counts_attachments_not_files(): void {
		$this->caps( false );
		$id = $this->image( 'done' );
		$stats = new Stats();
		$stats->add( 3000, 1000 );
		$stats->add( 3000, 1000 );
		$stats->add( 3000, 1000 ); // Three files for one attachment.
		$this->assertStringContainsString( '1 of 1 images converted', $this->render() );
		$this->assertStringContainsString( 'All done', $this->render() );
		unset( $id );
	}

	public function test_job_state_paused(): void {
		$this->caps( false );
		$this->image( 'pending' );
		( new Settings() )->setPaused( true );
		$html = $this->render();
		$this->assertStringContainsString( 'Paused', $html );
		$this->assertStringContainsString( 'name="action" value="i2w_start"', $html );
	}

	public function test_avif_toggle_disabled_when_unsupported(): void {
		$this->caps( false );
		$html = $this->render();
		$this->assertMatchesRegularExpression( '/<input[^>]*name="avif"[^>]*disabled/', $html );
		$this->assertStringContainsString( 'cannot make AVIF', $html );
	}

	public function test_avif_toggle_enabled_when_supported_and_note_shown(): void {
		$this->caps( true );
		$html = $this->render();
		$this->assertDoesNotMatchRegularExpression( '/<input[^>]*name="avif"[^>]*disabled/', $html );
		$this->assertStringContainsString( '&lt;picture&gt;', $html );
		$this->assertStringContainsString( 'data-src', $html );
		$this->assertStringContainsString( 'swap image addresses', $html );
	}

	public function test_reoptimize_form_has_escaped_confirm(): void {
		$this->caps( false );
		$html = $this->render();
		$this->assertMatchesRegularExpression( '/onsubmit="return confirm\(\'[^"]+\'\);"/', $html );
	}

	public function test_page_requires_capability(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->expectException( \WPDieException::class );
		$this->render();
	}

	public function test_notice_comes_from_fixed_map_only(): void {
		$this->caps( false );
		set_current_screen( 'media_page_image2webp' );
		$_GET['i2w_notice'] = 'queued';
		ob_start();
		\Image2WebP\Admin\Notices::flash();
		$this->assertStringContainsString( 'Queued — conversion is already running', (string) ob_get_clean() );
		$_GET['i2w_notice'] = '<script>alert(1)</script>';
		ob_start();
		\Image2WebP\Admin\Notices::flash();
		$this->assertSame( '', ob_get_clean() );
	}

	// ---------- save ----------

	/** Every admin-post action with a plain nonce: name => handler method. */
	private const SIMPLE = [
		'i2w_save'       => 'save',
		'i2w_start'      => 'start',
		'i2w_pause'      => 'pause',
		'i2w_reoptimize' => 'reoptimize',
		'i2w_redetect'   => 'redetect',
	];

	/** Switches user FIRST, then mints the nonce as that user, so only the capability check can refuse. */
	public function test_every_action_refuses_users_without_capability(): void {
		foreach ( self::SIMPLE as $nonce => $method ) {
			wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
			$this->post( $nonce, [ 'mode' => 'gentle' ] ); // Valid nonce for this very user.
			$this->assertNotFalse( wp_verify_nonce( $_POST['_wpnonce'], $nonce ), 'The nonce is valid for the editor.' );
			try {
				SettingsPage::$method();
				$this->fail( "$method must refuse an editor." );
			} catch ( \WPDieException ) {
				$this->assertSame( 'normal', ( new Settings() )->mode() );
				$this->assertFalse( ( new Settings() )->paused() );
			}
		}
	}

	public function test_every_action_refuses_a_bad_nonce(): void {
		$this->caps( false );
		foreach ( self::SIMPLE as $nonce => $method ) {
			wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
			$this->post( $nonce, [ 'mode' => 'gentle', '_wpnonce' => 'bad' ] );
			try {
				SettingsPage::$method();
				$this->fail( "$method must refuse a bad nonce." );
			} catch ( \WPDieException ) {
				$this->assertSame( 'normal', ( new Settings() )->mode() );
				$this->assertFalse( ( new Settings() )->paused() );
				$this->assertFalse( wp_next_scheduled( Runner::HOOK ) );
			}
		}
	}

	public function test_save_works_for_admin_with_nonce(): void {
		$this->post( 'i2w_save', [ 'mode' => 'gentle' ] );
		$url = $this->redirected( [ SettingsPage::class, 'save' ] );
		$this->assertSame( 'gentle', ( new Settings() )->mode() );
		$this->assertStringContainsString( 'page=image2webp', $url );
		$this->assertStringContainsString( 'i2w_notice=saved', $url );
	}

	public function test_turning_avif_on_or_off_purges_page_caches_and_other_saves_do_not(): void {
		$this->caps( true );
		$purges = 0;
		add_action(
			'i2w_purge_caches_done',
			static function () use ( &$purges ): void {
				++$purges;
			}
		);
		$save = function ( array $fields ): void {
			$this->post( 'i2w_save', $fields );
			$this->redirected( [ SettingsPage::class, 'save' ] );
		};

		$save( [ 'mode' => 'normal', 'avif' => '1' ] );
		$this->assertTrue( ( new Settings() )->avif() );
		$this->assertSame( 1, $purges, 'AVIF on: <picture> markup appears, so cached pages are purged.' );
		$save( [ 'mode' => 'gentle', 'avif' => '1' ] );
		$this->assertSame( 1, $purges, 'Only the speed changed: the pages are the same.' );
		$save( [ 'mode' => 'gentle' ] );
		$this->assertFalse( ( new Settings() )->avif() );
		$this->assertSame( 2, $purges, 'AVIF off: purged again.' );
		$save( [ 'mode' => 'normal' ] );
		$this->assertSame( 2, $purges );
	}

	public function test_array_input_causes_no_warnings(): void {
		$this->caps( true );
		$this->post( 'i2w_save', [ 'mode' => [ 'x' ], 'avif' => [ '1' ] ] );
		$this->redirected( [ SettingsPage::class, 'save' ] );
		$this->assertSame( 'normal', ( new Settings() )->mode() );

		$id       = $this->realUpload();
		$_GET     = [ 'id' => [ (string) $id ], '_wpnonce' => wp_create_nonce( 'i2w_convert_one_0' ) ];
		$_REQUEST = $_GET;
		$url      = $this->redirected( [ SettingsPage::class, 'convert_one' ] );
		$this->assertStringContainsString( 'i2w_notice=not_image', $url );

		set_current_screen( 'media_page_image2webp' );
		$_GET['i2w_notice'] = [ 'queued' ];
		ob_start();
		\Image2WebP\Admin\Notices::flash();
		$this->assertSame( '', ob_get_clean() );
	}

	// ---------- no WebP encoder ----------

	private function noWebp(): void {
		delete_option( Capabilities::OPTION );
		Capabilities::cached( static fn() => new Capabilities( null, [] ) );
	}

	public function test_start_and_reoptimize_refuse_without_webp(): void {
		$this->noWebp();
		( new Settings() )->setPaused( true );
		$id = $this->image( 'done' );
		$this->post( 'i2w_start' );
		$url = $this->redirected( [ SettingsPage::class, 'start' ] );
		$this->assertStringContainsString( 'i2w_notice=no_webp', $url );
		$this->assertStringNotContainsString( 'started', $url );
		$this->assertTrue( ( new Settings() )->paused(), 'Not unpaused.' );
		$this->assertFalse( wp_next_scheduled( Runner::HOOK ) );

		$this->post( 'i2w_reoptimize' );
		$url = $this->redirected( [ SettingsPage::class, 'reoptimize' ] );
		$this->assertStringContainsString( 'i2w_notice=no_webp', $url );
		$this->assertSame( 'done', Record::load( $id )->state );
	}

	public function test_convert_now_refuses_without_webp(): void {
		$this->noWebp();
		$id = $this->realUpload();
		$this->assertStringContainsString( 'i2w_notice=no_webp', $this->convertOne( $id ) );
		$this->assertFalse( get_option( Lock::OPTION ) );
	}

	public function test_start_button_disabled_and_explained_without_webp(): void {
		$this->noWebp();
		$this->image( 'pending' );
		$html = $this->render();
		$this->assertMatchesRegularExpression( '/<input[^>]*value="Start"[^>]*disabled/', $html );
		$this->assertStringContainsString( "can&#039;t make WebP images yet", $html );
	}

	public function test_speed_and_avif_are_fieldsets_with_described_controls(): void {
		$this->caps( false );
		$html = $this->render();
		$this->assertSame( 2, substr_count( $html, '<fieldset>' ) );
		$this->assertStringContainsString( '<legend><strong>Speed', $html );
		$this->assertStringContainsString( 'aria-describedby="i2w-mode-gentle-desc"', $html );
		$this->assertStringContainsString( 'id="i2w-mode-gentle-desc"', $html );
		$this->assertStringContainsString( 'id="i2w-avif-note"', $html );
	}

	public function test_mode_sanitised(): void {
		$this->post( 'i2w_save', [ 'mode' => 'turbo' ] );
		$this->redirected( [ SettingsPage::class, 'save' ] );
		$this->assertSame( 'normal', ( new Settings() )->mode() );
	}

	public function test_avif_saved_only_when_supported(): void {
		$this->caps( false );
		$this->post( 'i2w_save', [ 'mode' => 'normal', 'avif' => '1' ] );
		$this->redirected( [ SettingsPage::class, 'save' ] );
		$this->assertFalse( ( new Settings() )->avif() );

		$this->caps( true );
		$this->post( 'i2w_save', [ 'mode' => 'normal', 'avif' => '1' ] );
		$this->redirected( [ SettingsPage::class, 'save' ] );
		$this->assertTrue( ( new Settings() )->avif() );

		$this->post( 'i2w_save', [ 'mode' => 'normal' ] );
		$this->redirected( [ SettingsPage::class, 'save' ] );
		$this->assertFalse( ( new Settings() )->avif() );
	}

	// ---------- start / pause / reoptimize ----------

	public function test_start_unpauses_and_schedules(): void {
		( new Settings() )->setPaused( true );
		$this->post( 'i2w_start' );
		$this->redirected( [ SettingsPage::class, 'start' ] );
		$this->assertFalse( ( new Settings() )->paused() );
		$this->assertNotFalse( wp_next_scheduled( Runner::HOOK ) );
	}

	public function test_pause_sets_paused(): void {
		$this->post( 'i2w_pause' );
		$this->redirected( [ SettingsPage::class, 'pause' ] );
		$this->assertTrue( ( new Settings() )->paused() );
	}

	public function test_reoptimize_requeues_with_force_and_schedules(): void {
		$a = $this->image( 'done' );
		$r = Record::load( $a );
		$r->files = [ 'x.jpg' => [ 'webp' => [ 'state' => 'converted', 'bytes' => 1, 'source_bytes' => 2 ] ] ];
		$r->save();
		$this->post( 'i2w_reoptimize' );
		$this->redirected( [ SettingsPage::class, 'reoptimize' ] );
		$after = Record::load( $a );
		$this->assertSame( 'pending', $after->state );
		$this->assertTrue( $after->force );
		$this->assertNotFalse( wp_next_scheduled( Runner::HOOK ) );
	}

	public function test_redetect_clears_capabilities_option(): void {
		$this->caps( false );
		$this->assertNotFalse( get_option( Capabilities::OPTION ) );
		$this->post( 'i2w_redetect' );
		$url = $this->redirected( [ SettingsPage::class, 'redetect' ] );
		$this->assertFalse( get_option( Capabilities::OPTION ) );
		$this->assertStringContainsString( 'i2w_notice=redetected', $url );
	}

	// ---------- failed list ----------

	public function test_failed_list_shows_reason_escaped(): void {
		$this->caps( false );
		$id        = $this->image( 'failed' );
		$r         = Record::load( $id );
		$r->error  = 'not enough memory <b>x</b>';
		$r->state  = 'failed';
		$r->save();
		$html = $this->render();
		$this->assertStringContainsString( 'not enough memory &lt;b&gt;x&lt;/b&gt;', $html );
		$this->assertStringNotContainsString( '<b>x</b>', $html );
	}

	public function test_failed_list_is_capped_at_fifty(): void {
		$this->caps( false );
		for ( $i = 0; $i < 52; $i++ ) {
			$this->image( 'failed' );
		}
		$html = $this->render();
		$this->assertSame( 50, substr_count( $html, 'class="i2w-failed-row"' ) );
	}

	// ---------- convert now ----------

	private function convertOne( int $id, ?string $nonce = null ): string {
		$_GET     = [ 'id' => (string) $id, '_wpnonce' => $nonce ?? wp_create_nonce( 'i2w_convert_one_' . $id ) ];
		$_REQUEST = $_GET;
		return $this->redirected( [ SettingsPage::class, 'convert_one' ] );
	}

	public function test_convert_now_row_action(): void {
		$id = $this->realUpload();
		( new Queue() )->markPending( $id );
		$url = $this->convertOne( $id );
		$this->assertSame( 'done', Record::load( $id )->state );
		$this->assertStringContainsString( 'i2w_notice=converted', $url );
		$this->assertFalse( get_option( Lock::OPTION ), 'The lock is released.' );
	}

	public function test_convert_now_when_lock_busy_queues(): void {
		$id = $this->realUpload();
		( new Queue() )->markPending( $id );
		wp_clear_scheduled_hook( Runner::HOOK );
		$other = new Lock();
		$this->assertTrue( $other->acquire() );

		$url = $this->convertOne( $id );

		$this->assertStringContainsString( 'i2w_notice=queued', $url );
		$this->assertSame( 'pending', Record::load( $id )->state );
		$this->assertNotFalse( wp_next_scheduled( Runner::HOOK ) );
		$other->release();
	}

	public function test_convert_now_crash_is_recorded_and_lock_released(): void {
		$id = $this->realUpload();
		( new Queue() )->markPending( $id );
		$hook = static function () {
			throw new \LogicException( 'boom' );
		};
		add_filter( 'get_attached_file', $hook );
		try {
			$url = $this->convertOne( $id );
			$r   = Record::load( $id );
			$this->assertSame( 1, $r->attempts, 'The crash counts as an attempt.' );
			$this->assertSame( 'boom', $r->error );
			$this->assertSame( 'pending', $r->state );
			$this->assertStringContainsString( 'i2w_notice=convert_failed', $url );
			$this->assertStringNotContainsString( 'boom', $url );
			$this->assertFalse( get_option( Lock::OPTION ) );

			// With two attempts already used, the next crash marks it failed, and says so.
			$r           = Record::load( $id );
			$r->attempts = Record::MAX_ATTEMPTS - 1;
			$r->state    = 'pending';
			$r->save();
			$url = $this->convertOne( $id );
		} finally {
			remove_filter( 'get_attached_file', $hook );
		}
		$this->assertStringContainsString( 'i2w_notice=convert_gave_up', $url );
		$this->assertSame( 'failed', Record::load( $id )->state );
	}

	public function test_convert_now_on_done_image_says_already_converted(): void {
		$id = $this->realUpload();
		( new Queue() )->markPending( $id );
		$this->convertOne( $id );
		$url = $this->convertOne( $id );
		$this->assertStringContainsString( 'i2w_notice=already_done', $url );
	}

	public function test_convert_now_checks_nonce_per_attachment_and_capability(): void {
		$id    = $this->realUpload();
		$other = $this->realUpload();
		try {
			$this->convertOne( $id, wp_create_nonce( 'i2w_convert_one_' . $other ) );
			$this->fail( 'Another attachment\'s nonce must be refused.' );
		} catch ( \WPDieException ) {
			$this->assertTrue( true );
		}
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->expectException( \WPDieException::class );
		$this->convertOne( $id );
	}

	public function test_convert_now_ignores_non_images(): void {
		$id  = self::factory()->attachment->create( [ 'post_mime_type' => 'application/pdf' ] );
		$url = $this->convertOne( $id );
		$this->assertStringContainsString( 'i2w_notice=not_image', $url );
	}
}
