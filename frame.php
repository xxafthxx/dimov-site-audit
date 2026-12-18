<?php
// A page of a fixed height that shows another page in a frame, for Google's screenshot service only.
// Google takes its full-page pictures by stretching the browser window to the whole page's height, which
// blows up anything sized to the screen ("100vh" heroes: huge, blurred photos and empty space). Inside a
// frame, the screen height is the frame's height, so the page inside looks exactly as a visitor sees it,
// and Google still waits for everything in the frame to load before taking the picture.
// The link is signed and expires after 20 minutes (see frame_url()).
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/delivery.php';

$u = (string)($_GET['u'] ?? '');
$hgt = (int)($_GET['h'] ?? 0);
$e = (int)($_GET['e'] ?? 0);
$sig = (string)($_GET['s'] ?? '');
if (!preg_match('~^https?://~i', $u) || $hgt < 300 || $hgt > 3000 || $e < time() || $e > time() + 1300
    || !hash_equals(frame_sig($u, $hgt, $e), $sig)) {
    http_response_code(404);
    exit('Not found');
}
$wait = max(0, min(6, (int)($_GET['w'] ?? 0)));
if (isset($_GET['img'])) {
    // The small picture at the bottom of the frame page: it arrives only after $wait seconds, and a page counts
    // as loaded only once its pictures are in, so Google waits that long before its screenshot. By then the page in
    // the frame has loaded and its opening animations (fade-ins, sliding headlines) have finished.
    // At most 4 of these waits at a time, so a rush of scans cannot tie up the hosting's processes; past that
    // the picture comes back at once (the screenshot is then simply taken a little sooner).
    @set_time_limit(20);
    $slot = null;
    for ($i = 0; $i < 4 && $slot === null; $i++) {
        $f = @fopen(sys_get_temp_dir() . '/siteaudit-frame-wait-' . $i . '.lock', 'c');
        if ($f && flock($f, LOCK_EX | LOCK_NB)) {
            $slot = $f;
        } elseif ($f) {
            fclose($f);
        }
    }
    if ($wait > 0 && $slot !== null) {
        sleep($wait);
    }
    header('Content-Type: image/gif');
    header('Cache-Control: no-store');
    exit(base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'));
}
header('Content-Type: text/html; charset=utf-8');
header("Content-Security-Policy: default-src 'none'; frame-src https: http:; img-src 'self'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'");
header('X-Robots-Tag: noindex');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
// The frame may not move this page elsewhere (no allow-top-navigation), so a "frame buster" script cannot break the picture.
?><!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<style>html,body{margin:0;padding:0;height:<?= $hgt ?>px;overflow:hidden;background:#fff}iframe{display:block;width:100%;height:<?= $hgt ?>px;border:0}</style></head>
<body><p style="position:absolute;left:0;top:0;margin:0;font:8px sans-serif;color:#fff">.</p><?php /* a dot under the frame: Google needs this page itself to paint something, or it stops with NO_FCP */ ?>
<iframe style="position:relative" src="<?= h($u) ?>" sandbox="allow-scripts allow-same-origin allow-forms" scrolling="no" title="page"></iframe>
<?php if ($wait > 0): ?><img src="<?= h('frame.php?' . http_build_query(['u' => $u, 'h' => $hgt, 'e' => $e, 's' => $sig, 'w' => $wait, 'img' => 1])) ?>" alt="" width="1" height="1" style="position:absolute;left:0;top:0"><?php endif; ?></body></html>
