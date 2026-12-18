<?php
// The redesign (watermarked, or clean for the gallery's pictures), served only to Google's screenshot service through a signed
// link that expires after 20 minutes (see render_url()). Customers never see this address.
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/delivery.php';

$token = (string)($_GET['t'] ?? '');
$e = (int)($_GET['e'] ?? 0);
$sig = (string)($_GET['s'] ?? '');
$clean = ($_GET['c'] ?? '') === '1'; // the gallery's pictures: no preview mark
$audit = audit_by_token($token);
if (!$audit || $e < time() || $e > time() + 1300 || !hash_equals(render_sig($token, $e, $clean), $sig) || empty($audit['redesign_html'])) {
    http_response_code(404);
    exit('Not found');
}
lang((string)($audit['lang'] ?? '') ?: null);
header('Content-Type: text/html; charset=utf-8');
// "allow-scripts" is needed by Google's screenshot service: Lighthouse runs its own measuring code in the page,
// and in a sandbox with scripts switched off that code never finishes (PROTOCOL_TIMEOUT). The page's own scripts
// stay blocked by script-src 'none', and the page still has no access to our site (no allow-same-origin).
header("Content-Security-Policy: sandbox allow-scripts; default-src 'none'; script-src 'none'; img-src https: http: data:; style-src 'unsafe-inline' https://fonts.googleapis.com; font-src https://fonts.gstatic.com data:");
header('X-Robots-Tag: noindex');
header('Cache-Control: no-store');
$html = (string)$audit['redesign_html'];
// Google takes full-page screenshots by stretching the window to the whole page's height, which makes anything
// sized in viewport units ("min-height:100vh" heroes) thousands of pixels tall. Only for these screenshots,
// viewport heights are fixed to a normal screen (about 900px tall) so the page looks as a visitor sees it.
$fixVh = fn(string $css): string => (string)preg_replace_callback('~(?<![\w.-])(\d+(?:\.\d+)?)(?:d|s|l)?vh\b~', fn($m) => round((float)$m[1] * 9, 1) . 'px', $css);
$html = (string)preg_replace_callback('~(<style\b[^>]*>)(.*?)(</style>)|(\sstyle\s*=\s*")([^"]*)(")~is',
    fn($m) => isset($m[4]) && $m[4] !== '' ? $m[4] . $fixVh($m[5]) . $m[6] : $m[1] . $fixVh($m[2]) . $m[3], $html);
// Cookie notices cover the page in a screenshot: hidden here (only in these pictures, not in the real page).
$hideBanners = '<style>:is(div,section,aside,dialog,form,footer,nav)[id*="cookie" i],:is(div,section,aside,dialog,form,footer,nav)[class*="cookie" i],:is(div,section,aside,dialog,form,footer,nav)[id*="consent" i],:is(div,section,aside,dialog,form,footer,nav)[class*="consent" i],:is(div,section,aside,dialog,form,footer,nav)[id*="gdpr" i],:is(div,section,aside,dialog,form,footer,nav)[class*="gdpr" i]{display:none!important}</style>';
$html = preg_replace('~</head>~i', $hideBanners . '</head>', $html, 1, $hb);
if (!$hb) {
    $html = $hideBanners . $html;
}
if ($clean) {
    echo $html;
    exit;
}
$out = preg_replace('~</body>~i', preview_watermark() . '</body>', $html, 1, $n);
echo $n ? $out : $html . preview_watermark();
