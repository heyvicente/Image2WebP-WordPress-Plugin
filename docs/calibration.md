# Quality tuning calibration

Command: `docker compose run --rm test php bin/calibrate.php tests/fixtures/calibration /app/.calibration`
Fixtures: see `tests/fixtures/calibration/SOURCES.md`. Engines: Imagick for WebP, GD for AVIF (this image).

## Constants (`src/Conversion/Tuning.php`)

All values are **provisional, pending owner visual confirmation** (crops in `.calibration/crops/`, side by side at 100%). Revision 2: SSIM at 256 px luma was too lenient (full-size detail loss vanished when downscaled), so `LUMA_WIDTH` 256 -> 512, `WEBP_MIN` 40 -> 50, `AVIF_MIN` 30 -> 40. Revision 3: waffles WebP q50 and the large photo's AVIF q40 were still visibly soft, so `SSIM_TARGET` 0.985 -> 0.993.

| Constant | Value | Status |
| --- | --- | --- |
| `SSIM_TARGET` | 0.993 | provisional, pending owner visual confirmation |
| `WEBP_MIN` / `WEBP_MAX` | 50 / 90 | provisional, pending owner visual confirmation |
| `AVIF_MIN` / `AVIF_MAX` | 40 / 80 | provisional, pending owner visual confirmation |
| `WEBP_FIXED` | 80 | provisional, pending owner visual confirmation |
| `AVIF_FIXED` | 60 | provisional, pending owner visual confirmation |
| `LUMA_WIDTH` | 512 | provisional, pending owner visual confirmation |
| `MAX_ENCODES`, `REFERENCE_WIDTH`, `SMALL_WIDTH`, `SMALL_BUMP` | 6, 1024, 300, 5 | unchanged |

Revision 4: `WEBP_FIXED` 78 -> 80 and `AVIF_FIXED` 55 -> 60 so the GD/fallback path sits near the tuned photo results. Visual check passed by the controller at `SSIM_TARGET` 0.993; owner confirmation still pending. The results table below was refreshed with the 80/60 fixed qualities.

## Results

Tuned = quality chosen by `QualityTuner`; fixed = `WEBP_FIXED` / `AVIF_FIXED`. "saved" is against the source file.

| File | Fmt | Tuned q | SSIM | Source B | Tuned B | Saved | Fixed q | Fixed SSIM | Fixed B | Saved |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| 2004-07-22-DSC_0007.jpg | webp | 90 | 0.9939 | 87348 | 65700 | 24.8% | 80 | 0.9851 | 43502 | 50.2% |
| 2004-07-22-DSC_0007.jpg | avif | 73 | 0.9931 | 87348 | 48649 | 44.3% | 60 | 0.9877 | 39600 | 54.7% |
| canola.jpg | webp | 86 | 0.9933 | 203156 | 70828 | 65.1% | 80 | 0.9890 | 57032 | 71.9% |
| canola.jpg | avif | 66 | 0.9934 | 203156 | 46889 | 76.9% | 60 | 0.9904 | 42705 | 79.0% |
| oval-or8.png | webp | 50 | 0.9976 | 25707 | 28226 | -9.8% | 80 | 0.9990 | 30378 | -18.2% |
| oval-or8.png | avif | 40 | 0.9992 | 25707 | 6671 | 74.0% | 60 | 1.0000 | 9324 | 63.7% |
| photo-large-33772.jpg | webp | 73 | 0.9931 | 176615 | 57018 | 67.7% | 80 | 0.9945 | 76154 | 56.9% |
| photo-large-33772.jpg | avif | 51 | 0.9932 | 176615 | 31389 | 82.2% | 60 | 0.9949 | 49291 | 72.1% |
| screenshot-ui.png | webp | 50 | 0.9981 | 98025 | 28528 | 70.9% | 80 | 0.9992 | 36806 | 62.5% |
| screenshot-ui.png | avif | 40 | 0.9991 | 98025 | 14097 | 85.6% | 60 | 0.9996 | 15881 | 83.8% |
| sugarloaf-mountain.jpg | webp | 90 | 0.9905 | 46269 | 4480 | 90.3% | 80 | 0.9838 | 2694 | 94.2% |
| sugarloaf-mountain.jpg | avif | 80 | 0.9919 | 46269 | 2928 | 93.7% | 60 | 0.9873 | 1782 | 96.1% |
| test8.png | webp | 50 | 0.9992 | 45231 | 22564 | 50.1% | 80 | 0.9995 | 28274 | 37.5% |
| test8.png | avif | 40 | 0.9989 | 45231 | 67921 | -50.2% | 60 | 0.9998 | 84278 | -86.3% |
| waffles.jpg | webp | 72 | 0.9930 | 68655 | 17282 | 74.8% | 80 | 0.9956 | 22128 | 67.8% |
| waffles.jpg | avif | 51 | 0.9932 | 68655 | 12488 | 81.8% | 60 | 0.9964 | 17929 | 73.9% |

PNG lossless WebP versus tuned lossy WebP:

| File | Lossless B | Tuned lossy B | Smaller |
| --- | --- | --- | --- |
| oval-or8.png | 14552 | 28226 | lossless |
| screenshot-ui.png | 19794 | 28528 | lossless |
| test8.png | 32066 | 22564 | lossy |

## Observations

- Every photo's WebP and AVIF is smaller than its JPEG. Tuned savings are 24.8% to 90.3% for WebP and 44.3% to 93.7% for AVIF (DSC_0007 WebP only 24.8%, canola 65.1%, waffles 74.8%, large photo 67.7%, sugarloaf 90.3%).
- Tuned quality over the 8 fixtures (sorted median): WebP min 50, median 73, max 90; AVIF min 40, median 51, max 80. Photos tune at WebP q72 to 90 and AVIF q51 to 80. The three graphics still sit on the floors (WebP 50, AVIF 40).
- Sugarloaf WebP (q90) and DSC_0007 WebP (q90) hit `WEBP_MAX`; sugarloaf AVIF (q80) hits `AVIF_MAX`. On those sources the ceiling decides the result.
- The fixed qualities (WebP 80, AVIF 60) give photo SSIM of 0.984 to 0.996, a little below the tuned 0.993 target on DSC_0007, canola and sugarloaf, and they are larger than the tuned output on waffles and the large photo (e.g. large photo WebP 76154 B fixed vs 57018 B tuned). That is the expected cost of the no-tuning fallback path.
- Flat or palette PNGs can come out larger than the source as lossy WebP (oval-or8: -9.8% tuned) or lossy AVIF (test8: -50.2% tuned). Lossless WebP won for 2 of 3 PNGs. The conversion step (later task) should keep the smallest of source, lossy and lossless.
- The fixture set has no real 4000 px photo (largest real photo is 1920x1080).
- `screenshot-ui.png` is reproducible with `bin/make-screenshot-fixture.php <output.png>`.
