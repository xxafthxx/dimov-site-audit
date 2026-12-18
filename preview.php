<?php
// Serves the AI-generated homepage. The page is treated as untrusted: the CSP
// sandbox blocks all scripts and forms, so it cannot act on this domain.
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/delivery.php';

$audit = audit_by_token((string)($_GET['t'] ?? ''));
if (!$audit || !$audit['paid'] || $audit['redesign_status'] !== 'done') {
    http_response_code(404);
    exit('Not found');
}
lang((string)($audit['lang'] ?? '') ?: null);
$plan = audit_plan($audit);

// A page of a site with other finished pages opens in the website viewer, on this page, where the
// menu links and the page list switch between the pages. ?single=1 opens just this page as before.
if (empty($_GET['f']) && empty($_GET['single']) && !empty($audit['user_id'])) {
    require_once __DIR__ . '/lib/sitepack.php';
    $sid = site_attach($audit);
    $sitePages = $sid ? site_pack_pages($sid, false, true) : [];
    // This design's place in the site: its page, and which version of that page it is.
    $here = null;
    $hereV = 0;
    foreach ($sitePages as $sp) {
        foreach ($sp['versions'] as $vv) {
            if ($vv['id'] === 'a' . $audit['id']) {
                [$here, $hereV] = [$sp, $vv['v']];
            }
        }
    }
    if ($here && (count($sitePages) >= 2 || count($here['versions']) >= 2)) {
        $st = db()->prepare('SELECT * FROM site_scans WHERE id = ?');
        $st->execute([$sid]);
        $scan = $st->fetch();
        if ($scan) {
            redirect('/sitepreview.php?id=' . $sid . '&k=' . site_share_key($scan) . '&p=' . rawurlencode($here['key'])
                . ($hereV !== $here['def'] ? '&v=' . $hereV : ''));
        }
    }
}

