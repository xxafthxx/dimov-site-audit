<?php
// One page of a whole-site preview, inside sitepreview.php's frame. Opened by the site's private
// preview key. Links to other redesigned pages of the order open their new versions here; links to
// pages that were not redesigned open the original site in a new tab.
// The page was written by an AI, so it runs sandboxed: its own scripts and forms are blocked, and
// only our one-line script (with this response's nonce) runs, to tell the viewer which page is shown.
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/site.php';
require __DIR__ . '/lib/sitepack.php';
require __DIR__ . '/lib/delivery.php';

// Opened by the private preview key (?id=…&k=…), or as a public gallery example (?g=slug).
$g = (string)($_GET['g'] ?? '');
if ($g !== '') {
    $scan = site_by_gallery($g);
    $id = $scan ? (int)$scan['id'] : 0;
    $pages = $scan ? site_pack_pages($id, true) : [];
    $q = 'g=' . rawurlencode($g);
} else {
    $id = (int)($_GET['id'] ?? 0);
    $k = (string)($_GET['k'] ?? '');
    $scan = site_by_share($id, $k);
    // The owner's private view: the live-preview tier's pages too, shown protected (see below).
    $pages = $scan ? site_pack_pages($id, false, true) : [];
    $q = 'id=' . $id . '&k=' . $k;
}
$want = (string)($_GET['p'] ?? '');
$page = null;
foreach ($pages as $p) {
    if ($p['key'] === $want) {
        $page = $p;
    }
}
$page ??= ($want === '' && $pages) ? $pages[0] : null;
if (!$page) {
    http_response_code(404);
    exit('Not found');
}
$link = fn(string $key): string => 'sitepage.php?' . $q . '&p=' . rawurlencode($key);
// Which version of the page (?v=2); the newest by default.
$ver = site_page_version($page, (int)($_GET['v'] ?? 0));
// A live-preview-tier page only opens inside the viewer, never on its own in a tab.
if ($ver['locked'] && (string)($_SERVER['HTTP_SEC_FETCH_DEST'] ?? 'iframe') !== 'iframe') {
    redirect('/sitepreview.php?' . $q . '&p=' . rawurlencode($page['key']) . '&v=' . $ver['v']);
}
$html = site_rewrite_links($ver['html'], (string)$ver['audit']['url'], $pages, $link, true);
$nonce = base64_encode(random_bytes(12));
$script = '<script nonce="' . $nonce . '">try{parent!==window&&parent.postMessage({sa:"page",key:'
    . json_encode($page['key']) . ',v:' . (int)$ver['v'] . '},"*")}catch(e){}</script>';
if ($ver['locked']) {
    // Same protection as the single live preview: the preview mark across the page, no selecting, copying,
    // saving or printing. Links to other pages of the site still work; every other link is switched off.
    $script .= '<style>html,body{-webkit-user-select:none!important;user-select:none!important;-webkit-touch-callout:none!important}'
        . 'img{-webkit-user-drag:none!important;pointer-events:none}@media print{html{display:none!important}}</style>'
        . preview_watermark(true)
        . '<script nonce="' . $nonce . '">(function(){var s=function(e){e.preventDefault();return false;};'
        . '["contextmenu","copy","cut","dragstart","selectstart"].forEach(function(n){document.addEventListener(n,s,true);});'
        . 'document.addEventListener("keydown",function(e){var k=(e.key||"").toLowerCase();'
        . 'if((e.ctrlKey||e.metaKey)&&["s","u","p","c","a"].indexOf(k)>-1){e.preventDefault();}},true);'
        . 'document.addEventListener("click",function(e){var a=e.target.closest&&e.target.closest("a");'
        . 'if(a&&(a.getAttribute("href")||"").indexOf("sitepage.php")!==0){e.preventDefault();}},true);})();</script>';
}
$html = preg_replace('~</body>~i', $script . '</body>', $html, 1, $n);
if (!$n) {
    $html .= $script;
}
header('Content-Type: text/html; charset=utf-8');
header("Content-Security-Policy: sandbox allow-scripts allow-popups allow-popups-to-escape-sandbox; default-src 'none'; script-src 'nonce-{$nonce}'; "
    . "img-src https: http: data:; style-src 'unsafe-inline' https://fonts.googleapis.com; font-src https://fonts.gstatic.com data:; "
    . "base-uri 'none'; form-action 'none'; frame-ancestors 'self'");
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header('Cache-Control: private, no-store');
echo $html;
