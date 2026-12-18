<?php
declare(strict_types=1);

/**
 * The redesign as a standalone file for the customer to keep. Scripts are switched off with
 * a Content-Security-Policy, because the page was written by an AI from another site's content
 * and will be opened locally, outside our sandbox.
 */
function redesign_for_download(array $audit): string
{
    $html = (string)$audit['redesign_html'];
    $page = str_replace('--', '-', (string)preg_replace('~^https?://~i', '', (string)$audit['url']));
    $note = "<!--\n  Redesign concept for {$page}\n  Made by " . cfg('site_name') . ' on ' . date('Y-m-d') . ".\n"
        . "  Photos load from their original addresses, so an internet connection is needed to see them.\n"
        . "  Stock photos (credited at the bottom of the page) are placeholders for your own.\n-->\n";
    $csp = '<meta http-equiv="Content-Security-Policy" content="script-src \'none\'; object-src \'none\'; base-uri \'none\'; form-action \'none\'">';
    $out = preg_replace('/<head[^>]*>/i', '$0' . $csp, $html, 1, $n);
    if (!$n) {
        $out = $csp . $html;
    }
    return preg_replace('/^(<!doctype[^>]*>)/i', '$1' . "\n" . $note, (string)$out, 1, $m) ?: $out;
}

/** A tiled, see-through "PREVIEW" mark laid over the whole page; clicks pass through it. */
function preview_watermark(bool $strong = false): string
{
    if ($strong) {
        // The live preview: grey with a light edge, so it reads on dark and light sections alike, and denser.
        $word = htmlspecialchars(mb_strtoupper(t('preview.mark')), ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $site = htmlspecialchars((string)cfg('site_name'), ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="420" height="240">'
            . '<g transform="rotate(-22 210 120)" font-family="Arial, Helvetica, sans-serif" text-anchor="middle" fill="#7a7a7a" fill-opacity=".22" stroke="#fff" stroke-opacity=".12" stroke-width="1">'
            . '<text x="210" y="118" font-size="34" font-weight="700" letter-spacing="8">' . $word . '</text>'
            . '<text x="210" y="146" font-size="13" letter-spacing="2">' . $site . '</text></g></svg>';
        return '<div aria-hidden="true" style="position:fixed;inset:0;z-index:2147483646;pointer-events:none;'
            . "background-image:url('data:image/svg+xml;base64," . base64_encode($svg) . "')\"></div>";
    }
    $word = htmlspecialchars(mb_strtoupper(t('preview.mark')), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $site = htmlspecialchars((string)cfg('site_name'), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    // A wide tile with the text centred, so the rotated words never touch the tile edges.
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="560" height="300">'
        . '<g transform="rotate(-22 280 150)" font-family="Arial, Helvetica, sans-serif" text-anchor="middle" fill="#000" fill-opacity=".09">'
        . '<text x="280" y="150" font-size="34" font-weight="700" letter-spacing="8">' . $word . '</text>'
        . '<text x="280" y="180" font-size="14" letter-spacing="2">' . $site . '</text></g></svg>';
    return '<div aria-hidden="true" style="position:fixed;inset:0;z-index:2147483646;pointer-events:none;'
        . "background-image:url('data:image/svg+xml;base64," . base64_encode($svg) . "')\"></div>";
}

/** Signature for a short-lived link that lets Google's screenshot service open one redesign. */
function render_sig(string $token, int $expires, bool $clean = false): string
{
    $secret = (string)(cfg('render_secret') ?: cfg('stripe_webhook_secret') . '|' . cfg('ai_key'));
    return hash_hmac('sha256', ($clean ? 'render-clean' : 'render') . "|{$token}|{$expires}", $secret);
}

/** The secret, 20-minute link to the watermarked redesign, for the screenshot service only. */
function render_url(string $token, bool $clean = false): string
{
    $e = time() + 1200;
    return cfg('base_url') . '/render.php?t=' . rawurlencode($token) . '&e=' . $e . ($clean ? '&c=1' : '')
        . '&s=' . render_sig($token, $e, $clean);
}

/** Signature for a short-lived frame.php link (a page shown in a frame of a fixed height, for screenshots). */
function frame_sig(string $url, int $height, int $expires): string
{
    $secret = (string)(cfg('render_secret') ?: cfg('stripe_webhook_secret') . '|' . cfg('ai_key'));
    return hash_hmac('sha256', "frame|{$url}|{$height}|{$expires}", $secret);
}

/**
 * A 20-minute link that shows $url as a visitor with a $height-pixel-tall screen sees it.
 * $hold: seconds the frame page keeps "loading" after it opens (at most 6), so Google's picture is taken only
 * once the page inside has loaded and its opening animations have finished.
 */
function frame_url(string $url, int $height, int $hold = 0): string
{
    $e = time() + 1200;
    return cfg('base_url') . '/frame.php?u=' . rawurlencode($url) . '&h=' . $height . '&e=' . $e . '&s=' . frame_sig($url, $height, $e)
        . ($hold > 0 ? '&w=' . min(6, $hold) : '');
}

/**
 * CSS that shows a page in its finished state, for screenshots: every CSS animation and transition jumps to its
 * end, loading screens go, and elements that the usual "reveal on scroll" tools (AOS, WOW, Elementor, ScrollReveal, Animate.css, …)
 * keep hidden until the visitor scrolls to them are shown. Without it, pictures catch fade-ins half done and
 * whole sections further down the page look empty.
 */
function reveal_css(): string
{
    $hidden = '[data-aos],.aos-init,.wow,.reveal,.reveal-on-scroll,.scroll-reveal,.sr,.js-reveal,.animate__animated,.animated,'
        . '.fade-in,.fade-up,.fade-down,.fade-left,.fade-right,.fadeIn,.fadeInUp,.elementor-invisible,[data-animate],'
        . '[data-animation],[data-sal],[data-scroll],[data-reveal],.et-waypoint,.et_animated,.wpb_animate_when_almost_visible,'
        . '.appear-animation,.sqs-block-reveal,.w-animate';
    return '*,*::before,*::after{animation-delay:0s!important;animation-duration:0s!important;animation-iteration-count:1!important;'
        . 'transition-delay:0s!important;transition-duration:0s!important}'
        . ':is(' . $hidden . '){opacity:1!important;visibility:visible!important;transform:none!important}'
        // Loading screens that a script would have taken away.
        . ':is(#preloader,.preloader,#loader,.loader-wrapper,#loader-wrapper,.page-loader,#page-loader,.pace,.se-pre-con){display:none!important}';
}

/** Is a screenshot (GD image) essentially one flat colour, i.e. an empty or unfinished page? */
function img_is_blank($im): bool
{
    $w = imagesx($im);
    $h = imagesy($im);
    if ($w < 10 || $h < 10) {
        return true;
    }
    $vals = [];
    for ($i = 0; $i < 400; $i++) {
        $c = imagecolorat($im, (int)(($i % 20 + 0.5) * $w / 20), (int)((intdiv($i, 20) + 0.5) * $h / 20));
        $vals[] = (($c >> 16) & 255) * 0.3 + (($c >> 8) & 255) * 0.59 + ($c & 255) * 0.11;
    }
    $mean = array_sum($vals) / count($vals);
    $var = array_sum(array_map(fn($v) => ($v - $mean) ** 2, $vals)) / count($vals);
    return sqrt($var) < 3;
}

/**
 * The top $cssHeight CSS pixels of a PageSpeed full-page picture taken through frame.php, as JPEG bytes
 * (or null). Works out Google's pixel scale from the emulated screen width, so phone pictures crop right too.
 */
function lh_frame_jpeg(?array $lh, int $cssHeight): ?string
{
    $jpeg = lh_full_jpeg($lh);
    if ($jpeg === null || !function_exists('imagecreatefromstring') || !($im = @imagecreatefromstring($jpeg))) {
        return $jpeg;
    }
    $cssW = (int)($lh['configSettings']['screenEmulation']['width'] ?? 0);
    $scale = $cssW > 0 ? imagesx($im) / $cssW : 1;
    $im = imagecrop($im, ['x' => 0, 'y' => 0, 'width' => imagesx($im), 'height' => min(imagesy($im), (int)round($cssHeight * $scale))]) ?: $im;
    if (img_is_blank($im)) {
        return null;
    }
    ob_start();
    imagejpeg($im, null, 84);
    return (string)ob_get_clean();
}

/** Viewport heights ("100vh", "50dvh", …) in CSS as fixed pixels of a normal 900px-tall screen. */
function fix_vh_css(string $css): string
{
    return (string)preg_replace_callback('~(?<![\w.-])(\d+(?:\.\d+)?)(?:d|s|l)?vh\b~', fn($m) => round((float)$m[1] * 9, 1) . 'px', $css);
}

/** fix_vh_css() on the <style> blocks and style="" attributes of an HTML page. */
function fix_vh_html(string $html): string
{
    return (string)preg_replace_callback('~(<style\b[^>]*>)(.*?)(</style>)|(\sstyle\s*=\s*")([^"]*)(")~is',
        fn($m) => isset($m[4]) && $m[4] !== '' ? $m[4] . fix_vh_css($m[5]) . $m[6] : $m[1] . fix_vh_css($m[2]) . $m[3], $html);
}

/** Signature for a short-lived snapshot.php link (another site's page, prepared for a full-page screenshot). */
function snapshot_sig(string $url, int $expires): string
{
    $secret = (string)(cfg('render_secret') ?: cfg('stripe_webhook_secret') . '|' . cfg('ai_key'));
    return hash_hmac('sha256', "snap|{$url}|{$expires}", $secret);
}

/** A 20-minute link to snapshot.php for $url. */
function snapshot_url(string $url): string
{
    $e = time() + 1200;
    return cfg('base_url') . '/snapshot.php?u=' . rawurlencode($url) . '&e=' . $e . '&s=' . snapshot_sig($url, $e);
}

/** Can $url be shown in a frame on another site (no X-Frame-Options or frame-ancestors rule against it)? */
function can_frame(string $url): bool
{
    try {
        $r = fetch_page($url, 400000, 15);
    } catch (Throwable $e) {
        return false;
    }
    $xfo = strtolower((string)($r['headers']['x-frame-options'] ?? ''));
    $csp = strtolower((string)($r['headers']['content-security-policy'] ?? ''));
    if ($xfo !== '' && $xfo !== 'allowall') {
        return false;
    }
    if (preg_match('/frame-ancestors([^;]*)/', $csp, $m) && !preg_match('/(^|\s)(\*|https:)(\s|$)/', trim($m[1]))) {
        return false;
    }
    return $r['code'] < 400;
}

/** The full-page screenshot from a PageSpeed result, as JPEG bytes (very tall pages are cut at 14,000px). */
function lh_full_jpeg(?array $lh): ?string
{
    $uri = (string)($lh['fullPageScreenshot']['screenshot']['data'] ?? '');
    if ($uri === '' || ($comma = strpos($uri, ',')) === false) {
        return null;
    }
    $raw = (string)base64_decode(substr($uri, $comma + 1));
    if (!function_exists('imagecreatefromstring') || !($im = @imagecreatefromstring($raw))) {
        return $raw !== '' ? $raw : null;
    }
    $w = imagesx($im);
    $h = imagesy($im);
    if ($h > 14000) {
        $im = imagecrop($im, ['x' => 0, 'y' => 0, 'width' => $w, 'height' => 14000]) ?: $im;
    }
    ob_start();
    imagejpeg($im, null, 86);
    return (string)ob_get_clean();
}

/**
 * The first screen as a visitor sees it, from a PageSpeed result (the "final-screenshot", taken at a normal
 * window size), as JPEG bytes. The full-page screenshot is no good for this: Lighthouse stretches the window
 * to the whole page's height to take it, so a hero sized "100vh" becomes thousands of pixels tall, its
 * background photo is blown up and blurred, and the top of the picture is an empty part of the hero.
 */
function lh_screen_jpeg(?array $lh): ?string
{
    $uri = (string)($lh['audits']['final-screenshot']['details']['data'] ?? '');
    if ($uri === '' || ($comma = strpos($uri, ',')) === false) {
        return null;
    }
    $raw = (string)base64_decode(substr($uri, $comma + 1));
    return $raw !== '' ? $raw : null;
}

/**
 * Photographs the watermarked redesign on desktop and phone through Google PageSpeed.
 * Returns ['desktop' => jpeg|null, 'mobile' => jpeg|null].
 */
function make_preview_shots(array $audit): array
{
    require_once __DIR__ . '/audit.php';
    if (cfg('screenshotone_key')) {
        [$d] = shot_api(render_url($audit['token']), 1440, 900, false, true);
        [$m] = shot_api(render_url($audit['token']), 390, 844, true, true);
        if ($d) {
            return ['desktop' => $d, 'mobile' => $m];
        }
    }
    $lh = psi_fetch(render_url($audit['token']), ['desktop', 'mobile'], lang(), false);
    return ['desktop' => lh_full_jpeg($lh['desktop'] ?? null), 'mobile' => lh_full_jpeg($lh['mobile'] ?? null)];
}

/**
 * The redesign's design tokens as a stand-alone stylesheet for developers: the font links and
 * every :root custom property (colours, fonts, radius, shadows, spacing).
 */
function tokens_css(array $audit): string
{
    $html = (string)$audit['redesign_html'];
    $page = str_replace('*/', '* /', (string)preg_replace('~^https?://~i', '', (string)$audit['url']));
    $out = "/*\n  Design tokens from the redesign concept for {$page}\n  Made by " . cfg('site_name') . ' on ' . date('Y-m-d') . ".\n*/\n\n";
    if (preg_match_all('~<link[^>]+href=["\']([^"\']*fonts\.googleapis\.com[^"\']*)["\']~i', $html, $m)) {
        foreach (array_unique($m[1]) as $href) {
            $out .= '@import url("' . str_replace('"', '%22', html_entity_decode($href)) . "\");\n";
        }
        $out .= "\n";
    }
    if (preg_match_all('~:root\s*\{([^}]*)\}~', $html, $m)) {
        $out .= ":root {\n";
        foreach ($m[1] as $block) {
            foreach (preg_split('/;\s*/', trim($block)) as $decl) {
                if (trim($decl) !== '' && str_starts_with(trim($decl), '--')) {
                    $out .= '  ' . trim($decl) . ";\n";
                }
            }
        }
        $out .= "}\n";
    } else {
        $out .= "/* This version of the page defines no :root custom properties. */\n";
    }
    return $out;
}

/**
 * The gallery's before and after pictures: the whole original page and the whole redesign, on desktop and
 * phone, taken by Google PageSpeed once everything has loaded. The gallery shows them in a frame that scrolls.
 * Google's full-page picture stretches anything sized to the screen ("100vh" heroes), so both pages are
 * served through our own copies with those sizes fixed: render.php for the redesign, snapshot.php for the
 * original. If the original cannot be copied, its first screen is taken through frame.php instead.
 */
function gallery_shots(array $audit): array
{
    require_once __DIR__ . '/audit.php';
    $origUrl = (string)$audit['url'];
    $newUrl = render_url($audit['token'], true);
    if (cfg('screenshotone_key')) {
        // A real browser, whole pages: 1440px wide on desktop, a 390px phone.
        [$before, $e1] = shot_api($origUrl, 1440, 900, false, true);
        if (!$before) {
            throw new RuntimeException('Original page: ' . $e1);
        }
        [$after, $e2] = shot_api($newUrl, 1440, 900, false, true);
        if (!$after) {
            throw new RuntimeException('Redesign: ' . $e2);
        }
        [$beforeM] = shot_api($origUrl, 390, 844, true, true);
        [$afterM] = $beforeM ? shot_api($newUrl, 390, 844, true, true) : [null, ''];
        return ['before' => $before, 'after' => $after, 'before_m' => $afterM ? $beforeM : null, 'after_m' => $afterM];
    }
    $psiFull = function (string $url, string $strategy): array {
        [$lh, $err] = psi_shot($url, $strategy, lang());
        return $lh ? [lh_full_jpeg($lh), ''] : [null, $err];
    };
    // Sharp pictures from Microlink first (a real browser, high pixel density); PageSpeed's pictures are small and
    // heavily compressed, so they are only the fallback when Microlink is off, out of its daily allowance or fails.
    $hd = cfg('hd_screenshots') !== false;
    $full = function (string $url, string $strategy) use ($hd, $psiFull): array {
        if ($hd) {
            [$jpeg, $err] = shot_microlink($url, $strategy === 'mobile');
            if ($jpeg) {
                return [$jpeg, ''];
            }
            error_log('Gallery HD picture: ' . $err . ' (' . $url . ')');
        }
        return $psiFull($url, $strategy);
    };
    // The first screen through frame.php: the fallback for an original that cannot be copied.
    $firstScreen = function (string $url, string $strategy): array {
        $tall = $strategy === 'desktop' ? 860 : 740;
        [$lh, $err] = psi_shot(frame_url($url, $tall), $strategy, lang());
        if (!$lh || !($jpeg = lh_full_jpeg($lh)) || !function_exists('imagecreatefromstring') || !($im = @imagecreatefromstring($jpeg))) {
            return [$lh ? lh_full_jpeg($lh) : null, $err];
        }
        $im = imagecrop($im, ['x' => 0, 'y' => 0, 'width' => imagesx($im), 'height' => min(imagesy($im), $tall)]) ?: $im;
        ob_start();
        imagejpeg($im, null, 86);
        return [(string)ob_get_clean(), ''];
    };
    [$before, $e1] = $full(snapshot_url($origUrl), 'desktop');
    if (!$before) {
        [$before, $e1b] = $firstScreen($origUrl, 'desktop');
        if (!$before) {
            throw new RuntimeException('Original page: ' . $e1 . ' / ' . $e1b);
        }
    }
    [$after, $e2] = $full($newUrl, 'desktop');
    if (!$after) {
        throw new RuntimeException('Redesign: ' . $e2);
    }
    [$beforeM] = $full(snapshot_url($origUrl), 'mobile');
    [$afterM] = $beforeM ? $full($newUrl, 'mobile') : [null, ''];
    return ['before' => $before, 'after' => $after, 'before_m' => $afterM ? $beforeM : null, 'after_m' => $afterM];
}

/** Takes the gallery pictures for one queued page. Returns false when nothing is waiting. Run by cron and by the admin's button. */
function gallery_jobs(bool $now = false): bool
{
    // gallery_at is also "not before": a failed try waits a while before the next one.
    // $now (the admin's "Take pictures now" button) also takes pages that are waiting before a retry.
    $job = db()->query("SELECT * FROM audits WHERE gallery_state = 'queued' AND gallery = 1 AND redesign_status = 'done'
                        " . ($now ? '' : 'AND (gallery_at IS NULL OR gallery_at <= NOW()) ') . "ORDER BY gallery_at LIMIT 1")->fetch();
    if (!$job) {
        return false;
    }
    $claim = db()->prepare("UPDATE audits SET gallery_state = 'working', gallery_at = NOW() WHERE id = ? AND gallery_state = 'queued'");
    $claim->execute([$job['id']]);
    if ($claim->rowCount() === 0) {
        return true; // another run took it
    }
    lang((string)($job['lang'] ?? '') ?: null);
    try {
        $pics = gallery_shots($job);
        if (!$pics['before'] || !$pics['after']) {
            throw new RuntimeException('PageSpeed returned no screenshot.');
        }
        $st = db()->prepare("UPDATE audits SET gallery_before = ?, gallery_after = ?, gallery_before_m = ?, gallery_after_m = ?,
                             gallery_slug = ?, gallery_state = 'public', gallery_at = NOW(), gallery_error = NULL WHERE id = ? AND gallery_state = 'working'");
        foreach ([$pics['before'], $pics['after'], $pics['before_m'], $pics['after_m']] as $i => $blob) {
            $st->bindValue($i + 1, $blob, $blob === null ? PDO::PARAM_NULL : PDO::PARAM_LOB);
        }
        $slug = gallery_slug_for($job);
        $st->bindValue(5, $slug);
        $st->bindValue(6, (int)$job['id'], PDO::PARAM_INT);
        $st->execute();
        if ($st->rowCount() > 0) {
            // A new public page: tell IndexNow search engines (sent by the next cron run).
            try {
                indexnow_queue_example('s', $slug);
            } catch (Throwable $e) {
                error_log('IndexNow queue: ' . $e->getMessage());
            }
        }
    } catch (Throwable $e) {
        error_log('Gallery pictures failed for audit ' . $job['id'] . ': ' . $e->getMessage());
        // Tried three times (10 and 30 minutes apart), then left as failed with the reason for the admin.
        $tries = (int)($job['gallery_tries'] ?? 0) + 1;
        db()->prepare("UPDATE audits SET gallery_state = ?, gallery_error = ?, gallery_tries = ?, gallery_at = NOW() + INTERVAL ? MINUTE
                       WHERE id = ? AND gallery_state = 'working'")
            ->execute([$tries >= 3 ? 'failed' : 'queued', mb_substr($e->getMessage(), 0, 300), $tries, $tries * $tries * 10, $job['id']]);
    }
    return true;
}
