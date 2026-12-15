<?php
/**
 * Generates the UI-like screenshot calibration fixture.
 *
 * Usage: php bin/make-screenshot-fixture.php <output.png>
 *
 * @package Image2WebP
 */

declare(strict_types=1);

$im = new Imagick(); $im->newImage(1280, 800, new ImagickPixel('#f0f2f5')); $im->setImageFormat('png');
$d = new ImagickDraw(); $d->setFont('DejaVu-Sans');
function rect($im,$x,$y,$w,$h,$fill,$stroke=null){$d=new ImagickDraw();$d->setFillColor($fill);if($stroke){$d->setStrokeColor($stroke);$d->setStrokeWidth(1);}else{$d->setStrokeOpacity(0);}$d->rectangle($x,$y,$x+$w,$y+$h);$im->drawImage($d);}
function txt($im,$x,$y,$s,$size,$col,$font='DejaVu-Sans'){$d=new ImagickDraw();$d->setFont($font);$d->setFontSize($size);$d->setFillColor($col);$d->setStrokeOpacity(0);$d->setTextAntialias(true);$im->annotateImage($d,$x,$y,0,$s);}
rect($im,0,0,1280,56,'#1d2327'); txt($im,20,36,'Dashboard  |  Media  |  Pages  |  Plugins  |  Settings',16,'#f0f0f1');
rect($im,0,56,220,744,'#2c3338');
foreach(['Dashboard','Posts','Media','Pages','Comments','Appearance','Plugins','Users','Tools','Settings'] as $i=>$s){txt($im,24,100+$i*44,$s,15,$i==2?'#ffffff':'#c3c4c7'); if($i==2) rect($im,0,80+$i*44,4,32,'#2271b1');}
$cols=['#2271b1','#00a32a','#dba617','#d63638'];
foreach($cols as $i=>$c){$x=250+$i*253; rect($im,$x,86,235,110,'#ffffff','#c3c4c7'); rect($im,$x,86,235,6,$c); txt($im,$x+16,130,['Images','Converted','Saved MB','Failed'][$i],14,'#50575e'); txt($im,$x+16,175,['1,284','1,201','312.4','3'][$i],34,$c,'DejaVu-Sans-Bold');}
rect($im,250,222,1010,520,'#ffffff','#c3c4c7');
txt($im,270,256,'Conversion queue',20,'#1d2327','DejaVu-Sans-Bold');
rect($im,250,272,1010,1,'#dcdcde');
for($r=0;$r<9;$r++){$y=300+$r*48; if($r%2) rect($im,251,$y-6,1008,48,'#f6f7f7'); txt($im,270,$y+24,"IMG_20{$r}4_holiday-photo-$r.jpg",14,'#2c3338'); txt($im,700,$y+24,[3,4,2,5,1,3,2,6,4][$r].'.'.$r.' MB',14,'#50575e'); txt($im,820,$y+24,'WebP 78 / AVIF 55',14,'#50575e'); rect($im,1100,$y+4,110,28,['#00a32a','#2271b1','#dba617'][$r%3]); txt($im,1112,$y+24,['Done','Queued','Working'][$r%3],13,'#ffffff'); rect($im,251,$y+42,1008,1,'#e5e5e5');}
$im->writeImage($argv[1]);
