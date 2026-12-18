<?php
// A small picture of the scanned page's first screen (from the scan's own screenshots), for the offer column
// on the report. Only for someone who has the report's private link.
require __DIR__ . '/lib/bootstrap.php';

$audit = audit_by_token((string)($_GET['t'] ?? ''));
$shots = $audit ? (json_decode((string)($audit['shots'] ?? ''), true) ?: []) : [];
$raw = isset($shots[0]['data']) ? base64_decode((string)$shots[0]['data']) : '';
if ($raw === '') {
    http_response_code(404);
    exit('Not found');
}
// 720 pixels wide, the top of the page only (as wide as it is 0.6 tall), re-saved small.
if (function_exists('imagecreatefromstring') && ($im = @imagecreatefromstring($raw))) {
    $w = imagesx($im);
    $h = min(imagesy($im), (int)round($w * 0.6));
    $out = imagecreatetruecolor(720, (int)round(720 * $h / $w));
    imagecopyresampled($out, $im, 0, 0, 0, 0, imagesx($out), imagesy($out), $w, $h);
    ob_start();
    imagejpeg($out, null, 80);
    $raw = (string)ob_get_clean();
}
header('Content-Type: image/jpeg');
header('Cache-Control: private, max-age=86400');
header('X-Robots-Tag: noindex');
header('X-Content-Type-Options: nosniff');
echo $raw;
