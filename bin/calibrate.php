<?php
/**
 * Calibration run: tunes and encodes every fixture, prints a table and writes a visual report.
 *
 * Usage: php bin/calibrate.php <fixtures-dir> <out-dir>
 * Runs outside WordPress; only the plugin autoloader is loaded.
 *
 * @package Image2WebP
 */

declare(strict_types=1);

use Image2WebP\Conversion\QualityTuner;
use Image2WebP\Conversion\Ssim;
use Image2WebP\Conversion\Tuning;
use Image2WebP\Encoder\Capabilities;
use Image2WebP\Encoder\EncoderFactory;
use Image2WebP\Format;

require dirname( __DIR__ ) . '/src/autoload.php';

if ( $argc < 3 ) {
	fwrite( STDERR, "Usage: php bin/calibrate.php <fixtures-dir> <out-dir>\n" );
	exit( 1 );
}

$fixtures = rtrim( $argv[1], '/' );
$out      = rtrim( $argv[2], '/' );
foreach ( [ $out, $out . '/crops', $out . '/encoded' ] as $dir ) {
	if ( ! is_dir( $dir ) && ! mkdir( $dir, 0777, true ) ) {
		fwrite( STDERR, "Cannot create $dir\n" );
		exit( 1 );
	}
}

$caps    = Capabilities::detect();
$encoder = EncoderFactory::make( $caps );
$tuner   = new QualityTuner( $encoder, sys_get_temp_dir() );

/** Measures SSIM between source and an encoded file at the tuner's luma width. */
function i2w_ssim( $encoder, string $source, string $encoded ): float {
	[ $a, $w, $h ] = $encoder->luma( $source, Tuning::LUMA_WIDTH );
	[ $b ]         = $encoder->luma( $encoded, Tuning::LUMA_WIDTH );
	return Ssim::compare( $a, $b, $w, $h );
}

/** Picks a 400x300 (or smaller) window with the most edge energy. */
function i2w_detail_box( \GdImage $im, int $cw, int $ch ): array {
	$w    = imagesx( $im );
	$h    = imagesy( $im );
	$cw   = min( $cw, $w );
	$ch   = min( $ch, $h );
	$step = 4;
	$grid = [];
	for ( $y = 0; $y < $h - $step; $y += $step ) {
		for ( $x = 0; $x < $w - $step; $x += $step ) {
			$c0                              = imagecolorat( $im, $x, $y );
			$c1                              = imagecolorat( $im, $x + $step, $y );
			$c2                              = imagecolorat( $im, $x, $y + $step );
			$l0                              = ( ( $c0 >> 16 & 255 ) + ( $c0 >> 8 & 255 ) + ( $c0 & 255 ) );
			$l1                              = ( ( $c1 >> 16 & 255 ) + ( $c1 >> 8 & 255 ) + ( $c1 & 255 ) );
			$l2                              = ( ( $c2 >> 16 & 255 ) + ( $c2 >> 8 & 255 ) + ( $c2 & 255 ) );
			$grid[ intdiv( $y, $step ) ][ intdiv( $x, $step ) ] = abs( $l0 - $l1 ) + abs( $l0 - $l2 );
		}
	}
	$best  = -1;
	$bx    = 0;
	$by    = 0;
	$gw    = intdiv( $cw, $step );
	$gh    = intdiv( $ch, $step );
	$gstep = 10;
	for ( $gy = 0; $gy * $step + $ch <= $h; $gy += $gstep ) {
		for ( $gx = 0; $gx * $step + $cw <= $w; $gx += $gstep ) {
			$sum = 0;
			for ( $j = 0; $j < $gh; $j += 2 ) {
				for ( $i = 0; $i < $gw; $i += 2 ) {
					$sum += $grid[ $gy + $j ][ $gx + $i ] ?? 0;
				}
			}
			if ( $sum > $best ) {
				$best = $sum;
				$bx   = $gx * $step;
				$by   = $gy * $step;
			}
		}
	}
	return [ $bx, $by, $cw, $ch ];
}

/** Loads any image file into a GD truecolor image flattened onto a light grey backdrop. */
function i2w_load_flat( string $file ): \GdImage {
	$src = imagecreatefromstring( (string) file_get_contents( $file ) );
	if ( false === $src ) {
		throw new RuntimeException( "GD cannot decode $file" );
	}
	$w   = imagesx( $src );
	$h   = imagesy( $src );
	$dst = imagecreatetruecolor( $w, $h );
	imagefill( $dst, 0, 0, imagecolorallocate( $dst, 200, 200, 200 ) );
	imagealphablending( $dst, true );
	imagecopy( $dst, $src, 0, 0, 0, 0, $w, $h );
	return $dst;
}

/** Writes a labelled source-vs-output 100% crop PNG. */
function i2w_crop( string $source, string $encoded, string $label, string $dest ): void {
	$a   = i2w_load_flat( $source );
	$b   = i2w_load_flat( $encoded );
	$box = i2w_detail_box( $a, 400, 300 );
	[ $x, $y, $w, $h ] = $box;
	$pad    = 18;
	$canvas = imagecreatetruecolor( $w * 2 + 6, $h + $pad );
	$white  = imagecolorallocate( $canvas, 255, 255, 255 );
	$black  = imagecolorallocate( $canvas, 0, 0, 0 );
	imagefill( $canvas, 0, 0, $white );
	imagestring( $canvas, 3, 4, 2, 'SOURCE  ' . $label . "  @{$x},{$y}", $black );
	imagestring( $canvas, 3, $w + 10, 2, 'OUTPUT', $black );
	imagecopy( $canvas, $a, 0, $pad, $x, $y, $w, $h );
	imagecopy( $canvas, $b, $w + 6, $pad, $x, $y, $w, $h );
	imagepng( $canvas, $dest );
}

