# Calibration fixtures

Web image hosts are not reachable from the build environment, so the fixtures come from the
WordPress core test suite images shipped in `vendor/wp-phpunit/wp-phpunit/data/images/`
(WordPress core, GPL-2.0-or-later, the same licence as this plugin).

| File | Origin | Kind |
| --- | --- | --- |
| `canola.jpg` | `data/images/canola.jpg` (640x480) | photo |
| `waffles.jpg` | `data/images/waffles.jpg` (600x400) | photo |
| `sugarloaf-mountain.jpg` | `data/images/sugarloaf-mountain.jpg` (300x169) | photo |
| `2004-07-22-DSC_0007.jpg` | `data/images/2004-07-22-DSC_0007.jpg` (426x640) | photo |
| `photo-large-33772.jpg` | `data/images/33772.jpg` (1920x1080), the largest real photo available | large photo |
| `oval-or8.png` | `data/images/png-tests/oval-or8.png` (1920x1920, alpha) | flat graphic with transparency |
| `test8.png` | `data/images/png-tests/test8.png` (1405x816, alpha) | flat graphic with transparency |
| `screenshot-ui.png` | Generated with Imagick (1280x800, reproducible with `bin/make-screenshot-fixture.php`): admin-style UI with flat colour panels, text, thin lines and coloured badges. Original work, released under GPL-2.0-or-later. | screenshot |

Note: no real 4000 px photo exists in the core set (`test-image-large.jpg` is a 3000x2250
synthetic grayscale file), so the largest real photo, 1920x1080, is used without upscaling.
