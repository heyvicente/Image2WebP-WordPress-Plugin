# Quality tuning calibration

Command: `docker compose run --rm test php bin/calibrate.php tests/fixtures/calibration /app/.calibration`
Fixtures: see `tests/fixtures/calibration/SOURCES.md`. Engines: Imagick for WebP, GD for AVIF (this image).

## Constants (`src/Conversion/Tuning.php`)

All values are **provisional, pending owner visual confirmation** (crops in `.calibration/crops/`, side by side at 100%). No value was changed in this pass.

| Constant | Value | Status |
| --- | --- | --- |
| `SSIM_TARGET` | 0.985 | provisional, pending owner visual confirmation |
| `WEBP_MIN` / `WEBP_MAX` | 40 / 90 | provisional, pending owner visual confirmation |
| `AVIF_MIN` / `AVIF_MAX` | 30 / 80 | provisional, pending owner visual confirmation |
| `WEBP_FIXED` | 78 | provisional, pending owner visual confirmation |
| `AVIF_FIXED` | 55 | provisional, pending owner visual confirmation |
| `MAX_ENCODES`, `LUMA_WIDTH`, `REFERENCE_WIDTH`, `SMALL_WIDTH`, `SMALL_BUMP` | 6, 256, 1024, 300, 5 | unchanged |

## Results

Tuned = quality chosen by `QualityTuner`; fixed = `WEBP_FIXED` / `AVIF_FIXED`. "saved" is against the source file.

| File | Fmt | Tuned q | SSIM | Source B | Tuned B | Saved | Fixed q | Fixed SSIM | Fixed B | Saved |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| 2004-07-22-DSC_0007.jpg | webp | 49 | 0.9855 | 87348 | 27664 | 68.3% | 78 | 0.9929 | 40746 | 53.4% |
| 2004-07-22-DSC_0007.jpg | avif | 46 | 0.9853 | 87348 | 26407 | 69.8% | 55 | 0.9914 | 35030 | 59.9% |
| canola.jpg | webp | 48 | 0.9850 | 203156 | 34970 | 82.8% | 78 | 0.9934 | 53390 | 73.7% |
| canola.jpg | avif | 46 | 0.9866 | 203156 | 30940 | 84.8% | 55 | 0.9921 | 38619 | 81.0% |
| oval-or8.png | webp | 40 | 0.9959 | 25707 | 27424 | -6.7% | 78 | 0.9985 | 29930 | -16.4% |
| oval-or8.png | avif | 30 | 0.9994 | 25707 | 4850 | 81.1% | 55 | 1.0000 | 8762 | 65.9% |
| photo-large-33772.jpg | webp | 40 | 0.9953 | 176615 | 33594 | 81.0% | 78 | 0.9971 | 68188 | 61.4% |
| photo-large-33772.jpg | avif | 30 | 0.9924 | 176615 | 10972 | 93.8% | 55 | 0.9970 | 39586 | 77.6% |
| screenshot-ui.png | webp | 40 | 0.9989 | 98025 | 26624 | 72.8% | 78 | 0.9995 | 34998 | 64.3% |
| screenshot-ui.png | avif | 30 | 0.9984 | 98025 | 12223 | 87.5% | 55 | 0.9996 | 15602 | 84.1% |
| sugarloaf-mountain.jpg | webp | 71 | 0.9853 | 46269 | 2124 | 95.4% | 78 | 0.9880 | 2458 | 94.7% |
| sugarloaf-mountain.jpg | avif | 49 | 0.9857 | 46269 | 1235 | 97.3% | 55 | 0.9886 | 1515 | 96.7% |
| test8.png | webp | 40 | 0.9989 | 45231 | 22086 | 51.2% | 78 | 0.9992 | 26440 | 41.5% |
| test8.png | avif | 30 | 0.9964 | 45231 | 62689 | -38.6% | 55 | 0.9996 | 79401 | -75.5% |
| waffles.jpg | webp | 40 | 0.9971 | 68655 | 11000 | 84.0% | 78 | 0.9991 | 20554 | 70.1% |
| waffles.jpg | avif | 30 | 0.9947 | 68655 | 5096 | 92.6% | 55 | 0.9992 | 14874 | 78.3% |

PNG lossless WebP versus tuned lossy WebP:

| File | Lossless B | Tuned lossy B | Smaller |
| --- | --- | --- | --- |
| oval-or8.png | 14552 | 27424 | lossless |
| screenshot-ui.png | 19794 | 26624 | lossless |
| test8.png | 32066 | 22086 | lossy |

## Observations

- Every photo's WebP and AVIF is smaller than its JPEG (53% to 97% saved).
- Tuned quality over the 8 fixtures: WebP min 40, median 40, max 71; AVIF min 30, median 30, max 49. Many images (waffles, large photo, all graphics) sit on the range floor with SSIM well above the target, so the floors, not the target, decide their size. Lowering `WEBP_MIN` / `AVIF_MIN` would save more on those, at the cost of range safety.
- Flat or palette PNGs can come out larger than the source as lossy WebP (oval-or8: -6.7%) or lossy AVIF (test8: -38.6%). Lossless WebP won for 2 of 3 PNGs. The conversion step (later task) should compare against the source size and the lossless result, and keep the smallest.
- The fixture set has no real 4000 px photo (largest real photo is 1920x1080), so large-image behaviour is only partly covered.