$files = array_merge( glob( $fixtures . '/*.jpg' ) ?: [], glob( $fixtures . '/*.jpeg' ) ?: [], glob( $fixtures . '/*.png' ) ?: [] );
sort( $files );

$rows  = [];
$html  = '';
$mime  = [
	'jpg'  => 'image/jpeg',
	'jpeg' => 'image/jpeg',
	'png'  => 'image/png',
];
$fmt_h = "%-26s %-5s %-4s %7s %8s %8s %7s | %-4s %8s %8s %7s\n";
printf( $fmt_h, 'file', 'fmt', 'q', 'SSIM', 'src B', 'out B', 'saved', 'fix', 'fixSSIM', 'fix B', 'saved' );

foreach ( $files as $file ) {
	$base  = basename( $file );
	$ext   = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );
	$size  = (int) filesize( $file );
	$is_png = 'png' === $ext;
	$html .= '<h2>' . htmlspecialchars( $base ) . '</h2><div class="row"><figure><img src="' . htmlspecialchars( '../' . $base ) . '"><figcaption>source ' . $size . ' B</figcaption></figure>';

	foreach ( Format::cases() as $format ) {
		if ( ! $caps->supports( $format ) ) {
			continue;
		}
		try {
			$q    = $tuner->tune( $file, $format );
			$dest = sprintf( '%s/encoded/%s.q%d.%s', $out, $base, $q, $format->extension() );
			$outb = $encoder->encode( $file, $dest, $format, $q );
			$ssim = i2w_ssim( $encoder, $file, $dest );

			$fq    = Format::Webp === $format ? Tuning::WEBP_FIXED : Tuning::AVIF_FIXED;
			$fdest = sprintf( '%s/encoded/%s.fixed%d.%s', $out, $base, $fq, $format->extension() );
			$fb    = $encoder->encode( $file, $fdest, $format, $fq );
			$fs    = i2w_ssim( $encoder, $file, $fdest );

			printf(
				$fmt_h,
				$base,
				$format->value,
				$q,
				number_format( $ssim, 4 ),
				$size,
				$outb,
				sprintf( '%.1f%%', 100 * ( 1 - $outb / $size ) ),
				$fq,
				number_format( $fs, 4 ),
				$fb,
				sprintf( '%.1f%%', 100 * ( 1 - $fb / $size ) )
			);

			$note = '';
			if ( $is_png && Format::Webp === $format ) {
				$ldest = sprintf( '%s/encoded/%s.lossless.webp', $out, $base );
				$lb    = $encoder->encode( $file, $ldest, $format, 100, true );
				$note  = sprintf( '  PNG lossless WebP: %d B vs tuned lossy %d B -> %s smaller', $lb, $outb, $lb < $outb ? 'LOSSLESS' : 'LOSSY' );
				echo $note . "\n";
			}

			$crop = sprintf( '%s/crops/%s.%s.png', $out, pathinfo( $base, PATHINFO_FILENAME ), $format->value );
			i2w_crop( $file, $dest, strtoupper( $format->value ) . ' q' . $q . ' SSIM ' . number_format( $ssim, 4 ), $crop );

			$html .= '<figure><img src="' . htmlspecialchars( 'encoded/' . basename( $dest ) ) . '"><figcaption>' . strtoupper( $format->value ) . ' q' . $q . ', SSIM ' . number_format( $ssim, 4 ) . ', ' . $outb . ' B' . htmlspecialchars( $note ) . '</figcaption></figure>';
			$rows[] = [ $base, $format->value, $q, $ssim, $size, $outb, $fq, $fs, $fb ];
		} catch ( \Throwable $e ) {
			fwrite( STDERR, "FAILED $base {$format->value}: " . $e->getMessage() . "\n" );
		}
	}
	$html .= '</div>';
}

file_put_contents(
	$out . '/compare.html',
	'<!doctype html><meta charset="utf-8"><title>Image2WebP calibration</title><style>.row{display:flex;gap:12px;align-items:flex-start;flex-wrap:wrap}figure{margin:0}img{display:block;max-width:none;background:#ccc}figcaption{font:12px monospace}</style><h1>Source vs output at 100%</h1>' . $html
);

// Summary per format.
foreach ( Format::cases() as $format ) {
	$sel = array_values( array_filter( $rows, static fn( $r ) => $r[1] === $format->value ) );
	if ( [] === $sel ) {
		continue;
	}
	$q = array_column( $sel, 2 );
	sort( $q );
	printf( "%s: tuned quality min %d, median %d, max %d over %d images\n", $format->value, min( $q ), $q[ intdiv( count( $q ), 2 ) ], max( $q ), count( $q ) );
}
echo "Report: $out/compare.html, crops in $out/crops/\n";
