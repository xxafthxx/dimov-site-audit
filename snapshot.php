<?php
// Another site's page, prepared for Google's full-page screenshot (the gallery's "before" picture), served only
// through a signed link that expires after 20 minutes (see snapshot_url()).
// Google takes full-page pictures by stretching the window to the page's whole height, which blows up anything
// sized to the screen ("100vh" heroes). Here the page's stylesheets are copied in with those sizes fixed to a
// normal 900px screen, so the picture shows the page as a visitor sees it. Images still load from the original site
// (<base>); fonts are copied in. The copy runs sandboxed: it cannot touch this site, its cookies or its visitors.
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/delivery.php';
// Pages with large stylesheets are processed with regular expressions; give them room.
ini_set('pcre.backtrack_limit', '20000000');

set_time_limit(60);
$u = (string)($_GET['u'] ?? '');
$e = (int)($_GET['e'] ?? 0);
$sig = (string)($_GET['s'] ?? '');
if (!preg_match('~^https?://~i', $u) || $e < time() || $e > time() + 1300 || !hash_equals(snapshot_sig($u, $e), $sig)) {
    http_response_code(404);
    exit('Not found');
}
try {
    $page = fetch_page($u, 2500000, 20);
} catch (Throwable $ex) {
    http_response_code(502);
    exit('Could not load the page');
}
if ($page['code'] >= 400) {
    http_response_code(502);
    exit('Could not load the page');
}
$base = (string)$page['url'];

