# Image2WebP manual checklist

Run this on a **staging copy** of a real client site that uses Elementor Pro and WooCommerce. Never on the live site.

Tick each box when it works. If something doesn't, write down what you saw, the page address and a screenshot, and report it on the [GitHub issues page](https://github.com/heyvicente/Image2WebP-WordPress-Plugin/issues).

Everything for the plugin is under **Media → Image2WebP** in the dashboard.

**How to see which images a page loads:** open the page in Chrome, right-click and choose **Inspect**, then open the **Network** tab and click **Img**. Reload the page. The **Name** column shows each image file. A converted image ends in `.webp` (or `.avif` when AVIF is on).

## 1. Install

- [ ] Download `image2webp.zip` from the latest GitHub release. Go to **Plugins → Add New Plugin → Upload Plugin**, upload it and click **Activate**. No errors appear.
- [ ] Open **Media → Image2WebP**. The **Server check** box names the image tool (Imagick or GD) and says whether WebP and AVIF are supported. This matches what your host says the server has.

## 2. Converting the library

- [ ] With **Speed** set to **Normal**, the **Status** box counts up until it says **All done**. Note roughly how long it took.
- [ ] While it runs, open a few pages of the site every few minutes. They load at their usual speed.
- [ ] On a second staging site (or after **Re-optimize all**), set **Speed** to **Gentle** and let it finish too. Pages stay quick the whole time.
- [ ] **Failed images** is empty, or every image listed there has a reason that makes sense (for example, not enough memory for a huge image).
- [ ] In **Media → Library** (list view), the Image2WebP column shows how much each image saved.

## 3. Pages to check

For each page below, use the Network tab (see the top of this page) and check that **images are `.webp`, no image is broken, and the layout looks exactly as before**.

- [ ] The home page, including an Elementor Pro hero with a background slideshow. Let the slideshow run through all its slides.
- [ ] A page with an Elementor Pro gallery. Open an image in the lightbox too.
- [ ] A page with an Elementor posts widget (the featured images of the posts).
- [ ] A WooCommerce product page. Hover over the main image to zoom, click it to open the lightbox, and click through the gallery thumbnails.
- [ ] The shop page (the list of products).
- [ ] The mini-cart: add a product, then open the cart in the header. The product picture shows.

## 4. Right size on phones

- [ ] In Chrome's Inspect panel, click the phone icon (top left) and choose an iPhone. Reload the home page and a product page. In the Network tab, click an image and look at its width (in the file name or under **Preview**). It should be about the width it fills on screen times 2 or 3 (the phone's pixel density), not 1536 pixels or more.

## 5. Picture quality

The plugin picks the smallest file that still looks the same as the original: it aims for a match score (SSIM) of 0.993 out of 1, and only uses WebP quality 50 to 90 and AVIF quality 40 to 80.

- [ ] Pick a few images: two or three photos, a screenshot with small text, and a PNG logo with a see-through background. Open each original and its `.webp` copy side by side at 100% zoom (in the Network tab, right-click the image and open it in a new tab; remove `.webp` from the end of the address to see the original).
- [ ] They look the same. The logo's see-through background stays see-through.
- [ ] If an image looks soft, blurry or blocky, or text is harder to read, report the image (attach the original file) and say what looks different.
- [ ] **Sideways phone photo:** upload a photo taken on a phone held sideways (portrait). Once converted, open its `.webp` copy. It shows the right way up, the same as in the Media Library.

## 6. AVIF

- [ ] Tick **Also make AVIF copies** under **Media → Image2WebP**, click **Save settings**, and wait for the status to say **All done** again.
- [ ] Visit the pages from section 3 in the latest Safari, Chrome and Firefox. Images show and look right, and the layout hasn't moved.
- [ ] With the site's page cache on, visit a cached page in a private window right after saving. It already uses the new markup (look for `.avif` in the Network tab): turning AVIF on or off clears the page cache by itself.
- [ ] If anything looks off, untick AVIF again and save. Pages go straight back to WebP, cached pages included.

## 7. Real page speed

- [ ] Before installing the plugin, run Lighthouse (Chrome Inspect panel → **Lighthouse** → **Analyze page load**) on the heaviest Elementor page, or time how long it takes to load. Write the score and the total size of images down.
- [ ] Do the same after conversion has finished. The page should be lighter and at least as fast.

## 8. Sharing on social media

- [ ] Paste a page address into the [Facebook Sharing Debugger](https://developers.facebook.com/tools/debug/) and click **Scrape Again**. The preview image is still the JPEG (its address doesn't end in `.webp`).

## 9. Other plugins

- [ ] **Other image optimisers:** with another image optimiser active (for example EWWW, ShortPixel, Smush or Imagify), a notice appears in the dashboard suggesting you turn off *its* WebP feature.
- [ ] **Cache plugins:** with the site's page cache on, after a batch of images finishes converting, visit a cached page in a private window. It shows `.webp` images within about 10 minutes, without clearing the cache by hand.

## 10. Big multisite networks

Only if you have a large network (over 10,000 sites) to test on.

- [ ] After network activation, a site doesn't start converting on its own. It starts when someone uploads a new image there, or when an admin clicks **Start** on that site's **Media → Image2WebP** page.

## 11. WP-CLI

Only if the host has WP-CLI (ask the host if you're not sure).

- [ ] `wp image2webp status` shows progress, space saved and WebP/AVIF support.
- [ ] `wp image2webp convert --all` keeps going until nothing is waiting.
- [ ] `wp image2webp cleanup --yes` removes every copy. Afterwards **Media → Image2WebP** shows conversion as **Paused**, and nothing converts until you press **Start**.

## 12. Updates

Once a newer version has been published on GitHub:

- [ ] **Dashboard → Updates** offers the new Image2WebP version, and updating works.
- [ ] Right after a new release is published, clicking **Check again** on **Dashboard → Updates** shows it straight away.

## 13. Deleting images, switching off and removing

- [ ] Delete a converted image in **Media → Library** (choose **Delete permanently**). Using the host's file manager or FTP, check its month folder in `wp-content/uploads`: its `.webp` and `.avif` copies are gone too.

- [ ] **Deactivate** the plugin. Reload the pages from section 3: they show the original JPEG and PNG images, nothing is broken, and backgrounds still appear (the page styles go back to the originals too).
- [ ] Turn off and remove any other image optimiser first: their own WebP files are left alone by design, so they would still show up below. Then activate Image2WebP again, deactivate it and click **Delete**. Using the host's file manager or FTP, look in `wp-content/uploads`: no `.webp` or `.avif` files made by the plugin remain, the `image2webp` folder is gone, and all the original images are still there and open normally.
- [ ] With a page cache plugin turned on, visit a page with images in phone view first so the cache keeps a copy. Then delete Image2WebP as above and reload that page in phone view (your browser's phone view, or a real phone): no image is broken.

## 14. Other page builders

Only if you have a site built with one of these. On the home page, check that images are `.webp` and nothing is broken. Then write the result into the **Page builders** section of the README.

- [ ] Divi
- [ ] Beaver Builder
- [ ] Bricks
