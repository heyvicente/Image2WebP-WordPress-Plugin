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

Revision 4: `WEBP_FIXED` 78 -> 80 and `AVIF_FIXED` 55 -> 60 so the GD/fallback path sits near the tuned photo results. Visual check passed by the controller at `SSIM_TARGET` 0.993; owner confirmation still pending. The results table below was measured with the previous fixed qualities (78/55).

## Results

Tuned = quality chosen by `QualityTuner`; fixed = `WEBP_FIXED` / `AVIF_FIXED`. "saved" is against the source file.

| File | Fmt | Tuned q | SSIM | Source B | Tuned B | Saved | Fixed q | Fixed SSIM | Fixed B | Saved |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| 2004-07-22-DSC_0007.jpg | webp | 90 | 0.9939 | 87348 | 65700 | 24.8% | 78 | 0.9832 | 40746 | 53.4% |
| 2004-07-22-DSC_0007.jpg | avif | 73 | 0.9931 | 87348 | 48649 | 44.3% | 55 | 0.9825 | 35030 | 59.9% |
| canola.jpg | webp | 86 | 0.9933 | 203156 | 70828 | 65.1% | 78 | 0.9872 | 53390 | 73.7% |
| canola.jpg | avif | 66 | 0.9934 | 203156 | 46889 | 76.9% | 55 | 0.9869 | 38619 | 81.0% |
| oval-or8.png | webp | 50 | 0.9976 | 25707 | 28226 | -9.8% | 78 | 0.9988 | 29930 | -16.4% |
| oval-or8.png | avif | 40 | 0.9992 | 25707 | 6671 | 74.0% | 55 | 0.9999 | 8762 | 65.9% |
| photo-large-33772.jpg | webp | 73 | 0.9931 | 176615 | 57018 | 67.7% | 78 | 0.9940 | 68188 | 61.4% |
| photo-large-33772.jpg | avif | 51 | 0.9932 | 176615 | 31389 | 82.2% | 55 | 0.9941 | 39586 | 77.6% |
| screenshot-ui.png | webp | 50 | 0.9981 | 98025 | 28528 | 70.9% | 78 | 0.9992 | 34998 | 64.3% |
| screenshot-ui.png | avif | 40 | 0.9991 | 98025 | 14097 | 85.6% | 55 | 0.9996 | 15602 | 84.1% |
| sugarloaf-mountain.jpg | webp | 90 | 0.9905 | 46269 | 4480 | 90.3% | 78 | 0.9832 | 2458 | 94.7% |
| sugarloaf-mountain.jpg | avif | 80 | 0.9919 | 46269 | 2928 | 93.7% | 55 | 0.9843 | 1515 | 96.7% |
| test8.png | webp | 50 | 0.9992 | 45231 | 22564 | 50.1% | 78 | 0.9994 | 26440 | 41.5% |
| test8.png | avif | 40 | 0.9989 | 45231 | 67921 | -50.2% | 55 | 0.9997 | 79401 | -75.5% |
| waffles.jpg | webp | 72 | 0.9930 | 68655 | 17282 | 74.8% | 78 | 0.9949 | 20554 | 70.1% |
| waffles.jpg | avif | 51 | 0.9932 | 68655 | 12488 | 81.8% | 55 | 0.9949 | 14874 | 78.3% |

PNG lossless WebP versus tuned lossy WebP:

| File | Lossless B | Tuned lossy B | Smaller |
| --- | --- | --- | --- |
| oval-or8.png | 14552 | 28226 | lossless |
| screenshot-ui.png | 19794 | 28528 | lossless |
| test8.png | 32066 | 22564 | lossy |

## Observations

- Every photo's WebP and AVIF is smaller than its JPEG, but savings shrink: 25% to 94% (DSC_0007 WebP only 24.8%, canola 65.1%, waffles 74.8%, large photo 67.7%, sugarloaf 90.3%).
- Photos now tune above the floors: WebP q72 to 90, AVIF q51 to 80. Sugarloaf WebP (q90) hits `WEBP_MAX` at SSIM 0.9905, and DSC_0007 WebP (q90) at 0.9939, so on the tiny/low-quality sources the ceiling decides the result.
- Tuned q over all 8 fixtures: WebP min 50, median 50, max 90; AVIF min 40, median 40, max 80. The graphics still sit on the floors.
- At 0.993 the tuned WebP/AVIF for DSC_0007 and sugarloaf is no smaller than the fixed-quality output (fixed WebP 78 saves more); the fixed constants (78/55) now give lower SSIM than the tuner's target on photos.
- Flat or palette PNGs can come out larger than the source as lossy WebP (oval-or8: -9.8%) or lossy AVIF (test8: -50.2%). Lossless WebP won for 2 of 3 PNGs. The conversion step (later task) should keep the smallest of source, lossy and lossless.
- The fixture set has no real 4000 px photo (largest real photo is 1920x1080).
- `screenshot-ui.png` is reproducible with `bin/make-screenshot-fixture.php <output.png>`.
