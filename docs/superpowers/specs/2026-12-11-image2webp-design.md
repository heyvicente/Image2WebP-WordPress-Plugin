# Image2WebP — Design

Date: 2026-12-11
Status: approved by owner 2026-12-12

## Intent

A free, open-source WordPress plugin, public on GitHub, that makes every image on a site as small as it can be without visibly losing quality, so pages load as fast as possible. The owner will run it on their own site and on client sites they build, mostly with Elementor. Anyone else can install it, so it must work with the other popular page builders and on cheap shared hosting.

Success: on a typical builder-made page, the image bytes delivered drop sharply (WebP, optional AVIF, right-sized), with no visible change to how the site looks and no noticeable slowdown for visitors or editors.

## Goals

1. **Convert on upload.** Every JPEG and PNG uploaded to the Media Library, and every resized copy WordPress generates for it, gets a WebP copy. AVIF copies are optional.
2. **Convert the existing library once.** A background job works through existing images one time and records what's done, so nothing is ever converted twice unless the user asks.
3. **Smallest file that still looks the same.** Where the host allows it, choose the quality per image. Otherwise use a sensible fixed quality.
4. **Never worse.** If a converted copy is not smaller than its source, discard it and keep serving the source.
5. **Gentle mode for weak hosting.** An optional setting that spreads conversion over a longer time so the site never bogs down.
6. **Serve the small copies everywhere.** Visitors receive the WebP or AVIF copy wherever the page references an image from the Media Library, including builder background images.
7. **Right-size images.** Phones and narrow columns download a small copy, not the desktop one.
8. **Keep originals untouched**, so images can be re-compressed later and an uninstall leaves the site exactly as it was.

## Non-goals

- No fallback to the original JPEG or PNG for browsers that can't show WebP (about 97% of browsers can). AVIF is the exception: see Delivery.
- No paid tier, license keys or upsells.
- No cloud or external conversion service. Everything runs on the site's own server.
- No lazy-loading (WordPress core already does this).
- No CDN features.
- Images outside the Media Library are not converted in v1: theme files, external URLs, and files in uploads that aren't attachments.
- Offloaded media (S3 and similar, via WP Offload Media and the like) is not supported in v1.
- CSS background images get WebP or AVIF but are not right-sized in v1.
- Animated GIFs, SVGs and existing WebP uploads are left alone.

## Anti-goals (failure even if it "works")

- Visitors or editors feel the site get slower.
- Any image or layout breaks on any supported builder.
- Original files are modified or deleted.
- Deactivating or uninstalling leaves the site broken or littered with files.
- A heavy settings screen with many knobs. Defaults should be right for almost everyone.

## Constraints

