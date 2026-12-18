<?php
declare(strict_types=1);

function load_dom(string $html): DOMDocument
{
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
    libxml_clear_errors();
    return $dom;
}

function url_exists(string $url): bool
{
    try {
        $r = fetch_page($url, 2000, 8);
        return $r['code'] === 200 && trim($r['body']) !== '';
    } catch (Throwable $e) {
        return false;
    }
}

/** Our own checks. Returns a list of ['title' => ..., 'detail' => ...] for everything that failed. */
function run_checks(array $page): array
{
    $issues = [];
    // Each issue stores a translation key and its numbers, so the report can show it in any language.
    $add = function (string $key, ...$args) use (&$issues) {
        $issues[] = ['key' => $key, 'args' => $args, 'source' => 'check'];
    };
    $hd = $page['headers'];
    $dom = load_dom($page['body']);
    $xp = new DOMXPath($dom);
    $origin = preg_replace('~^(https?://[^/]+).*$~i', '$1', $page['url']);

    if (stripos($page['url'], 'https://') !== 0) {
        $add('chk.https');
    } elseif (empty($hd['strict-transport-security'])) {
        $add('chk.hsts');
    }
    if (empty($hd['content-security-policy'])) {
        $add('chk.csp');
    }
    if (empty($hd['x-content-type-options'])) {
        $add('chk.nosniff');
    }
    if (empty($hd['x-frame-options']) && stripos($hd['content-security-policy'] ?? '', 'frame-ancestors') === false) {
        $add('chk.frame');
    }

    $title = trim($xp->evaluate('string(//title)'));
    $len = mb_strlen($title);
    if ($len === 0) {
        $add('chk.title0');
    } elseif ($len < 15 || $len > 65) {
        $add('chk.title', $len);
    }
    $desc = trim($xp->evaluate('string(//meta[translate(@name,"DESCRIPTION","description")="description"]/@content)'));
    $dl = mb_strlen($desc);
    if ($dl === 0) {
        $add('chk.desc0');
    } elseif ($dl < 50 || $dl > 165) {
        $add('chk.desc', $dl);
    }
    $h1 = $xp->query('//h1')->length;
    if ($h1 === 0) {
        $add('chk.h10');
    } elseif ($h1 > 1) {
        $add('chk.h1n', $h1);
    }
    if ($xp->query('//meta[@name="viewport"]')->length === 0) {
        $add('chk.viewport');
    }
    $imgs = $xp->query('//img');
    $noAlt = 0;
    foreach ($imgs as $img) {
        if (trim($img->getAttribute('alt')) === '') {
            $noAlt++;
        }
    }
    if ($noAlt > 0) {
        $add('chk.alt', $noAlt, $imgs->length);
    }
    if ($xp->query('//link[@rel="canonical"]')->length === 0) {
        $add('chk.canonical');
    }
    if ($xp->query('//meta[@property="og:title"]')->length === 0 || $xp->query('//meta[@property="og:image"]')->length === 0) {
        $add('chk.og');
    }
    if (trim($xp->evaluate('string(/html/@lang)')) === '') {
        $add('chk.lang');
    }
    if ($xp->query('//link[contains(translate(@rel,"ICON","icon"),"icon")]')->length === 0 && !url_exists($origin . '/favicon.ico')) {
        $add('chk.favicon');
    }
    if (!url_exists($origin . '/robots.txt')) {
        $add('chk.robots');
    }
    if (!url_exists($origin . '/sitemap.xml') && stripos($page['body'], 'sitemap') === false) {
        $add('chk.sitemap');
    }
    if (strlen($page['body']) > 500000) {
        $add('chk.big');
    }
    return $issues;
}

/**
 * Runs Google PageSpeed Insights for several strategies at once (in parallel).
 * Returns ['mobile' => lighthouseResult|null, 'desktop' => lighthouseResult|null].
 */
function psi_fetch(string $url, array $strategies = ['mobile', 'desktop'], string $locale = 'en', bool $allCategories = true, array $more = []): array
{
    $mh = curl_multi_init();
    $handles = [];
    // $more: extra runs at the same time, [key => [url, strategy]] (used for the screenshot through frame.php).
    $runs = [];
    foreach ($strategies as $strategy) {
        $runs[$strategy] = [$url, $strategy];
    }
    $runs += $more;
    foreach ($runs as $key => [$runUrl, $strategy]) {
        $q = 'url=' . rawurlencode($runUrl) . '&strategy=' . $strategy . '&category=performance&locale=' . rawurlencode($locale);
        if ($key === 'mobile' && $allCategories) {
            $q .= '&category=seo&category=accessibility&category=best-practices';
        }
        if (cfg('psi_key')) {
            $q .= '&key=' . rawurlencode((string)cfg('psi_key'));
        }
        $ch = curl_init('https://www.googleapis.com/pagespeedonline/v5/runPagespeed?' . $q);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 110]);
        curl_multi_add_handle($mh, $ch);
        $handles[$key] = $ch;
    }
    do {
        $status = curl_multi_exec($mh, $active);
        if ($active) {
            curl_multi_select($mh, 1.0);
        }
    } while ($active && $status === CURLM_OK);

    $out = [];
    foreach ($handles as $strategy => $ch) {
        $raw = curl_multi_getcontent($ch);
        $out[$strategy] = $raw ? (json_decode((string)$raw, true)['lighthouseResult'] ?? null) : null;
        curl_multi_remove_handle($mh, $ch);
    }
    curl_multi_close($mh);
    return $out;
}

