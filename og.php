<?php
// The picture shown when a shared score link is posted on Facebook, LinkedIn or Viber: 1200 x 630 PNG.
require __DIR__ . '/lib/bootstrap.php';
ensure_schema();

$a = audit_by_share((string)($_GET['c'] ?? ''));
if (!$a || !function_exists('imagecreatetruecolor') || !function_exists('imagettftext')) {
    http_response_code(404);
    exit;
}
lang((string)($a['lang'] ?? '') ?: null);
$page = preg_replace('~^https?://(www\.)?~i', '', rtrim((string)$a['url'], '/'));
if (mb_strlen($page) > 34) {
    $page = mb_substr($page, 0, 33) . '…';
}
$ds = design_score($a);
$tech = (int)$a['overall'];

$W = 1200;
$H = 630;
$im = imagecreatetruecolor($W, $H);
imagealphablending($im, true);
imageantialias($im, true);
$col = fn(string $hex) => imagecolorallocate($im, hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2)));
$bg = $col('15171c');
$white = $col('ffffff');
$muted = $col('9ea3ae');
$track = $col('2c3039');
$accent = $col('ff5a1f');
$grade = fn(int $s, int $good, int $mid) => $s >= $good ? $col('1a8f5b') : ($s >= $mid ? $col('c98200') : $col('d5393b'));
imagefilledrectangle($im, 0, 0, $W, $H, $bg);
$bold = __DIR__ . '/fonts/Manrope-800.ttf';
$reg = __DIR__ . '/fonts/Manrope-500.ttf';

// Brand mark + name, top left.
imagesetthickness($im, 7);
imagearc($im, 92, 92, 44, 44, 0, 360, $track);
imagearc($im, 92, 92, 44, 44, 270, 30, $accent);
imagesetthickness($im, 1);
imagettftext($im, 26, 0, 130, 102, $white, $bold, (string)cfg('site_name'));

// The page and the label.
imagettftext($im, 22, 0, 72, 200, $muted, $reg, t('og.label'));
imagettftext($im, 54, 0, 72, 280, $white, $bold, $page);

// Score rings.
$ring = function (int $cx, int $score, $color, string $caption) use ($im, $track, $white, $muted, $bold, $reg) {
    $cy = 430;
    $r = 150;
    imagefilledellipse($im, $cx, $cy, $r, $r, $track);
    imagefilledarc($im, $cx, $cy, $r, $r, -90, -90 + (int)round(360 * max(1, $score) / 100), $color, IMG_ARC_PIE);
    imagefilledellipse($im, $cx, $cy, $r - 30, $r - 30, imagecolorallocate($im, 0x15, 0x17, 0x1c));
    $box = imagettfbbox(40, 0, $bold, (string)$score);
    imagettftext($im, 40, 0, $cx - (int)(($box[2] - $box[0]) / 2), $cy + 20, $white, $bold, (string)$score);
    imagettftext($im, 22, 0, $cx + 100, $cy + 8, $muted, $reg, $caption);
};
$x = 150;
if ($ds !== null) {
    $ring($x, $ds, $grade($ds, 75, 50), t('res.design_score'));
    $x += 470;
}
$ring($x, $tech, $grade($tech, 90, 50), t('res.tech_score'));

// Call to action, bottom right.
$cta = t('og.cta');
$box = imagettfbbox(22, 0, $bold, $cta);
imagettftext($im, 22, 0, $W - 72 - ($box[2] - $box[0]), 590, $accent, $bold, $cta);

header('Content-Type: image/png');
header('Cache-Control: public, max-age=86400');
header('X-Content-Type-Options: nosniff');
imagepng($im);