// Redesign tier: the live page, inside our viewer, with the preview mark woven through it and saving made awkward.
// ?f=1 is the page itself; it only opens inside the viewer (a direct visit goes back to the viewer).
if ($plan === 'preview') {
    $t = rawurlencode($audit['token']);
    $host = (string)parse_url($audit['url'], PHP_URL_HOST);
    header('X-Robots-Tag: noindex');
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');

    if (!empty($_GET['f'])) {
        $dest = (string)($_SERVER['HTTP_SEC_FETCH_DEST'] ?? 'iframe');
        if ($dest !== 'iframe') {
            redirect('/preview.php?t=' . $t);
        }
        $nonce = base64_encode(random_bytes(16));
        header('Content-Type: text/html; charset=utf-8');
        // The page's own scripts stay blocked; only our small guard runs. No same-origin, so it cannot reach this site.
        header("Content-Security-Policy: sandbox allow-scripts; default-src 'none'; script-src 'nonce-{$nonce}'; img-src https: http: data:; "
            . "style-src 'unsafe-inline' https://fonts.googleapis.com; font-src https://fonts.gstatic.com data:; frame-ancestors 'self'");
        $guard = '<style>html,body{-webkit-user-select:none!important;user-select:none!important;-webkit-touch-callout:none!important}'
            . 'img{-webkit-user-drag:none!important;pointer-events:none}@media print{html{display:none!important}}</style>'
            . preview_watermark(true)
            . '<script nonce="' . $nonce . '">(function(){var s=function(e){e.preventDefault();return false;};'
            . '["contextmenu","copy","cut","dragstart","selectstart"].forEach(function(n){document.addEventListener(n,s,true);});'
            . 'document.addEventListener("keydown",function(e){var k=(e.key||"").toLowerCase();'
            . 'if((e.ctrlKey||e.metaKey)&&["s","u","p","c","a"].indexOf(k)>-1){e.preventDefault();}},true);'
            . 'document.addEventListener("click",function(e){var a=e.target.closest&&e.target.closest("a");if(a){e.preventDefault();}},true);})();</script>';
        $html = (string)$audit['redesign_html'];
        $out = preg_replace('~</body>~i', $guard . '</body>', $html, 1, $m);
        echo $m ? $out : $html . $guard;
        exit;
    }

    $frame = 'preview.php?t=' . h($t) . '&amp;f=1';
    header('Content-Type: text/html; charset=utf-8');
    ?><!doctype html>
<html lang="<?= h(lang()) ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h(t('preview.banner', $host)) ?></title>
<link rel="stylesheet" href="<?= h(cfg('base_url')) ?>/fonts/fonts.css?v=1">
<link rel="stylesheet" href="<?= h(cfg('base_url')) ?>/style.css?v=34"></head>
<body class="viewer">
  <div class="vbar">
    <span class="vhost"><?= h(t('preview.banner', $host)) ?></span>
    <div class="vtabs" role="tablist">
      <a href="#desktop" class="on" data-v="desktop"><?= h(t('viewer.desktop')) ?></a>
      <a href="#phone" data-v="phone"><?= h(t('viewer.phone')) ?></a>
    </div>
    <span class="vlinks">
      <a href="result.php?t=<?= h($t) ?>"><?= h(t('preview.report')) ?></a>
      <a class="btn" href="result.php?t=<?= h($t) ?>#upgrade"><?= h(t('viewer.upgrade', money(plan_price('upgrade')))) ?></a>
    </span>
  </div>
  <p class="vnote"><?= h(t('viewer.note_live')) ?></p>
  <figure class="vframe live" id="v-desktop">
    <div class="bar3"><i></i><i></i><i></i><span><?= h($host) ?></span></div>
    <iframe src="<?= $frame ?>" title="<?= h(t('preview.banner', $host)) ?>" loading="eager"></iframe>
  </figure>
  <figure class="vframe phone live" id="v-phone" hidden>
    <iframe data-src="<?= $frame ?>" title="<?= h(t('preview.banner', $host)) ?>"></iframe>
  </figure>
  <script>
    const tabs = document.querySelectorAll('.vtabs a');
    const show = (v) => {
      tabs.forEach(x => x.classList.toggle('on', x.dataset.v === v));
      document.getElementById('v-desktop').hidden = v !== 'desktop';
      const p = document.getElementById('v-phone');
      p.hidden = v !== 'phone';
      const f = p.querySelector('iframe');
      if (v === 'phone' && !f.src) f.src = f.dataset.src;
    };
    tabs.forEach(a => a.addEventListener('click', e => { e.preventDefault(); show(a.dataset.v); }));
    if (window.matchMedia('(max-width: 640px)').matches) show('phone');
    document.addEventListener('contextmenu', e => { if (e.target.closest('.vframe')) e.preventDefault(); });
  </script>
</body></html><?php
    exit;
}
header('Content-Type: text/html; charset=utf-8');
// allow-popups-to-escape-sandbox lets our own banner links (report, download) open as normal pages in a new tab.
header("Content-Security-Policy: sandbox allow-popups allow-popups-to-escape-sandbox; default-src 'none'; img-src https: http: data:; style-src 'unsafe-inline' https://fonts.googleapis.com; font-src https://fonts.gstatic.com data:");
header('X-Robots-Tag: noindex');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

$base = (string)cfg('base_url');
$t = rawurlencode($audit['token']);
$host = (string)parse_url($audit['url'], PHP_URL_HOST);
$link = fn(string $href, string $text, bool $strong = false): string =>
    '<a href="' . h($href) . '" target="_blank" rel="noopener" style="color:' . ($strong ? '#fff;background:#ff5a1f;padding:6px 12px;border-radius:8px;text-decoration:none;font-weight:700' : '#fff') . '">' . h($text) . '</a>';

$parts = [h(t('preview.banner', $host)), $link("{$base}/result.php?t={$t}", t('preview.report'))];
if ($plan === 'full') {
    $parts[] = $link("{$base}/download.php?t={$t}", t('rd.download'), true);
} else {
    $parts[] = $link("{$base}/result.php?t={$t}#upgrade", t('preview.upgrade'), true);
}
$banner = '<div style="position:relative;z-index:2147483647;background:#15171c;color:#fff;font:14px/1.4 system-ui,sans-serif;padding:10px 16px;'
    . 'display:flex;flex-wrap:wrap;gap:8px 16px;align-items:center;justify-content:center">' . implode('<span style="opacity:.4">&middot;</span>', $parts) . '</div>';

$html = (string)$audit['redesign_html'];
$out = preg_replace('/<body[^>]*>/i', '$0' . $banner, $html, 1, $n);
$out = $n ? $out : $banner . $html;
if ($plan !== 'full') {
    $out = preg_replace('~</body>~i', preview_watermark() . '</body>', $out, 1, $m);
    if (!$m) {
        $out .= preview_watermark();
    }
}
echo $out;