/**
 * A screenshot taken by ScreenshotOne (screenshotone.com), a real Chrome browser that waits until the page has
 * fully loaded (no network activity, then 2 more seconds for animations), hides cookie banners and chat widgets,
 * and takes the picture at exactly the size asked for. Used for every screenshot once 'screenshotone_key' is set
 * in config.php; without it, Google PageSpeed is used. Returns [JPEG bytes or null, reason].
 */
function shot_api(string $url, int $width, int $height, bool $mobile = false, bool $fullPage = false): array
{
    $key = (string)cfg('screenshotone_key');
    if ($key === '') {
        return [null, 'no screenshotone_key'];
    }
    $q = http_build_query([
        'access_key' => $key, 'url' => $url, 'format' => 'jpg', 'image_quality' => 86,
        'viewport_width' => $width, 'viewport_height' => $height, 'device_scale_factor' => $mobile ? 2 : 1,
        'viewport_mobile' => $mobile ? 'true' : 'false', 'viewport_has_touch' => $mobile ? 'true' : 'false',
        'full_page' => $fullPage ? 'true' : 'false', 'wait_until' => 'networkidle0', 'delay' => 2, 'timeout' => 60,
        'block_cookie_banners' => 'true', 'block_chats' => 'true', 'block_ads' => 'true', 'cache' => 'false',
    ] + ($fullPage ? ['full_page_scroll' => 'true'] : []) + (function_exists('reveal_css') ? ['styles' => reveal_css()] : []));
    $ch = curl_init('https://api.screenshotone.com/take?' . $q);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 90]);
    $raw = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $curlErr = curl_error($ch);
    curl_close($ch);
    if ($code === 200 && str_starts_with($type, 'image/') && $raw !== '') {
        return [$raw, ''];
    }
    $d = json_decode($raw, true) ?: [];
    $msg = (string)($d['error_message'] ?? $d['message'] ?? $curlErr ?: 'no answer');
    return [null, 'Screenshot service error ' . $code . ': ' . mb_substr($msg, 0, 200)];
}

/**
 * A sharp whole-page screenshot from Microlink (a real Chrome browser): [jpeg bytes or null, error or ''].
 * Free without an account (a few a day per server) or with a free API key (cfg microlink_key, 25 a day).
 * Desktop is taken at 1.5x and phones at 2x pixel density, so the pictures stay sharp on high-resolution screens.
 * Taken once the page has settled (network quiet, then 3 seconds), with animations at their end and
 * "reveal on scroll" sections shown (reveal_css()).
 */
function shot_microlink(string $url, bool $mobile = false): array
{
    $key = trim((string)cfg('microlink_key'));
    $q = http_build_query([
        'url' => $url, 'screenshot' => 'true', 'meta' => 'false', 'force' => 'true',
        'screenshot.fullPage' => 'true', 'screenshot.type' => 'jpeg',
        'viewport.width' => $mobile ? 390 : 1440, 'viewport.height' => $mobile ? 844 : 900,
        'viewport.deviceScaleFactor' => $mobile ? 2 : 1.5,
        'viewport.isMobile' => $mobile ? 'true' : 'false', 'viewport.hasTouch' => $mobile ? 'true' : 'false',
        'waitForTimeout' => 3000, 'adblock' => 'true', 'waitUntil' => 'networkidle2',
    ] + (function_exists('reveal_css') ? ['styles' => reveal_css()] : []));
    $ch = curl_init(($key !== '' ? 'https://pro.microlink.io/?' : 'https://api.microlink.io/?') . $q);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 100,
        CURLOPT_HTTPHEADER => $key !== '' ? ['x-api-key: ' . $key] : []]);
    $raw = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);
    $d = json_decode($raw, true) ?: [];
    $img = (string)($d['data']['screenshot']['url'] ?? '');
    if ($code !== 200 || $img === '') {
        $msg = $code === 429 ? 'daily limit reached' : (string)($d['message'] ?? $curlErr ?: 'no answer');
        return [null, 'Microlink ' . $code . ': ' . mb_substr($msg, 0, 160)];
    }
    $ch = curl_init($img);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => true]);
    $jpeg = (string)curl_exec($ch);
    $ok = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200;
    curl_close($ch);
    if (!$ok || strlen($jpeg) < 2000) {
        return [null, 'Microlink: the picture could not be downloaded'];
    }
    // Very long pages are cut at 14,000 pixels (the slider never needs more), and re-saved as a tidy JPEG.
    if (function_exists('imagecreatefromstring') && ($im = @imagecreatefromstring($jpeg)) && imagesy($im) > 14000) {
        $im = imagecrop($im, ['x' => 0, 'y' => 0, 'width' => imagesx($im), 'height' => 14000]) ?: $im;
        ob_start();
        imagejpeg($im, null, 84);
        $jpeg = (string)ob_get_clean();
    }
    return [$jpeg, ''];
}