// Web fonts (icon fonts such as Font Awesome included) are copied into the page. Browsers only load a font from
// another site when that site allows it, which most don't, so without this icons show as empty boxes or dots.
// One file per font (woff2 when offered), at most 800 KB each and 5 MB together.
// The fonts go in as short placeholders and are swapped in at the very end, so the page's other clean-ups
// never have to work through megabytes of font data.
$GLOBALS['snapFonts'] = [];
function snapshot_fonts(string $css): string
{
    static $cache = [], $total = 0;
    $out = preg_replace_callback('~@font-face\s*\{[^}]*\}~i', function ($f) use (&$cache, &$total) {
        $block = $f[0];
        if (!preg_match_all('~url\(\s*([\'"]?)(https?://[^\'")]+)\1\s*\)(?:\s*format\(\s*[\'"]?([\w-]+))?~i', $block, $mm, PREG_SET_ORDER)) {
            return $block;
        }
        $pick = $mm[0];
        foreach ($mm as $m) {
            if (strtolower($m[3] ?? '') === 'woff2' || preg_match('~\.woff2(?:[?#]|$)~i', $m[2])) {
                $pick = $m;
                break;
            }
        }
        $url = $pick[2];
        if (!array_key_exists($url, $cache)) {
            $cache[$url] = null;
            if ($total < 5000000) {
                try {
                    $r = fetch_page($url, 800000, 10);
                    $len = strlen((string)$r['body']);
                    if ($r['code'] < 400 && $len > 0 && $len <= 800000) {
                        $ext = strtolower(pathinfo((string)parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
                        $mime = ['woff2' => 'font/woff2', 'woff' => 'font/woff', 'ttf' => 'font/ttf', 'otf' => 'font/otf', 'eot' => 'application/vnd.ms-fontobject', 'svg' => 'image/svg+xml'][$ext] ?? 'font/woff2';
                        $key = '__snapfont_' . count($GLOBALS['snapFonts']) . '__';
                        $GLOBALS['snapFonts'][$key] = 'data:' . $mime . ';base64,' . base64_encode((string)$r['body']);
                        $cache[$url] = $key;
                        $total += $len;
                    }
                } catch (Throwable $ex) {
                }
            }
        }
        if ($cache[$url] === null) {
            return $block;
        }
        $fmt = !empty($pick[3]) ? ' format("' . $pick[3] . '")' : '';
        return (string)preg_replace('~\bsrc\s*:[^;}]*;?~i', 'src:url("' . $cache[$url] . '")' . $fmt . ';', $block);
    }, $css);
    return is_string($out) ? $out : $css;
}
$html = (string)$page['body'];

// CSS masks (icons drawn with mask-image) follow the same rule as fonts, so their images are copied in as well.
function snapshot_masks(string $css, string $base): string
{
    static $cache = [], $total = 0;
    $out = preg_replace_callback('~((?:-webkit-)?mask(?:-image)?\s*:[^;}]*?)url\(\s*([\'"]?)(?!data:|#|__snapfont_)([^\'")]+)\2\s*\)~i', function ($m) use ($base, &$cache, &$total) {
        $url = absolute_url(trim(html_entity_decode($m[3], ENT_QUOTES | ENT_HTML5, 'UTF-8')), $base);
        if (!array_key_exists($url, $cache)) {
            $cache[$url] = null;
            if ($total < 2000000 && preg_match('~^https?://~i', $url)) {
                try {
                    $r = fetch_page($url, 300000, 8);
                    $len = strlen((string)$r['body']);
                    $type = strtolower(trim(explode(';', (string)($r['headers']['content-type'] ?? ''))[0]));
                    if ($r['code'] < 400 && $len > 0 && $len <= 300000) {
                        if (!str_starts_with($type, 'image/')) {
                            $type = str_ends_with(strtolower((string)parse_url($url, PHP_URL_PATH)), '.svg') ? 'image/svg+xml' : 'image/png';
                        }
                        $key = '__snapfont_' . count($GLOBALS['snapFonts']) . '__';
                        $GLOBALS['snapFonts'][$key] = 'data:' . $type . ';base64,' . base64_encode((string)$r['body']);
                        $cache[$url] = $key;
                        $total += $len;
                    }
                } catch (Throwable $ex) {
                }
            }
        }
        return $cache[$url] === null ? $m[0] : $m[1] . 'url("' . $cache[$url] . '")';
    }, $css);
    return is_string($out) ? $out : $css;
}

// Stylesheets: copied in (up to 20, 1.5 MB each), with their url(...) made absolute and screen heights fixed.
$n = 0;
$html = (string)preg_replace_callback('~<link\b[^>]*>~i', function ($m) use ($base, &$n) {
    $tag = $m[0];
    if (!preg_match('~\brel\s*=\s*["\']?[^"\'>]*stylesheet~i', $tag) || !preg_match('~\bhref\s*=\s*(["\'])(.*?)\1~is', $tag, $hm) || $n >= 20) {
        return $tag;
    }
    $href = absolute_url(html_entity_decode($hm[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'), $base);
    try {
        $r = fetch_page($href, 1500000, 10);
    } catch (Throwable $ex) {
        return $tag;
    }
    if ($r['code'] >= 400 || $r['body'] === '') {
        return $tag;
    }
    $n++;
    $cssBase = (string)$r['url'];
    $css = (string)preg_replace_callback('~url\(\s*([\'"]?)(?!data:|https?:|//|#)([^\'")]+)\1\s*\)~i',
        fn($u) => 'url("' . absolute_url(trim($u[2]), $cssBase) . '")', (string)$r['body']);
    $css = (string)preg_replace_callback('~@import\s+([\'"])(?!https?:|//)([^\'"]+)\1~i',
        fn($u) => '@import "' . absolute_url($u[2], $cssBase) . '"', $css);
    $css = snapshot_masks(snapshot_fonts($css), $cssBase);
    $css = str_ireplace('</style', '<\/style', fix_vh_css($css));
    $media = preg_match('~\bmedia\s*=\s*(["\'])(.*?)\1~is', $tag, $mm) && !in_array(strtolower(trim($mm[2])), ['', 'all', 'screen'], true) ? trim($mm[2]) : '';
    return '<style>' . ($media !== '' ? '@media ' . $media . '{' . $css . '}' : $css) . '</style>';
}, $html);
$html = (string)preg_replace_callback('~(<style\b[^>]*>)(.*?)(</style>)~is', fn($m) => $m[1] . snapshot_masks($m[2], $base) . $m[3], $html);
$html = fix_vh_html($html);
// No automatic redirects either.
$html = (string)preg_replace('~<meta\b[^>]*http-equiv\s*=\s*["\']?refresh[^>]*>~i', '', $html);
// Images that a script would have loaded (data-src, data-lazy-src, …) get their real address now.
$html = (string)preg_replace_callback('~<img\b[^>]*>~i', function ($m) {
    $tag = $m[0];
    if (preg_match('~\sdata-(?:lazy-)?src\s*=\s*(["\'])(.*?)\1~is', $tag, $d) && !preg_match('~\ssrc\s*=\s*(["\'])(?!data:)~i', $tag)) {
        $tag = (string)preg_replace('~\ssrc\s*=\s*(["\']).*?\1~is', '', $tag);
        $tag = substr($tag, 0, -1) . ' src="' . $d[2] . '">';
    }
    if (preg_match('~\sdata-(?:lazy-)?srcset\s*=\s*(["\'])(.*?)\1~is', $tag, $d) && !preg_match('~\ssrcset\s*=~i', $tag)) {
        $tag = substr($tag, 0, -1) . ' srcset="' . $d[2] . '">';
    }
    return $tag;
}, $html);
// The page in its finished state: animations at their end, elements that scripts would have revealed visible.
// Placed last in <head>, so it wins over the page's own rules of the same strength.
$html = preg_match('~</head>~i', $html)
    ? (string)preg_replace('~</head>~i', '<style>' . reveal_css() . '</style>$0', $html, 1)
    : '<style>' . reveal_css() . '</style>' . $html;
// Lazy images load at once, so the whole page is in the picture; cookie notices are hidden.
$html = (string)preg_replace('~\sloading\s*=\s*(["\']?)lazy\1~i', ' loading="eager"', $html);
$extra = '<base href="' . h($base) . '"><style>'
    . implode(',', array_map(fn($w) => ':is(div,section,aside,dialog,form)[id*="' . $w . '" i],:is(div,section,aside,dialog,form)[class*="' . $w . '" i]', ['cookie', 'consent', 'gdpr']))
    . '{display:none!important}</style>';
$html = preg_match('~<head\b[^>]*>~i', $html) ? (string)preg_replace('~<head\b[^>]*>~i', '$0' . $extra, $html, 1) : $extra . $html;
// An existing <base> later in the page would win over ours; take it out. Done with offsets rather than one
// regex across the whole page: with large inlined stylesheets that regex ran out of backtracking and emptied the page.
if (preg_match_all('~<base\b[^>]*>~i', $html, $bm, PREG_OFFSET_CAPTURE) && count($bm[0]) > 1) {
    foreach (array_reverse(array_slice($bm[0], 1)) as [$tag, $at]) {
        $html = substr_replace($html, '', $at, strlen($tag));
    }
}

if (trim($html) === '') {
    http_response_code(502);
    exit('Could not prepare the page.');
}
$html = strtr($html, $GLOBALS['snapFonts']);

header('Content-Type: text/html; charset=utf-8');
// Sandboxed with no access to this site (no allow-same-origin). The page's own scripts are blocked: a script
// that sends the browser to another address (a redirect, a router, a consent tool) would otherwise replace the
// copy with the original site's "Not Found" page. "allow-scripts" stays only because Google's screenshot tool
// needs to run its own measuring code in the page.
header("Content-Security-Policy: sandbox allow-scripts; script-src 'none'; frame-ancestors 'none'");
header('X-Robots-Tag: noindex');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
echo $html;
