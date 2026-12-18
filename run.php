<?php
// Called by the result page in the background: runs the audit for one token.
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/review.php';

ignore_user_abort(true);
set_time_limit(300);
header('Content-Type: application/json');

$audit = audit_by_token((string)($_GET['t'] ?? ''));
if (!$audit) {
    http_response_code(404);
    exit('{"ok":false}');
}
ensure_schema();
$auditLang = lang((string)($audit['lang'] ?? '') ?: null);
db()->prepare('UPDATE audits SET seen_at = NOW() WHERE id = ?')->execute([$audit['id']]);
// Wait in line while the maximum number of scans is already running (the page asks again shortly).
if ($audit['status'] === 'new' && ($ahead = scan_queue_ahead($audit)) > 0) {
    exit('{"ok":true,"queued":' . $ahead . '}');
}
// Claim the job so a double request cannot run it twice.
$claim = db()->prepare("UPDATE audits SET status = 'running', started_at = NOW() WHERE id = ? AND status = 'new'");
$claim->execute([$audit['id']]);
if ($claim->rowCount() === 0) {
    exit('{"ok":true}');
}

try {
    $page = fetch_page($audit['url']);
    if ($page['code'] >= 400) {
        throw new RuntimeException("The site answered with error {$page['code']}.");
    }
    $issues = run_checks($page);
    $extract = extract_content($page);

    // Google PageSpeed for phone and desktop at once: scores, plus screenshots of both.
    // A third run photographs the page through frame.php, exactly one screen tall, for a true picture of the
    // first screen (Google's own full-page picture stretches "100vh" heroes). Skipped if the site refuses frames.
    require_once __DIR__ . '/lib/delivery.php';
    $xfo = strtolower((string)($page['headers']['x-frame-options'] ?? ''));
    $csp = strtolower((string)($page['headers']['content-security-policy'] ?? ''));
    $frameOk = ($xfo === '' || $xfo === 'allowall') && !preg_match('/frame-ancestors\s+[^;*]*(;|$)/', $csp);
    $useApi = (bool)cfg('screenshotone_key');
    // The pictures for the design review are taken only once the page has settled: the frame pages keep Google
    // waiting a few seconds after the page has loaded, so opening animations are finished (desktop and phone).
    // A fourth run photographs our copy of the page (snapshot.php) with every animation at its end and the
    // "reveal on scroll" sections shown, for the part below the first screen, which Google's own picture often
    // catches half faded in or empty. The copy runs without the page's scripts, so it is used only for pages whose
    // text is in the page itself, and only when the picture is not blank.
    $bodyText = trim(preg_replace('~\s+~u', ' ', strip_tags((string)preg_replace('~<(script|style|noscript|svg)\b.*?</\1>~is', ' ', (string)$page['body']))) ?? '');
    $more = [];
    if (!$useApi) {
        if ($frameOk) {
            $more['frame'] = [frame_url($page['url'], 860, 5), 'desktop'];
            $more['mframe'] = [frame_url($page['url'], 740, 5), 'mobile'];
        }
        if (mb_strlen($bodyText) >= 500) {
            $more['snap'] = [snapshot_url($page['url']), 'desktop'];
        }
    }
    $lh = psi_fetch($page['url'], ['mobile', 'desktop'], $auditLang, true, $more);
    $psi = $lh['mobile'] ? parse_psi($lh['mobile']) : null;
    $scores = $psi['scores'] ?? [];
    if ($psi) {
        $issues = array_merge($psi['issues'], $issues);
    }
    // Our own checks as a 0-100 score: 18 checks in total.
    $own = count(array_filter($issues, fn($i) => $i['source'] === 'check'));
    $scores['Setup & security'] = max(0, (int)round(100 - $own * (100 / 18)));
    $overall = (int)round(array_sum($scores) / count($scores));

    // The design studio review, from the screenshots. Set 'design_review' => false in config.php to turn it off.
    $desktopShots = lh_screenshots($lh['desktop'] ?? null, 2, 1.15);
    $snapShots = isset($lh['snap']) ? lh_screenshots($lh['snap'], 2, 1.15) : [];
    if (count($snapShots) === 2 && function_exists('imagecreatefromstring')
        && ($im = @imagecreatefromstring((string)base64_decode($snapShots[1]['data']))) && !img_is_blank($im)) {
        // The settled copy's second part replaces Google's own (the first part comes from the frame, below).
        $desktopShots = [$desktopShots[0] ?? $snapShots[0], $snapShots[1]];
    }
    // Google's picture through the frame is at least 940px tall; the page in the frame is the top 860px.
    $firstScreen = $useApi ? (shot_api($page['url'], 1440, 900)[0] ?? null) : lh_frame_jpeg($lh['frame'] ?? null, 860);
    if ($firstScreen !== null) {
        // The true first screen, then the second part of the full page.
        $desktopShots = array_merge([['media_type' => 'image/jpeg', 'data' => base64_encode($firstScreen)]], array_slice($desktopShots, 1, 1));
    }
    // The phone's first screen as a phone shows it: through the frame once it has settled, otherwise Google's
    // normal-size picture (not the stretched full page).
    $mobileFold = (string)($lh['mobile']['audits']['final-screenshot']['details']['data'] ?? '');
    $phoneShot = $useApi ? (shot_api($page['url'], 390, 844, true)[0] ?? null) : lh_frame_jpeg($lh['mframe'] ?? null, 740);
    $mobileShots = $phoneShot ? [['media_type' => 'image/jpeg', 'data' => base64_encode($phoneShot)]] : (preg_match('~^data:(image/[a-z+]+);base64,(.+)$~s', $mobileFold, $mm)
        ? [['media_type' => $mm[1], 'data' => $mm[2]]] : lh_screenshots($lh['mobile'] ?? null, 1, 2.0));
    $design = cfg('design_review') === false ? null : design_review($extract, $desktopShots, $mobileShots, lang_name());

    db()->prepare("UPDATE audits SET status = 'done', url = ?, overall = ?, scores = ?, issues = ?, extract = ?, design = ?, shots = ? WHERE id = ?")
        ->execute([
            substr($page['url'], 0, 500),
            $overall,
            json_encode($scores),
            json_encode($issues, JSON_INVALID_UTF8_SUBSTITUTE),
            json_encode($extract, JSON_INVALID_UTF8_SUBSTITUTE),
            $design ? json_encode($design, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : null,
            $desktopShots ? json_encode($desktopShots) : null,
            $audit['id'],
        ]);
    echo '{"ok":true}';
} catch (Throwable $e) {
    // Visitors see only messages about their own site; anything else (database, AI service) is logged.
    $msg = $e->getMessage();
    if (!preg_match('/^(The site answered|Could not load the site|That address cannot be scanned|Too many redirects)/', $msg)) {
        error_log('siteaudit scan ' . $audit['id'] . ': ' . get_class($e) . ': ' . $msg);
        $msg = '';
    }
    db()->prepare("UPDATE audits SET status = 'failed', error = ? WHERE id = ?")
        ->execute([$msg !== '' ? substr($msg, 0, 500) : null, $audit['id']]);
    echo '{"ok":false}';
}