- **Platform (owner's decision):** PHP 8.5.12+ and WordPress 7.2+, the latest secure releases. PHP 8.5.12 (October 2026) fixed two critical remote-code-execution flaws. The plugin refuses to activate on anything older and shows a clear notice saying why. The plugin header carries `Requires PHP: 8.5.12` and `Requires at least: 7.2`.
  - **Policy:** these minimums track the latest secure releases. When a new PHP or WordPress security release ships, the next plugin release raises the minimum to match.
  - **Code:** it may use modern PHP freely (enums, readonly properties, typed properties, first-class callables).
  - **Consequence:** hosts still on older PHP, including patched 8.4.x, can't run the plugin. That's accepted.
- **License:** GPL-2.0-or-later.
- **Encoders:** whatever the host has. Imagick is preferred and GD is the fallback. Detect WebP and AVIF support at runtime (AVIF needs Imagick built with libheif, or GD built with AVIF support). No shell binaries such as `cwebp`, because shared hosts rarely allow them.
- **Builders (owner's answer: client sites are mostly Elementor Pro):**
  - **Fully tested in v1:** current Elementor Pro and Elementor, on both older "sections and columns" pages and newer "containers" pages, plus the block editor (Gutenberg). Real-page checks run on these.
  - **"Should work" in v1:** Divi, Beaver Builder, Bricks and the new Elementor v4 editor. The delivery approach doesn't depend on any one builder. These get editor-mode detection and the generic stylesheet handling, but no real-page test sign-off until someone can test them. The README says so plainly.
  - **WooCommerce:** a WooCommerce product and shop page built with Elementor Pro is included in the tests, because agency sites often include shops. *(My call.)*
- **Performance budget, visitor side:** the page-output pass adds no more than about 5 ms (median) on a page with around 50 images on modest hosting. It adds at most one database query per uncached page, and none when a page cache serves the page.

## Approaches considered (delivery)

How visitors end up receiving the converted copy:

- **A. Swap addresses as the page is sent (chosen by the owner).** Rewrite image URLs in the finished HTML, and in builder-generated stylesheets, to point at the converted copies. It works with any builder, changes nothing in the database and reverts instantly on deactivation. It costs a few milliseconds per uncached page.
- **B. Web-server rewrite rule** (serve photo.jpg.webp when photo.jpg is requested). It's the fastest, but it only sets itself up on Apache and LiteSpeed. Nginx needs manual setup, CDNs such as Cloudflare can cache the wrong variant, and it can't cleanly do AVIF with a WebP fallback. Rejected for v1. It may come back later as an optional speed boost for Apache hosts.
- **C. Make WebP the saved file.** It costs nothing at runtime, but existing images would need URLs rewritten inside posts and every builder's stored data. That's risky, builder-specific, hard to undo and incompatible with an AVIF fallback. Rejected.

## Design

### 1. Conversion

- **Inputs:** attachments with MIME type `image/jpeg` or `image/png`. Skip animated images.
- **Outputs:** for the original file and every size in the attachment metadata, a sibling file named by appending the format, for example `photo-300x200.jpg.webp` and `photo-300x200.jpg.avif`. Appending, rather than replacing the extension, avoids collisions when `photo.jpg` and `photo.png` both exist. *(My call.)*
- **Source for each size:** the matching JPEG or PNG size file that WordPress already made, not a fresh resize. This keeps output identical in dimensions to what WordPress references.
- **Metadata:** strip EXIF and other metadata, keep the orientation applied, and make sure colors stay correct (convert to sRGB if a profile is present). *(My call.)*
- **Quality tuning (Imagick hosts):** for each attachment, search for the lowest quality whose output stays above a similarity threshold compared to the source. Use a metric available in ImageMagick 6, since many hosts are still on 6. Spend at most about 6 encodes per attachment. Tune once on a mid-sized copy and apply that quality to all sizes, with a small bump for the smallest sizes where artefacts show more. The metric, threshold and bump are calibrated on a test set of photos, graphics and screenshots so the difference isn't visible. That calibration is the builder's job.
- **Fixed quality (GD hosts, or if tuning fails):** a sensible default per format (around 75–80 for WebP, lower for AVIF), set during calibration.
- **PNG with transparency:** handle it correctly in both formats. Use lossless or near-lossless WebP when lossy would visibly harm flat graphics. The builder decides the rule during calibration.
- **Never worse:** if the output is greater than or equal to the source size, delete it and record the size as "kept original".
- **Per-attachment record:** post meta (for example `_i2w`) holding the status and, per size and per format, the result (`converted` with its bytes, `kept-original`, or `failed`) plus the quality used. Site-wide totals (count converted, bytes saved) are kept in an option, updated incrementally.

### 2. Background processing

- **Queue:** no extra library. The "queue" is "attachments of supported types without a finished `_i2w` record", read in small batches by ID. The state lives in post meta, so it survives restarts and is naturally resumable. *(My call; Action Scheduler was rejected as too heavy for a lightweight plugin.)*
- **Runner:** a WP-Cron event, plus a non-blocking loopback request to start work promptly after an upload or a "Start" click. A lock (transient with expiry) prevents two runners overlapping.
- **New uploads:** WordPress finishes the upload as normal. The attachment is then queued and the runner is kicked off, so uploads never wait on conversion. Until a copy exists, the page simply serves the original.
- **Normal mode:** each run processes attachments until a time budget is used, about half of `max_execution_time` and capped at about 20 s, then reschedules immediately.
- **Gentle mode:** each run processes one attachment, then waits about a minute before the next run. If the host reports load (`sys_getloadavg`), skip the run when load is high relative to the CPU count. Use a conservative memory check before opening large images, and defer images that would exceed it. A large library may take a day or more, and visitors won't notice.
- **One-time:** once an attachment's record is complete for the enabled formats, it is never processed again. If the user later enables AVIF, only the missing AVIF copies are generated, again as a one-time pass.
- **Re-optimize all:** a manual button that clears the records and regenerates from the originals, for example after a future quality improvement.
- **WP-CLI:** `wp image2webp convert [--all] [--gentle]`, `wp image2webp status` and `wp image2webp reset`, for agencies with shell access. This avoids relying on traffic-driven cron.
- **Failures:** each attachment gets up to 3 attempts, then it is marked failed with the reason and shown in the admin. One bad image never blocks the queue.

### 3. Delivery (page output)

- **Where it runs:** front-end page requests only. Start an output buffer on `template_redirect`. Skip admin, REST, AJAX, feeds, sitemaps, `robots.txt`, non-HTML responses, and builder editor and preview modes (Elementor editor and preview, the Divi visual builder, the Beaver Builder editor, the Bricks builder, the block editor preview).
- **URL swap (WebP only, the default):** scan the HTML once for URLs under the uploads base URL ending in `.jpg`, `.jpeg` or `.png`. Match plain forms and JSON-escaped forms (`https:\/\/…`), because builders put image URLs in `data-settings` JSON. When a converted sibling exists, replace the URL. This covers `src`, `srcset`, `data-*` attributes, inline `style` background images, `<style>` blocks and JSON. No fallback is needed, so a blanket swap is correct.
- **Existence check:** resolve the URL to a path and check for the sibling. Use PHP's stat cache, plus a per-request memo for repeated URLs. Keep within the performance budget.
- **Exclusions:** `og:image` and `twitter:image` meta tags (social platforms handle WebP poorly), site icon and favicon links, any element with a `data-i2w-skip` attribute or `i2w-skip` class, and a developer filter for custom exclusions.
- **AVIF enabled:** `<img>` tags are wrapped in `<picture>` with an AVIF `<source>`, and the `<img>` keeps the WebP URLs. Background images in inline styles get `image-set()` with `type()` (AVIF, then WebP). Everything else (data attributes, JSON) gets WebP. The settings note that AVIF mode adds `<picture>` wrappers, which can affect a few themes' CSS, and that this is why it's off by default.
- **Builder-generated stylesheets:** Elementor, Divi, Beaver Builder, Bricks and others write background images into static CSS files. When the output pass sees a `<link rel="stylesheet">` pointing at a local file under `wp-content` (excluding core and the plugin's own files), it uses a swapped shadow copy instead. The copy lives in `uploads/image2webp/css/`, with the image URLs swapped and relative `url()` paths made absolute. It is named by the source path and modification time, so it refreshes automatically when the builder regenerates its CSS. Copies are created lazily on first sight, and only when the source actually references convertible uploads images; otherwise the original link is left as is and that decision is cached. This is builder-agnostic. Deactivating stops the swap instantly, and uninstalling deletes the folder. *(My call; it replaces per-builder CSS hooks.)*
- **Page caches:** the output is the same for every visitor, so it caches normally. When a batch of conversions finishes, call the purge function of common cache plugins (WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache, SiteGround, and the Elementor CSS cache where relevant), so pages pick up new copies. Throttle purges, at most about once every 10 minutes during a long run.

### 4. Right-sizing

- **More sizes to choose from:** register extra in-between sizes so no step between about 300 px and 2048 px is larger than roughly 1.5× (for example 480, 640 and 1280 alongside core's 300, 768, 1024, 1536 and 2048). Generate them for existing images during the one-time pass, from the original upload. The builder decides the exact list.
- **Lazy images:** make sure every lazy-loaded `<img>` that has a `srcset` has `sizes` starting with `auto`. Browsers that support it pick the size from the real rendered width; others fall back to the rest of the value. WordPress core does this for images that go through its filters. The output pass adds it to builder-rendered images that missed it.
- **Images with no srcset:** some builder widgets output a single full-size URL. For `<img>` tags pointing at a Media Library file without `srcset`, look up the attachments in one batched query per page (cached) and add `srcset` and `sizes`.
- **Above-the-fold (eager) images, built last:** with Elementor, use the column and container width settings stored with the page to write an accurate `sizes` value for eager images. Other builders keep WordPress's default `sizes` for eager images in v1.

### 5. Admin

A single settings page under **Media → Image2WebP**:

- **Status:** images converted out of total, bytes saved, the job's state (running, paused or done), and the failed list with reasons.
- **Server check:** the encoder found, and whether WebP and AVIF are supported, in plain words.
- **Settings:** Speed (Normal or Gentle) and AVIF (on or off; disabled with an explanation when the host can't make AVIF).
- **Actions:** Start or Pause conversion, and Re-optimize all (with a confirmation).
- **Media Library:** a column showing the saving per image, plus a "Convert now" row action.

No other settings in v1. Developers get filters for quality, exclusions and sizes.

### 6. Lifecycle

- **Activation:** check requirements (WordPress and PHP versions, an encoder with WebP). If they're missing, show a clear notice and do nothing else. Otherwise schedule the one-time pass, in Normal mode by default.
- **Deactivation:** stop the output swap and the job. Keep the converted files, so reactivating is instant. Purge page caches so cached pages stop referencing the copies.
- **Uninstall:** delete every `.webp` and `.avif` sibling the plugin made, the plugin's extra size files (and remove them from attachment metadata), the `uploads/image2webp/` folder, all post meta, options and scheduled events. Originals and core sizes are never touched.
- **Distribution and updates (owner's answer: GitHub only, not the WordPress.org directory):** the plugin checks releases of `heyvicente/Image2WebP-WordPress-Plugin`, so installed sites get normal WordPress update notices and one-click updates. Releases are tagged versions with a built plugin zip attached by CI, and the update checker installs that zip. No WordPress.org `readme.txt`, assets or SVN process in v1.
- **Multisite:** works per site. There is no network-level UI in v1.
- **Edited images:** when an image is edited in WordPress (crop or rotate) or its sizes are regenerated, clear its record and requeue it.
- **Other optimisers** (LiteSpeed Cache image optimisation, EWWW, WebP Express, ShortPixel, Elementor Image Optimizer and similar): coexist. Every file the plugin writes is recorded in its post meta, and only recorded files are ever overwritten or deleted. If a sibling it didn't make already exists, leave it alone and serve it. When a known optimiser with its own WebP delivery or HTML rewriting is active, show an admin notice recommending that its WebP feature be turned off, to avoid double rewriting. *(My call.)*
- **Extra sizes** are hidden from the editor's size pickers. They exist only to feed `srcset`. *(My call.)*
- **Shadow CSS freshness:** the shadow copy's cache key also includes a counter that increments when conversions finish, so stylesheets pick up newly converted images. *(My call.)*

## Left to the builder

- Code structure, class layout and naming beyond the `i2w` / `image2webp` prefix.
- The similarity metric, threshold, quality search range and per-format defaults, calibrated on a test image set that is committed with the tests.
- The exact list of extra sizes, within the 1.5× guideline.
- The exact time budgets, load thresholds and Gentle-mode spacing, within the stated intent.
- How the Elementor eager-image `sizes` calculation reads column widths.
- The test approach. It must include a performance check against the visitor-side budget and real-page checks on each supported builder.