/**
 * One PageSpeed run for a screenshot, with a plain reason when it fails: [lighthouseResult or null, error or ''].
 * Used for the gallery's pictures, where knowing why it failed matters (quota, a site that blocks Google, …).
 */
function psi_shot(string $url, string $strategy, string $locale = 'en'): array
{
    $q = 'url=' . rawurlencode($url) . '&strategy=' . $strategy . '&category=performance&locale=' . rawurlencode($locale);
    if (cfg('psi_key')) {
        $q .= '&key=' . rawurlencode((string)cfg('psi_key'));
    }
    $ch = curl_init('https://www.googleapis.com/pagespeedonline/v5/runPagespeed?' . $q);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120]);
    $raw = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);
    $d = json_decode($raw, true) ?: [];
    if ($code === 429) {
        return [null, 'Google PageSpeed quota used up' . (cfg('psi_key') ? '' : ' (no psi_key in config.php: add a free API key)')];
    }
    if ($code !== 200) {
        $msg = (string)($d['error']['message'] ?? $curlErr ?: 'no answer');
        return [null, 'PageSpeed error ' . $code . ': ' . mb_substr($msg, 0, 280)];
    }
    $lh = $d['lighthouseResult'] ?? null;
    if (!empty($lh['runtimeError']['code']) && $lh['runtimeError']['code'] !== 'NO_ERROR') {
        return [null, 'Google could not load the page (' . $lh['runtimeError']['code'] . ')'];
    }
    if (empty($lh['audits']['final-screenshot']['details']['data']) && empty($lh['fullPageScreenshot']['screenshot']['data'])) {
        return [null, 'PageSpeed returned no screenshot'];
    }
    return [$lh, ''];
}

/** Turns a mobile lighthouseResult into ['scores' => [...], 'issues' => [...]]. */
function parse_psi(array $lh): array
{
    $scores = [];
    foreach (['performance' => 'Speed', 'seo' => 'SEO', 'accessibility' => 'Accessibility', 'best-practices' => 'Best practices'] as $k => $label) {
        if (isset($lh['categories'][$k]['score'])) {
            $scores[$label] = (int)round($lh['categories'][$k]['score'] * 100);
        }
    }
    $found = [];
    foreach ($lh['audits'] ?? [] as $a) {
        if (!isset($a['score']) || $a['score'] >= 0.9 || empty($a['title'])) {
            continue;
        }
        if (($a['scoreDisplayMode'] ?? '') === 'informative') {
            continue;
        }
        $detail = preg_replace('/\[(.*?)\]\(.*?\)/', '$1', (string)($a['description'] ?? ''));
        if (!empty($a['displayValue'])) {
            $detail = $a['displayValue'] . '. ' . $detail;
        }
        $found[] = ['title' => $a['title'], 'detail' => $detail, 'source' => 'google', 'score' => $a['score']];
    }
    usort($found, fn($x, $y) => $x['score'] <=> $y['score']);
    return ['scores' => $scores, 'issues' => array_slice($found, 0, 15)];
}

/**
 * Title and detail of an issue in the current language. Our own checks are stored as
 * translation keys; Google's findings and audits made before translation are stored as text.
 */
function issue_text(array $issue): array
{
    if (!empty($issue['key'])) {
        return [t($issue['key'] . '.t'), t($issue['key'] . '.d', ...($issue['args'] ?? []))];
    }
    return [(string)($issue['title'] ?? ''), (string)($issue['detail'] ?? '')];
}

/** Score labels are stored in English; this shows them in the current language. */
function score_label(string $stored): string
{
    $map = ['Speed' => 'score.speed', 'SEO' => 'score.seo', 'Accessibility' => 'score.a11y',
        'Best practices' => 'score.bp', 'Setup & security' => 'score.setup'];
    return isset($map[$stored]) ? t($map[$stored]) : $stored;
}
