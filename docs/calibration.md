# Quality tuning calibration

Command: `docker compose run --rm test php bin/calibrate.php tests/fixtures/calibration /app/.calibration`
Fixtures: see `tests/fixtures/calibration/SOURCES.md`. Engines: Imagick for WebP, GD for AVIF (this image).

## Constants (`src/Conversion/Tuning.php`)

All values are **provisional, pending owner visual confirmation** (crops in `.calibration/crops/`, side by side at 100%). Revision 2: SSIM at 256 px luma was too lenient (full-size detail loss vanished when downscaled), so `LUMA_WIDTH` 256 -> 512, `WEBP_MIN` 40 -> 50, `AVIF_MIN` 30 -> 40. `SSIM_TARGET` kept at 0.985.

| Constant | Value | Status |
| --- | --- | --- |
| `SSIM_TARGET` | 0.985 | provisional, pending owner visual confirmation |
| `WEBP_MIN` / `WEBP_MAX` | 50 / 90 | provisional, pending owner visual confirmation |
| `AVIF_MIN` / `AVIF_MAX` | 40 / 80 | provisional, pending owner visual confirmation |
| `WEBP_FIXED` | 78 | provisional, pending owner visual confirmation |
| `AVIF_FIXED` | 55 | provisional, pending owner visual confirmation |
| `LUMA_WIDTH` | 512 | provisional, pending owner visual confirmation |
| `MAX_ENCODES`, `REFERENCE_WIDTH`, `SMALL_WIDTH`, `SMALL_BUMP` | 6, 1024, 300, 5 | unchanged |

## Results

Tuned = quality chosen by `QualityTuner`; fixed = `WEBP_FIXED` / `AVIF_FIXED`. "saved" is against the source file.

| File | Fmt | Tuned q | SSIM | Source B | Tuned B | Saved | Fixed q | Fixed SSIM | Fixed B | Saved |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| 2004-07-22-DSC_0007.jpg | webp | 80 | 0.9851 | 87348 | 43502 | 50.2% | 78 | 0.9832 | 40746 | 53.4% |
| 2004-07-22-DSC_0007.jpg | avif | 58 | 0.9856 | 87348 | 37940 | 56.6% | 55 | 0.9825 | 35030 | 59.9% |
| canola.jpg | webp | 76 | 0.9853 | 203156 | 49776 | 75.5% | 78 | 0.9872 | 53390 | 73.7% |
| canola.jpg | avif | 54 | 0.9857 | 203156 | 37735 | 81.4% | 55 | 0.9869 | 38619 | 81.0% |
| oval-or8.png | webp | 50 | 0.9976 | 25707 | 28226 | -9.8% | 78 | 0.9988 | 29930 | -16.4% |
| oval-or8.png | avif | 40 | 0.9992 | 25707 | 6671 | 74.0% | 55 | 0.9999 | 8762 | 65.9% |
| photo-large-33772.jpg | webp | 50 | 0.9906 | 176615 | 39606 | 77.6% | 78 | 0.9940 | 68188 | 61.4% |
| photo-large-33772.jpg | avif | 40 | 0.9893 | 176615 | 18005 | 89.8% | 55 | 0.9941 | 39586 | 77.6% |
| screenshot-ui.png | webp | 50 | 0.9981 | 98025 | 28528 | 70.9% | 78 | 0.9992 | 34998 | 64.3% |
| screenshot-ui.png | avif | 40 | 0.9991 | 98025 | 14097 | 85.6% | 55 | 0.9996 | 15602 | 84.1% |
| sugarloaf-mountain.jpg | webp | 81 | 0.9851 | 46269 | 2854 | 93.8% | 78 | 0.9832 | 2458 | 94.7% |
| sugarloaf-mountain.jpg | avif | 57 | 0.9854 | 46269 | 1590 | 96.6% | 55 | 0.9843 | 1515 | 96.7% |
| test8.png | webp | 50 | 0.9992 | 45231 | 22564 | 50.1% | 78 | 0.9994 | 26440 | 41.5% |
| test8.png | avif | 40 | 0.9989 | 45231 | 67921 | -50.2% | 55 | 0.9997 | 79401 | -75.5% |
| waffles.jpg | webp | 50 | 0.9889 | 68655 | 13092 | 80.9% | 78 | 0.9949 | 20554 | 70.1% |
| waffles.jpg | avif | 40 | 0.9864 | 68655 | 7811 | 88.6% | 55 | 0.9949 | 14874 | 78.3% |

PNG lossless WebP versus tuned lossy WebP:

| File | Lossless B | Tuned lossy B | Smaller |
| --- | --- | --- | --- |
| oval-or8.png | 14552 | 28226 | lossless |
| screenshot-ui.png | 19794 | 28528 | lossless |
| test8.png | 32066 | 22564 | lossy |

## Observations

- Every photo's WebP and AVIF is smaller than its JPEG (50% to 97% saved).
- Tuned quality over the 8 fixtures: WebP min 50, median 50, max 81; AVIF min 40, median 40, max 58. Waffles, the large photo and all graphics still sit on the floors with SSIM above target (waffles WebP 0.9889), so the floors decide their size.
- Flat or palette PNGs can come out larger than the source as lossy WebP (oval-or8: -9.8%) or lossy AVIF (test8: -50.2%). Lossless WebP won for 2 of 3 PNGs. The conversion step (later task) should keep the smallest of source, lossy and lossless.
- The fixture set has no real 4000 px photo (largest real photo is 1920x1080).
- `screenshot-ui.png` is reproducible with `bin/make-screenshot-fixture.php <output.png>`.
