<?php
/**
 * Registers every admin-side hook. Called only when is_admin(), so visitors never load any of it.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

namespace Image2WebP\Admin;

final class Admin {

	public static function register(): void {
		SettingsPage::register();
		MediaColumn::register();
		Notices::register();
	}
}
