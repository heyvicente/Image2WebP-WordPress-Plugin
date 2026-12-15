# Image2WebP

Image2WebP makes the images on your WordPress site smaller, so your pages load faster. It works quietly in the background and you don't need to change how you build your pages.

It's free and open source (GPL-2.0-or-later). There is no paid version, no account and no outside service: everything happens on your own server.

## What it does

- **Makes a WebP copy of every image.** Each JPEG and PNG in your Media Library gets a WebP copy, and so does every smaller size WordPress makes of it. WebP files are usually much smaller and look the same.
- **Picks the smallest copy that still looks right.** Where your server allows it, Image2WebP tries a few quality levels for each image and keeps the smallest one that looks the same as the original. If a copy turns out bigger than the original, it's thrown away and the original is used.
- **Handles new uploads and your existing library.** New uploads are converted shortly after they finish. Images you already had are converted once, a few at a time, in the background.
- **Shows visitors the small copies.** As a page is sent to a visitor, image addresses are switched to the WebP copies. This includes page-builder background images and builder stylesheets. Nothing in your database is changed, so switching the plugin off puts everything back at once.
- **Sends the right size.** Phones and narrow columns get a smaller copy instead of the full desktop image. To make this work better, the plugin adds three extra in-between sizes (450, 640 and 1280 pixels wide). They don't appear in the editor's size pickers.
- **AVIF too, if you want.** AVIF files are even smaller than WebP. This is off by default (see [AVIF](#avif)).
- **Never touches your originals.** Your uploaded files and the sizes WordPress made stay exactly as they were.

About 97% of browsers can show WebP. Image2WebP doesn't keep a JPEG fallback for the rest.

## What you need

- **PHP 8.5.12 or newer** and **WordPress 7.2 or newer.**
- A server image tool that can make WebP: **Imagick** (preferred) or **GD**. Most hosts have one of them. AVIF needs Imagick or GD built with AVIF support.

If your site is older than this, Image2WebP shows a notice saying what needs updating and does nothing else. It won't break your site.

**About these minimums:** they follow the latest secure releases of PHP and WordPress. PHP 8.5.12 fixed two serious security holes. When a new PHP or WordPress security release comes out, the next Image2WebP release raises its minimum to match. If your host can't keep up, the plugin version you already have keeps working. You just won't be offered updates that need a newer server.

## Installing

1. Go to the [latest release](https://github.com/heyvicente/Image2WebP-WordPress-Plugin/releases/latest) on GitHub and download **image2webp.zip**. Use this file, not the "Source code" downloads.
2. In WordPress, go to **Plugins → Add New Plugin → Upload Plugin**, choose the zip and click **Install Now**.
3. Click **Activate**.

That's it. Conversion starts by itself. You can watch progress under **Media → Image2WebP**.

## Updates

Image2WebP isn't in the WordPress.org plugin directory. It updates from its GitHub releases instead, and that works just like any other plugin. When a new version is out, you'll see the usual "update available" notice on your Plugins screen. Click **Update now** (or turn on auto-updates). **View details** shows what the new version needs and links to the list of changes.

Your site checks GitHub about twice a day, at the same time WordPress checks for its own updates, never while visitors browse. If GitHub can't be reached, nothing breaks: an update that was already waiting stays on offer, and the site asks GitHub again an hour later. Clicking **Check again** on the **Dashboard → Updates** screen asks GitHub straight away.

If a new version needs a newer PHP or WordPress than your site has, WordPress tells you so and won't install it.

## Settings

Everything lives on one page: **Media → Image2WebP**. The defaults suit almost every site.

- **Status:** how many images are converted, how much space you've saved, whether the job is running, paused or done, and any images that couldn't be converted (and why).
- **Server check:** which image tool your server has, and whether it can make WebP and AVIF.
- **Speed:**
  - **Normal** converts as many images as it can in each run. Good for most sites.
  - **Gentle** converts one image at a time with a pause in between, and waits when the server is busy. Choose it for cheap shared hosting. A big library may take a day or more, but visitors won't notice.
- **AVIF:** also make AVIF copies (see below).
- **Start / Pause** the background job, and **Re-optimize all** to convert every image again from scratch. It also retries images that couldn't be converted before.

The Media Library also gets a column showing how much each image saved, and a **Convert now** link for a single image.

### AVIF

AVIF copies are smaller still, but they take longer to make, and showing them means wrapping each image in a `<picture>` tag. That's why AVIF is off by default. Before turning it on, it helps to know:

- **Lazy-load plugins:** images handled by a lazy-load plugin that uses `data-src` get WebP only, not AVIF. That includes Smush, LiteSpeed Cache, Perfmatters, EWWW, WP Rocket and similar. If you use one of these, AVIF won't add much.
- **Scripts that change images:** sliders, colour swatches or galleries that swap an image's address with JavaScript may show the original instead of the AVIF copy, because the `<picture>` wrapper still points at the old one.
- **Theme styling:** a theme rule written for an image directly inside another element (for example `figure > img`) stops matching once the image sits inside a `<picture>`.
- **The wrapper:** the `<picture>` tag carries `style="display:contents"`, so it doesn't add a box of its own and the image keeps its place in grids and flex layouts. A few very old browsers ignore that style, and scripts or styles that expect the image's direct parent to be a certain element may see the `<picture>` instead.
- **Strict security headers:** if your site sends a Content-Security-Policy that blocks inline `style` attributes, browsers ignore `display:contents` and the wrapper becomes an ordinary inline box. That can shift some layouts.

If something looks off after turning AVIF on, turn it off again. Your pages go back to WebP straight away.

## Page builders

The plugin works on the finished page, so it doesn't depend on any one builder.

- **Tested:** Elementor and Elementor Pro (older "sections and columns" pages and newer "containers" pages), the block editor (Gutenberg), and WooCommerce product and shop pages built with Elementor Pro.
- **Should work, not yet tested on real sites:** Divi, Beaver Builder, Bricks and the new Elementor v4 editor. If you use one of these, please [report](https://github.com/heyvicente/Image2WebP-WordPress-Plugin/issues) anything that looks wrong.

While you're editing or previewing in a builder, the plugin stays out of the way and shows the original images.

## Keeping an image as it is

To stop Image2WebP from changing an image (or everything inside an element), add the class `i2w-skip` or the attribute `data-i2w-skip` to it. In most builders you'll find a "CSS classes" box in the element's Advanced settings:

```html
<img src="logo.png" class="i2w-skip" alt="">
<div data-i2w-skip>…nothing in here is changed…</div>
```

Social-sharing images (`og:image`, `twitter:image`) and site icons are always left as they are, because some social networks handle WebP poorly.

## Working with other plugins

- **Other image optimisers** (EWWW Image Optimizer, WebP Express, ShortPixel, LiteSpeed Cache image optimisation, Image Optimizer by Elementor, Imagify, Smush, Converter for Media, Modern Image Formats): if one of these is active, the plugin shows a notice suggesting you turn off *its* WebP feature, so the work isn't done twice. You don't need to remove the other plugin. Image2WebP never overwrites or deletes a file it didn't make. If another plugin already made a WebP copy, it's left alone and used. If that copy goes away later (say, after you turn off the other plugin's WebP feature), Image2WebP makes its own the next time the image is converted.
- **Page caches:** when new images finish converting, Image2WebP clears the page cache, at most about once every 10 minutes, so visitors get the new copies. Turning AVIF on or off clears it straight away, because the page markup changes. It knows WP Rocket, W3 Total Cache, WP Super Cache, SiteGround Optimizer, LiteSpeed Cache, Nginx Helper, Breeze, WP Fastest Cache, Hummingbird, Cache Enabler, WP Engine and Kinsta.
- **Multisite:** each site converts its own images and has its own settings page. On a small network, activating the plugin for the whole network starts every site after a short delay. On a large network (WordPress counts more than 10,000 sites as large), sites don't start all at once. Each site starts with its first new upload, or when an admin clicks **Start** on that site's Image2WebP page.

Not supported yet: images that aren't in the Media Library (theme files, images from other websites), media moved to cloud storage (such as WP Offload Media), animated GIFs and SVGs. Background images set in CSS get WebP but aren't resized.

## Deactivating and uninstalling

- **Deactivate:** pages go back to the original images straight away and the background job stops. The converted copies stay on disk, so turning the plugin back on is instant. Page caches are cleared so no cached page points at the copies.
- **Deleting an image** in the Media Library also deletes its WebP and AVIF copies. If you edit an image in WordPress (crop, rotate or scale), the copies of the files it replaced stay on disk, unused, until the image is deleted or the plugin's data is removed (uninstall or `wp image2webp cleanup`). Images deleted while the plugin is deactivated keep their copies on disk, and uninstalling can't find them afterwards: delete those `.webp` and `.avif` files by hand if you need the space.
- **Delete (uninstall):** removes the WebP and AVIF copies the plugin made, its three extra sizes (and their image-editor backups), the `uploads/image2webp/` folder, and all its settings, records and scheduled runs, then clears the page cache so no cached page points at the removed files. **Your original images and the sizes WordPress made are never deleted.** A CDN or edge cache that the plugin doesn't know (it knows the page caches listed above) may keep serving pages that point at removed files until those pages expire there; clear it by hand if you can.

## For developers

### WP-CLI

Useful on large libraries or when WP-Cron doesn't run often.

| Command | What it does |
| --- | --- |
| `wp image2webp convert` | Converts the next batch of 10 waiting images. |
| `wp image2webp convert --all` | Keeps going until nothing is waiting. |
| `wp image2webp convert --all --gentle` | Same, one image at a time with a 60-second pause, waiting while the server is busy. |
| `wp image2webp status [--format=json]` | Shows progress, savings, failures, mode, and WebP/AVIF support. |
| `wp image2webp reset [--yes]` | Marks every image to be converted again, including ones that failed. Nothing is converted until you run `convert`. |
| `wp image2webp cleanup [--yes]` | Deletes every copy and all plugin data, like uninstalling but with the plugin still installed, and leaves the background job **paused**. Press **Start** or run `convert` to begin again. |

`convert` runs even when the background job is paused, and only one conversion runs at a time. If you stop `convert` with Ctrl-C, its lock can stay held for up to 5 minutes before another run can start.

### Filters

- **`i2w_skip_url`** `( bool $skip, string $url ): bool`: return `true` to leave an uploads image URL unchanged on the page. It runs inside an output-buffer handler, so your callback must not `echo` anything or call `ob_start()`. It is called once per distinct URL per page and the answer is reused, so return the same answer for the same URL.

  ```php
  add_filter( 'i2w_skip_url', fn( $skip, $url ) => $skip || str_contains( $url, '/do-not-convert/' ), 10, 2 );
  ```

- **`i2w_cache_purgers`** `( array<string, callable> $purgers ): array`: the page-cache purge functions called after conversions, keyed by name. Add your host's purge or remove one.
- **`i2w_available_memory`** `( int $bytes ): int`: free memory, in bytes, that the converter assumes before opening an image. Images that won't fit are recorded as failed ("not enough memory") instead of crashing.

### Actions

- **`i2w_batch_done`** `( int $converted, int $remaining )`: after each background or WP-CLI batch.
- **`i2w_attachment_converted`** `( int $attachment_id, Image2WebP\Conversion\Record $record )`: fires after an image's conversion run finishes (also for skipped files, such as animated PNGs or copies kept as the original because they were not smaller).
- **`i2w_purge_caches_done`** `()`: after the page caches have been purged.

### How it fits together

- Copies sit next to the original with the format appended: `photo-300x200.jpg.webp`, `photo-300x200.jpg.avif`. Each attachment's `_i2w` post meta lists the files the plugin made, and only those are ever overwritten or deleted. `_i2w_state` is `pending`, `done` or `failed`.
- Conversion runs in a self-pacing WP-Cron job. A lock makes sure cron, a loopback request and WP-CLI never work on the same image at once, and every file is written to a temporary name first and then renamed.
- Delivery is a single output buffer on front-end HTML pages. It skips admin, REST, AJAX, feeds, sitemaps and builder editors, and on any error the page is sent unchanged.

### Development

Everything runs in Docker:

```sh
docker compose build
docker compose run --rm test composer install
docker compose run --rm test composer test        # unit and integration tests
docker compose run --rm test composer test:perf   # the strict speed budget, with the timings
docker compose run --rm test composer lint        # WordPress security sniffs
```

The strict speed budget (a 50-image page in under 5 ms) is in the `perf` test group. `composer test` leaves it out, because shared machines are too noisy to judge it, and keeps only a loose 10 ms check. CI runs `composer test:perf` in a separate `perf` job that never fails the build: read its timings in the log.

### Releasing

1. Raise the version in both the `Version:` header and `I2W_VERSION` in `image2webp.php`.
2. Commit, then push a tag with the same version: `git tag v0.2.0 && git push origin v0.2.0`.
3. The Release workflow checks that the tag matches the version, runs the tests, builds `image2webp.zip` with `git archive` (`.gitattributes` keeps tests, docs and tooling out), checks the zip holds only the plugin, and publishes a GitHub release with the zip and `manifest.json`. Installed sites pick it up at their next update check.
