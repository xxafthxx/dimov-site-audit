<?php
declare(strict_types=1);

// Never show raw PHP errors (file paths, queries) to visitors; log them instead.
// The setting as the server applied it before this line (php.ini plus .user.ini), for the admin's system check.
define('DISPLAY_ERRORS_AT_START', (string)ini_get('display_errors'));
ini_set('display_errors', '0');
ini_set('log_errors', '1');
set_exception_handler(function (Throwable $e): void {
    error_log('siteaudit: ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
        exit(1);
    }
    if (!headers_sent()) {
        http_response_code(500);
    }
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Something went wrong</title>'
        . '<body style="font:17px/1.6 system-ui,sans-serif;max-width:520px;margin:18vh auto;padding:0 24px">'
        . '<h1>Something went wrong</h1><p>Please try again in a few minutes.</p></body>';
});

$GLOBALS['cfg'] = require __DIR__ . '/../config.php';
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/seo.php';
seo_robots_header();

function cfg(string $key)
{
    return $GLOBALS['cfg'][$key] ?? null;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $d = cfg('db');
        $pdo = new PDO(
            "mysql:host={$d['host']};dbname={$d['name']};charset=utf8mb4",
            $d['user'],
            $d['pass'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
        // Use PHP's time zone in the database too, so times written by MySQL and by PHP agree.
        try {
            $pdo->exec("SET time_zone = '" . date('P') . "'");
        } catch (Throwable $e) {
        }
    }
    return $pdo;
}

function h($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function audit_by_token(string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
        return null;
    }
    $st = db()->prepare('SELECT * FROM audits WHERE token = ?');
    $st->execute([$token]);
    return $st->fetch() ?: null;
}

function redirect(string $path): void
{
    header('Location: ' . cfg('base_url') . $path);
    exit;
}

/**
 * Validates a user-supplied URL and returns a public IPv4 address for its host,
 * or null if the URL is not allowed. Blocks private and reserved ranges so the
 * tool cannot be used to reach internal services.
 */
function safe_host_ip(string $url): ?string
{
    $p = parse_url($url);
    if (!$p || empty($p['host']) || !in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true)) {
        return null;
    }
    if (isset($p['port']) && !in_array((int)$p['port'], [80, 443], true)) {
        return null;
    }
    if (isset($p['user']) || isset($p['pass'])) {
        return null;
    }
    $ips = gethostbynamel($p['host']);
    if (!$ips) {
        return null;
    }
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return null;
        }
    }
    return $ips[0];
}

function absolute_url(string $rel, string $base): string
{
    $rel = trim($rel);
    if (preg_match('~^https?://~i', $rel)) {
        return $rel;
    }
    $b = parse_url($base);
    $origin = $b['scheme'] . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
    if (strpos($rel, '//') === 0) {
        return $b['scheme'] . ':' . $rel;
    }
    if (strpos($rel, '/') === 0) {
        return $origin . $rel;
    }
    $dir = preg_replace('~/[^/]*$~', '/', $b['path'] ?? '/');
    return $origin . $dir . $rel;
}

/**
 * Fetches a public page. Redirects are followed by hand so every hop is
 * re-validated, and the connection is pinned to the IP that was checked.
 */
function fetch_page(string $url, int $maxBytes = 1500000, int $timeout = 15): array
{
    for ($hop = 0; $hop < 5; $hop++) {
        $ip = safe_host_ip($url);
        if ($ip === null) {
            throw new RuntimeException('That address cannot be scanned.');
        }
        $p = parse_url($url);
        $port = $p['port'] ?? (strtolower($p['scheme']) === 'https' ? 443 : 80);
        $headers = [];
        $body = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            // Stop downloading once the size limit is passed, so a huge file cannot exhaust memory.
            CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$body, $maxBytes) {
                $body .= $chunk;
                return strlen($body) > $maxBytes ? 0 : strlen($chunk);
            },
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_ENCODING => '',
            CURLOPT_RESOLVE => ["{$p['host']}:{$port}:{$ip}"],
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; DimovAuditBot/1.0; +' . cfg('base_url') . ')',
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$headers) {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ]);
        $ok = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        // A transfer we cut short ourselves at the size limit still counts as loaded.
        if ($ok === false && strlen($body) <= $maxBytes) {
            throw new RuntimeException('Could not load the site: ' . $err);
        }
        if ($code >= 300 && $code < 400 && !empty($headers['location'])) {
            $url = absolute_url($headers['location'], $url);
            continue;
        }
        return ['url' => $url, 'code' => $code, 'headers' => $headers, 'body' => substr((string)$body, 0, $maxBytes)];
    }
    throw new RuntimeException('Too many redirects.');
}

function page_top(string $title, bool $wide = false, string $head = ''): void
{
    // A visitor who arrived from somewhere keeps that source while moving around the site (no cookie: see visit_tags).
    if (PHP_SAPI !== 'cli' && via_token() !== '' && !is_bot_ua()) {
        ob_start('carry_source_links');
    }
    $name = h(cfg('site_name'));
    $base = h(cfg('base_url'));
    echo '<!doctype html><html lang="' . h(lang()) . '"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . h($title) . ' | ' . $name . '</title>' . lang_guess_script() . $head . seo_verification()
        . '<link rel="icon" href="' . $base . '/img/favicon.svg" type="image/svg+xml"><link rel="apple-touch-icon" href="' . $base . '/img/logo.png">'
        . '<link rel="preload" href="' . $base . '/fonts/web/manrope-latin-400-normal.woff2" as="font" type="font/woff2" crossorigin>'
        . '<link rel="stylesheet" href="' . $base . '/fonts/fonts.css?v=1">'
        . '<link rel="stylesheet" href="' . $base . '/style.css?v=34"></head><body>'
        . site_header()
        . '<main' . ($wide ? ' class="wide"' : '') . '>';
}

/**
 * The header: brand, navigation, account, language and a "Score my site" button on wide screens; on phones and
 * tablets an animated menu button opens a panel with the same links, the language switch and the button.
 */
function site_header(): string
{
    $name = h(cfg('site_name'));
    $home = seo_url('/');
    $links = [
        [$home . '#how', t('nav.how')],
        [seo_url('/examples.php'), t('nav.examples')],
        [$home . '#who', t('nav.who')],
        [$home . '#pricing', t('nav.pricing')],
        [$home . '#faq', t('nav.faq')],
    ];
    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $here = ['examples.php' => 1, 'example.php' => 1][$script] ?? -1;
    $nav = '';
    foreach ($links as $i => [$href, $label]) {
        $nav .= '<a href="' . h($href) . '"' . ($i === $here ? ' aria-current="page"' : '') . '>' . h($label) . '</a>';
    }
    $cta = '<a class="btn small topcta" href="' . h($home) . '#top">' . h(t('nav.cta')) . '</a>';
    $menuId = 'sitemenu';
    return '<header class="top"><div class="wrap topin">'
        . '<a class="brand" href="' . h($home) . '">'
        . '<svg width="26" height="26" viewBox="0 0 26 26" aria-hidden="true"><circle cx="13" cy="13" r="10" fill="none" stroke="currentColor" stroke-opacity=".25" stroke-width="4"/>'
        . '<path d="M13 3a10 10 0 0 1 9.5 13" fill="none" stroke="#ff5a1f" stroke-width="4" stroke-linecap="round"/></svg>'
        . '<span>' . $name . '</span></a>'
        . '<nav class="topnav" aria-label="' . h(t('nav.label')) . '">' . $nav . '</nav>'
        . '<div class="topend">' . account_link() . $cta . '</div>'
        . '<button type="button" class="burger" aria-expanded="false" aria-controls="' . $menuId . '" aria-label="' . h(t('nav.menu')) . '">'
        . '<span></span><span></span><span></span></button>'
        . '</div>'
        . '<div class="mmenu" id="' . $menuId . '" hidden><div class="wrap">'
        . '<nav class="mnav" aria-label="' . h(t('nav.label')) . '">' . $nav . '</nav>'
        . '<div class="maccount">' . account_link() . lang_switcher() . '</div>'
        . '<a class="btn big mcta" href="' . h($home) . '#top">' . h(t('nav.cta')) . ' &rarr;</a>'
        . '</div></div>'
        . '</header>'
        . '<script>(function(){var b=document.querySelector(".burger"),m=document.getElementById("' . $menuId . '"),hdr=b.closest(".top");'
        . 'function set(o){b.setAttribute("aria-expanded",o);hdr.classList.toggle("open",o);document.documentElement.classList.toggle("menuopen",o);'
        . 'if(o){m.hidden=false;requestAnimationFrame(function(){m.classList.add("show");});}else{m.classList.remove("show");setTimeout(function(){if(!hdr.classList.contains("open"))m.hidden=true;},300);}}'
        . 'b.addEventListener("click",function(){set(b.getAttribute("aria-expanded")!=="true");});'
        . 'm.addEventListener("click",function(e){if(e.target.closest("a"))set(false);});'
        . 'document.addEventListener("keydown",function(e){if(e.key==="Escape"&&hdr.classList.contains("open")){set(false);b.focus();}});'
        . 'window.addEventListener("resize",function(){if(innerWidth>1240&&hdr.classList.contains("open"))set(false);});'
        // "Score my site" goes to the form at the top of the page and puts the cursor in it.
        . 'document.querySelectorAll(\'a[href$="#top"]\').forEach(function(a){a.addEventListener("click",function(){setTimeout(function(){'
        . 'var i=document.querySelector(".scan input[name=url]");if(i)i.focus({preventScroll:true});},400);});});})();</script>';
}

/**
 * Last language guess, for visitors who have never chosen one and whose browser is not set to Bulgarian:
 * a computer or phone set to Bulgarian time (Europe/Sofia) switches to Bulgarian once, before the page shows.
 * Choosing a language (?lang=) is remembered and always wins. Search engines are not affected: their clock is
 * not on Bulgarian time, and every language keeps its own address.
 */
function lang_guess_script(): string
{
    if (lang() === 'bg' || isset($_COOKIE['lang']) || isset($_GET['lang']) || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || !isset(available_langs()['bg'])) {
        return '';
    }
    $alt = seo_alternates();
    if (isset($alt['bg'])) {
        $to = $alt['bg'] . (str_contains($alt['bg'], '?') ? '&' : '?') . 'lang=bg';
    } else {
        // Same address in Bulgarian, without the campaign tags: they travel as ?via= (added below), so the
        // second load is not counted as another arrival from the campaign.
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
        parse_str((string)parse_url($uri, PHP_URL_QUERY), $q);
        $q = array_filter($q, fn($k) => $k !== 'src' && !str_starts_with((string)$k, 'utm_'), ARRAY_FILTER_USE_KEY);
        $rest = http_build_query($q, '', '&', PHP_QUERY_RFC3986);
        $to = (string)strtok($uri, '?') . '?' . ($rest !== '' ? $rest . '&' : '') . 'lang=bg';
    }
    $to = (string)preg_replace('~([?&]lang=bg)&lang=bg~', '$1', $to);
    // The Bulgarian address has no campaign tags of its own: without this, every visitor on Bulgarian time who
    // arrived from a tagged link would be counted as "direct" after the switch.
    if (via_token() !== '' && !is_bot_ua() && !preg_match('~[?&](?:' . VIA_PARAM . '|src|utm_source)=~', $to)) {
        $to .= '&' . VIA_PARAM . '=' . rawurlencode(via_token());
    }
    return '<script>try{if(Intl.DateTimeFormat().resolvedOptions().timeZone==="Europe/Sofia"){location.replace(' . json_encode($to, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . '+location.hash);}}catch(e){}</script>';
}

/** Site-ownership tags for Google Search Console and Bing Webmaster Tools, from config (values only, never secrets). */
function seo_verification(): string
{
    $o = '';
    foreach (['google_site_verification' => 'google-site-verification', 'bing_site_verification' => 'msvalidate.01'] as $k => $name) {
        $v = trim((string)cfg($k));
        if ($v !== '') {
            $o .= '<meta name="' . $name . '" content="' . h($v) . '">';
        }
    }
    return $o;
}

function page_bottom(): void
{
    echo '</main><footer class="foot"><div class="wrap footin"><span>&copy; ' . date('Y') . ' ' . h(cfg('site_name')) . '</span>'
        . '<span><a href="' . h(seo_landing_url()) . '">' . h(t('foot.redesign')) . '</a> &middot; <a href="' . h(seo_url('/examples.php')) . '">' . h(t('nav.examples')) . '</a> &middot; '
        . '<a href="' . h(cfg('base_url')) . '/terms.php">' . h(t('foot.terms')) . '</a> &middot; <a href="' . h(cfg('base_url')) . '/privacy.php">' . h(t('foot.privacy')) . '</a> &middot; <a href="mailto:' . h(cfg('upsell_email')) . '">'
        . h(cfg('upsell_email')) . '</a></span>' . lang_switcher() . '</div></footer></body></html>';
}

/** Cleans a customer's instructions: plain text, at most 1000 characters. */
function clean_note($s): string
{
    $s = preg_replace('/[^\P{C}\n\t]/u', '', str_replace("\r", '', (string)$s)) ?? '';
    return mb_substr(trim($s), 0, 1000);
}

/** "Sign in" or "My account" (plus "Admin" for admins) in the header. */
function account_link(): string
{
    $base = h(cfg('base_url'));
    try {
        $u = current_user();
    } catch (Throwable $e) {
        $u = null;
    }
    if (!$u) {
        return '<a class="acct" href="' . $base . '/login.php">' . h(t('nav.signin')) . '</a>';
    }
    return (is_admin($u) ? '<a class="acct" href="' . $base . '/admin.php">Admin</a>' : '')
        . '<a class="acct me" href="' . $base . '/account.php">' . h(t('nav.account')) . '</a>';
}

/** Links to the current page in each other language. */
function lang_switcher(): string
{
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
    $path = (string)parse_url($uri, PHP_URL_PATH);
    parse_str((string)parse_url($uri, PHP_URL_QUERY), $q);
    unset($q['lang'], $q['paid'], $q['e']);
    $out = '<div class="langs">';
    $alt = seo_alternates();
    foreach (available_langs() as $code => $name) {
        // Public pages link to their real address in the other language; ?lang= also remembers the choice.
        $href = isset($alt[$code]) ? $alt[$code] . (str_contains($alt[$code], '?') ? '&' : '?') . 'lang=' . $code : $path . '?' . http_build_query($q + ['lang' => $code]);
        $href = preg_replace('~([?&]lang=' . $code . ')&lang=' . $code . '~', '$1', $href);
        $out .= $code === lang()
            ? '<span aria-current="true">' . strtoupper($code) . '</span>'
            : '<a href="' . h($href) . '" hreflang="' . $code . '" lang="' . $code . '" title="' . h($name) . '">' . strtoupper($code) . '</a>';
    }
    return $out . '</div>';
}

/** A price in the current language's format: €19 in English, 19 € in Bulgarian. */
function money(int $cents): string
{
    $bg = lang() === 'bg';
    $v = number_format($cents / 100, $cents % 100 ? 2 : 0, $bg ? ',' : '.', $bg ? ' ' : ',');
    $cur = strtolower((string)(cfg('currency') ?: 'eur'));
    if ($cur !== 'eur') {
        return $v . ' ' . strtoupper($cur);
    }
    return $bg ? $v . ' €' : '€' . $v;
}

/**
 * Price in cents for what is being bought:
 *  'preview' = the redesign to view online, 'full' = the complete package,
 *  'upgrade' = the difference for someone who already bought the preview.
 */
function plan_price(string $plan): int
{
    $preview = (int)(cfg('price_preview_cents') ?: 300);
    $full = (int)(cfg('price_full_cents') ?: 700);
    return ['preview' => $preview, 'full' => $full, 'upgrade' => max(50, $full - $preview)][$plan] ?? $full;
}

/** What an audit has been bought as: 'none', 'preview' or 'full'. Older paid audits count as full. */
function audit_plan(array $audit): string
{
    if (!$audit['paid']) {
        return 'none';
    }
    return ($audit['plan'] ?? '') === 'preview' ? 'preview' : 'full';
}

/** The "we can build it" offer, in the current language. */
function upsell_text(): string
{
    return t('upsell', (string)(cfg('upsell_price') ?: money(30000)));
}

/** Adds columns introduced after the first release, so no manual database step is needed. */
const SCHEMA_VERSION = 19;

function ensure_schema(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    db()->exec('CREATE TABLE IF NOT EXISTS meta (k VARCHAR(40) PRIMARY KEY, v TEXT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    // Skip the checks once the database is up to date (saves a dozen queries per page).
    if ((int)(meta_get('schema') ?? 0) >= SCHEMA_VERSION) {
        return;
    }
    $cols = ['redesign_started' => 'DATETIME NULL', 'redesign_log' => 'MEDIUMTEXT NULL',
        'design' => 'MEDIUMTEXT NULL', 'shots' => 'MEDIUMTEXT NULL', 'lang' => 'VARCHAR(5) NULL',
        'redesign_retries' => 'TINYINT UNSIGNED NOT NULL DEFAULT 0', 'redesign_attempts' => 'TINYINT UNSIGNED NOT NULL DEFAULT 0',
        'plan' => 'VARCHAR(10) NULL', 'shot_desktop' => 'MEDIUMBLOB NULL', 'shot_mobile' => 'MEDIUMBLOB NULL',
        'redesign_stage' => 'VARCHAR(20) NULL', 'user_id' => 'INT UNSIGNED NULL',
        'redesign_note' => 'TEXT NULL', 'pending_note' => 'TEXT NULL',
        // Version 6: where the visitor came from, pack credits, matching another page's look,
        // the public gallery and share links.
        'source' => 'VARCHAR(40) NULL', 'credit_used' => 'TINYINT(1) NOT NULL DEFAULT 0', 'style_ref' => 'INT UNSIGNED NULL',
        'gallery' => 'TINYINT(1) NOT NULL DEFAULT 0', 'gallery_state' => 'VARCHAR(12) NULL', 'gallery_slug' => 'VARCHAR(120) NULL',
        'gallery_label' => 'VARCHAR(160) NULL', 'gallery_at' => 'DATETIME NULL',
        'gallery_before' => 'MEDIUMBLOB NULL', 'gallery_after' => 'MEDIUMBLOB NULL',
        'gallery_before_m' => 'MEDIUMBLOB NULL', 'gallery_after_m' => 'MEDIUMBLOB NULL',
        'share_code' => 'CHAR(16) NULL',
        // Version 7: credits priced by size, whole-site orders, and what each redesign really cost.
        'ai_usd' => 'DECIMAL(10,4) NOT NULL DEFAULT 0', 'credit_cost' => 'INT NULL', 'site_id' => 'INT UNSIGNED NULL',
        // Version 11: why the gallery's pictures failed, and how many times they were tried.
        'gallery_error' => 'VARCHAR(300) NULL', 'gallery_tries' => 'TINYINT NOT NULL DEFAULT 0',
        // Version 12: a new version with instructions either improves the current design (0) or starts a new one (1).
        'redesign_fresh' => 'TINYINT(1) NOT NULL DEFAULT 0', 'pending_fresh' => 'TINYINT(1) NOT NULL DEFAULT 0',
        // Version 19: which campaign and which post a scan came from (utm_campaign, utm_content), next to its source.
        'campaign' => 'VARCHAR(60) NULL', 'content' => 'VARCHAR(60) NULL'];
    foreach ($cols as $name => $type) {
        if (!db()->query("SHOW COLUMNS FROM audits LIKE '{$name}'")->fetch()) {
            db()->exec("ALTER TABLE audits ADD COLUMN {$name} {$type}");
        }
    }
    $tables = [
        'users' => 'id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, email VARCHAR(190) NOT NULL UNIQUE, pass_hash VARCHAR(255) NOT NULL,
            lang VARCHAR(5) NULL, reg_ip VARCHAR(45) NULL, disabled TINYINT(1) NOT NULL DEFAULT 0, reset_hash CHAR(64) NULL,
            reset_expires DATETIME NULL, created_at DATETIME NOT NULL, last_login DATETIME NULL',
        'user_sessions' => 'id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, token_hash CHAR(64) NOT NULL UNIQUE,
            created_at DATETIME NOT NULL, last_seen DATETIME NOT NULL, expires_at DATETIME NOT NULL, KEY idx_user (user_id)',
        'login_fail' => 'id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, ip VARCHAR(45) NOT NULL, email VARCHAR(190) NOT NULL,
            at DATETIME NOT NULL, KEY idx_at (at)',
        'payments' => 'id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, audit_id INT UNSIGNED NULL, plan VARCHAR(10) NOT NULL,
            amount_cents INT NOT NULL, currency VARCHAR(5) NOT NULL, stripe_session VARCHAR(255) NOT NULL UNIQUE,
            email VARCHAR(255) NULL, created_at DATETIME NOT NULL, KEY idx_created (created_at)',
        'credit_log' => 'id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, delta INT NOT NULL,
            reason VARCHAR(20) NOT NULL, audit_id INT UNSIGNED NULL, stripe_session VARCHAR(255) NULL UNIQUE,
            created_at DATETIME NOT NULL, KEY idx_user (user_id)',
        'build_requests' => 'id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, audit_id INT UNSIGNED NOT NULL, name VARCHAR(120) NOT NULL,
            email VARCHAR(190) NOT NULL, phone VARCHAR(40) NULL, message TEXT NULL, status VARCHAR(12) NOT NULL DEFAULT \'new\',
            created_at DATETIME NOT NULL, KEY idx_created (created_at)',
        'site_scans' => 'id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, url VARCHAR(500) NOT NULL,
            status VARCHAR(12) NOT NULL DEFAULT \'new\', pages MEDIUMTEXT NULL, queue MEDIUMTEXT NULL, error VARCHAR(300) NULL,
            created_at DATETIME NOT NULL, updated_at DATETIME NULL, ordered_at DATETIME NULL, KEY idx_user (user_id)',
        'ai_usage' => 'day DATE NOT NULL, model VARCHAR(60) NOT NULL, calls INT UNSIGNED NOT NULL DEFAULT 0,
            input_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0, output_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY (day, model)',
        // Version 13: views of the public pages per day, page, source and language (no visitor data), and IndexNow submissions.
        'pageviews' => 'day DATE NOT NULL, page VARCHAR(80) NOT NULL, source VARCHAR(40) NOT NULL, lang VARCHAR(5) NOT NULL,
            n INT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY (day, page, source, lang)',
        'seo_pings' => 'id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, url VARCHAR(500) NOT NULL, state VARCHAR(10) NOT NULL,
            tries TINYINT UNSIGNED NOT NULL DEFAULT 0, result VARCHAR(200) NULL, created_at DATETIME NOT NULL,
            next_at DATETIME NULL, sent_at DATETIME NULL, KEY idx_state (state, next_at)',
        // Version 14: credits given from the admin panel to an email that has no account yet.
        'credit_gifts' => 'id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, email VARCHAR(190) NOT NULL, credits INT NOT NULL,
            token_hash CHAR(64) NOT NULL UNIQUE, created_at DATETIME NOT NULL, claimed_at DATETIME NULL,
            claimed_by INT UNSIGNED NULL, cancelled_at DATETIME NULL, KEY idx_email (email)',
        // Version 16: earlier designs of a page, kept when a revision replaces them, so they stay viewable as versions.
        'redesign_versions' => 'id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, audit_id INT UNSIGNED NOT NULL, html MEDIUMTEXT NOT NULL,
            created_at DATETIME NOT NULL, KEY idx_audit (audit_id)',
        // Version 19: arrivals per day for each tagged campaign link (no visitor data), for the per-post figures.
        'campaign_views' => 'day DATE NOT NULL, source VARCHAR(40) NOT NULL, campaign VARCHAR(60) NOT NULL, content VARCHAR(60) NOT NULL,
            n INT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY (day, source, campaign, content)',
    ];
    foreach ($tables as $name => $def) {
        db()->exec("CREATE TABLE IF NOT EXISTS {$name} ({$def}) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    if (!db()->query("SHOW COLUMNS FROM users LIKE 'credits'")->fetch()) {
        db()->exec('ALTER TABLE users ADD COLUMN credits INT NOT NULL DEFAULT 0');
    }
    // Version 10: a whole site as one gallery example.
    foreach (['gallery_state' => 'VARCHAR(12) NULL', 'gallery_slug' => 'VARCHAR(120) NULL', 'gallery_label' => 'VARCHAR(160) NULL', 'gallery_at' => 'DATETIME NULL'] as $c => $type) {
        if (!db()->query("SHOW COLUMNS FROM site_scans LIKE '{$c}'")->fetch()) {
            db()->exec("ALTER TABLE site_scans ADD COLUMN {$c} {$type}");
        }
    }
    // Version 9: the private link to a whole site's preview.
    if (!db()->query("SHOW COLUMNS FROM site_scans LIKE 'share_key'")->fetch()) {
        db()->exec('ALTER TABLE site_scans ADD COLUMN share_key CHAR(32) NULL');
    }
    // Version 8: whether the account's email has been proven (needed for admin access).
    if (!db()->query("SHOW COLUMNS FROM users LIKE 'email_verified'")->fetch()) {
        db()->exec('ALTER TABLE users ADD COLUMN email_verified TINYINT(1) NOT NULL DEFAULT 0');
    }
    // Version 7 prices credits in small units (cfg credit_price_cents, 10 cents by default) instead of
    // one credit per page. Credits bought as page packs are converted once, at the value they were bought at.
    // INSERT IGNORE claims the conversion, so two requests arriving together cannot both convert.
    if (db()->exec("INSERT IGNORE INTO meta (k, v) VALUES ('credits_v7', '1')") === 1) {
        $rate = max(1, (int)(cfg('credit_legacy_rate') ?: 30));
        foreach (db()->query('SELECT id, credits FROM users WHERE credits > 0')->fetchAll() as $u) {
            add_credits((int)$u['id'], (int)$u['credits'] * ($rate - 1), 'convert');
        }
    }
    foreach (['idx_user (user_id)', 'idx_source (source, created_at)', 'idx_gallery (gallery_state)', 'idx_share (share_code)', 'idx_site (site_id)'] as $idx) {
        try {
            db()->exec("ALTER TABLE audits ADD INDEX {$idx}");
        } catch (Throwable $e) {
            // Index already there.
        }
    }
    // Version 15: finished pages of the same site, bought separately, are grouped into one website automatically.
    // Pages finished before this version are grouped once here; new ones are grouped by the worker.
    if (db()->exec("INSERT IGNORE INTO meta (k, v) VALUES ('site_autogroup_v15', '1')") === 1) {
        require_once __DIR__ . '/sitepack.php';
        foreach (db()->query("SELECT * FROM audits WHERE paid = 1 AND user_id IS NOT NULL AND site_id IS NULL AND redesign_status = 'done'
                              AND redesign_html IS NOT NULL ORDER BY id")->fetchAll() as $a) {
            site_attach($a);
        }
    }
    // Version 17: whether the email about a build request went out (the request itself is always kept here).
    if (!db()->query("SHOW COLUMNS FROM build_requests LIKE 'mailed'")->fetch()) {
        db()->exec('ALTER TABLE build_requests ADD COLUMN mailed TINYINT(1) NULL');
    }
    // Version 18: a waiting line for scans when many people scan at once (when a scan started, when its page last asked).
    if (!db()->query("SHOW COLUMNS FROM audits LIKE 'started_at'")->fetch()) {
        db()->exec('ALTER TABLE audits ADD COLUMN started_at DATETIME NULL, ADD COLUMN seen_at DATETIME NULL, ADD KEY idx_status (status)');
    }
    meta_set('schema', (string)SCHEMA_VERSION);
}

/**
 * How many scans are ahead of this one in the waiting line (0 = it may start now). At most
 * cfg('max_parallel_scans') scans run at the same time, so a rush of visitors waits a little instead of
 * overloading the hosting. Only scans whose page is still open count (they ask again every few seconds).
 */
function scan_queue_ahead(array $audit): int
{
    $max = max(1, (int)(cfg('max_parallel_scans') ?: 5));
    $running = (int)db()->query("SELECT COUNT(*) FROM audits WHERE status = 'running' AND started_at > (NOW() - INTERVAL 10 MINUTE)")->fetchColumn();
    $st = db()->prepare("SELECT COUNT(*) FROM audits WHERE status = 'new' AND id < ? AND seen_at > (NOW() - INTERVAL 90 SECOND)
                         AND created_at > (NOW() - INTERVAL 2 HOUR)");
    $st->execute([(int)$audit['id']]);
    return max(0, $running + (int)$st->fetchColumn() - $max + 1);
}

/** Adds one AI call's token counts to today's totals, for the cost figures in the admin panel. */
function record_ai_usage(string $model, int $in, int $out): void
{
    try {
        $day = date('Y-m-d');
        $st = db()->prepare('UPDATE ai_usage SET calls = calls + 1, input_tokens = input_tokens + ?, output_tokens = output_tokens + ? WHERE day = ? AND model = ?');
        $st->execute([$in, $out, $day, $model]);
        if ($st->rowCount() === 0) {
            db()->prepare('INSERT INTO ai_usage (day, model, calls, input_tokens, output_tokens) VALUES (?, ?, 1, ?, ?)')->execute([$day, $model, $in, $out]);
        }
        // The same cost on the audit being worked on, so the admin panel can compare price and real cost.
        $id = rlog_state()['id'];
        if ($id) {
            db()->prepare('UPDATE audits SET ai_usd = ai_usd + ? WHERE id = ?')->execute([round(ai_usd($model, $in, $out), 4), $id]);
        }
    } catch (Throwable $e) {
        error_log('record_ai_usage: ' . $e->getMessage());
    }
}

/** [input, output] US dollars per million tokens for a model, from cfg('ai_prices'). */
function ai_price_pair(string $model): array
{
    $prices = (array)(cfg('ai_prices') ?? []);
    $pair = $prices[$model] ?? $prices['default'] ?? [3.0, 15.0];
    return [(float)$pair[0], (float)$pair[1]];
}

/** What one AI call cost in US dollars. */
function ai_usd(string $model, int $in, int $out): float
{
    [$pin, $pout] = ai_price_pair($model);
    return $in / 1e6 * $pin + $out / 1e6 * $pout;
}

/** Collects a step-by-step log of one redesign run. rlog() adds a line; rlog(null) returns the log. */
function rlog(?string $line = null): string
{
    $lines = &rlog_state()['lines'];
    if ($line !== null) {
        $lines[] = '[' . date('H:i:s') . '] ' . $line;
        // Save as we go, so a run that gets cut off still shows how far it got.
        $id = rlog_state()['id'];
        if ($id) {
            try {
                db()->prepare('UPDATE audits SET redesign_log = ? WHERE id = ?')->execute([implode("\n", $lines), $id]);
            } catch (Throwable $e) {
            }
        }
    }
    return implode("\n", $lines);
}

/** Shared state for rlog(): which audit the log belongs to, and its lines. */
function &rlog_state(): array
{
    static $state = ['id' => 0, 'lines' => []];
    return $state;
}

/** Starts a fresh log for one audit. */
function rlog_start(int $auditId): void
{
    $s = &rlog_state();
    $s['id'] = $auditId;
    $s['lines'] = [];
}

/** Records which step a redesign is on, for the progress list on the report page. */
function rstage(string $stage): void
{
    $id = rlog_state()['id'];
    if ($id) {
        try {
            db()->prepare('UPDATE audits SET redesign_stage = ? WHERE id = ?')->execute([$stage, $id]);
        } catch (Throwable $e) {
        }
    }
}

/** A small key/value store, used to remember when cron last ran. */
function meta_get(string $key): ?string
{
    try {
        $st = db()->prepare('SELECT v FROM meta WHERE k = ?');
        $st->execute([$key]);
        $v = $st->fetchColumn();
        return $v === false ? null : (string)$v;
    } catch (Throwable $e) {
        return null;
    }
}

function meta_set(string $key, string $value): void
{
    db()->prepare('REPLACE INTO meta (k, v) VALUES (?, ?)')->execute([$key, $value]);
}


// ---- Where visitors come from -------------------------------------------------------------

/** The query parameter our own links use to carry where the visitor came from, from page to page. */
const VIA_PARAM = 'via';

/** One tag from a link, reduced to lower-case letters, digits and . : _ - and cut to the column's length. */
function clean_tag(string $value, int $max = 40): string
{
    return substr(strtolower(trim((string)preg_replace('/[^a-z0-9:._-]+/i', '-', $value), '-')), 0, $max);
}

/**
 * Where this visit came from: ['source' => 'facebook', 'campaign' => 'siteaudit-2026-w48', 'content' => 'tip-request'].
 *
 * In this order: the scan form's hidden fields; ?src= or ?utm_source= on the link (with utm_campaign and
 * utm_content); the ?via= tag that our own links carry on from the page the visitor arrived on; the other site
 * that linked here; else 'direct'. utm_medium is not kept: source_channel() already sorts sources into channels.
 *
 * No cookie and nothing on the visitor's device is used (the privacy page promises that): the tags travel in the
 * address of our own links (carry_source_links) and in the scan form, and scan.php stores them on the audit.
 */
function visit_tags(): array
{
    $text = fn($v) => is_string($v) ? $v : '';
    $src = $text($_POST['src'] ?? $_GET['src'] ?? $_GET['utm_source'] ?? '');
    $campaign = $text($_POST['cmp'] ?? $_GET['utm_campaign'] ?? '');
    $content = $text($_POST['cnt'] ?? $_GET['utm_content'] ?? '');
    if ($src === '' && $campaign === '' && $content === '' && $text($_GET[VIA_PARAM] ?? '') !== '') {
        [$src, $campaign, $content] = array_pad(explode('~', $text($_GET[VIA_PARAM]), 3), 3, '');
    }
    if ($src === '') {
        $ref = (string)parse_url((string)($_SERVER['HTTP_REFERER'] ?? ''), PHP_URL_HOST);
        $own = (string)parse_url((string)cfg('base_url'), PHP_URL_HOST);
        if ($ref !== '' && strcasecmp($ref, $own) !== 0) {
            $src = 'ref:' . preg_replace('/^www\./i', '', $ref);
        }
    }
    $src = clean_tag($src);
    return ['source' => $src !== '' ? $src : 'direct', 'campaign' => clean_tag($campaign, 60), 'content' => clean_tag($content, 60)];
}

/** The source alone, e.g. 'facebook', 'ref:google.com' or 'direct'. */
function current_source(): string
{
    return visit_tags()['source'];
}

/** True when this request arrived through one of our own tagged links: a click inside the site, not a new visit. */
function carried_visit(): bool
{
    return is_string($_GET[VIA_PARAM] ?? null) && $_GET[VIA_PARAM] !== ''
        && empty($_GET['src']) && empty($_GET['utm_source']) && empty($_POST['src']);
}

/** The value of ?via= for links on this page ('facebook~siteaudit-2026-w48~tip-request'), or '' for a direct visit. */
function via_token(): string
{
    $t = visit_tags();
    if ($t['source'] === 'direct' && $t['campaign'] === '' && $t['content'] === '') {
        return '';
    }
    return rtrim($t['source'] . '~' . $t['campaign'] . '~' . $t['content'], '~');
}

/** Whether a link on our pages leads to another of our own pages (not a file, another site, mail or an anchor). */
function carries_source(string $href, string $base): bool
{
    if ($href === '' || $href[0] === '#' || preg_match('~[?&](?:' . VIA_PARAM . '|src|utm_source)=~', $href)) {
        return false;
    }
    $basePath = rtrim((string)parse_url($base, PHP_URL_PATH), '/');
    if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $href) || str_starts_with($href, '//')) {
        if ($href !== $base && !preg_match('~^' . preg_quote($base, '~') . '(?:[/?#]|$)~i', $href)) {
            return false;
        }
    } elseif ($href[0] === '/' && $basePath !== '' && !preg_match('~^' . preg_quote($basePath, '~') . '(?:[/?#]|$)~', $href)) {
        return false;                                  // another part of the domain, outside this app
    }
    $path = (string)parse_url($href, PHP_URL_PATH);
    return !preg_match('~\.(?!php$)[a-z0-9]{2,5}$~i', $path);     // pages only: not .zip, .png, .xml ...
}

/**
 * Output filter for a whole page: adds ?via=… to every link that leads to another of our own pages, so the
 * visitor's source survives a look around the site before a scan. Used only when there is something to carry
 * and never for crawlers (page_top), so search engines never see or index tagged addresses.
 */
function carry_source_links(string $html): string
{
    $via = via_token();
    if ($via === '') {
        return $html;
    }
    $base = rtrim((string)cfg('base_url'), '/');
    $out = preg_replace_callback('~(<a\b[^>]*?\bhref=")([^"]*)(")~i', function (array $m) use ($via, $base): string {
        $href = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (!carries_source($href, $base)) {
            return $m[0];
        }
        [$url, $fragment] = array_pad(explode('#', $href, 2), 2, null);
        $url .= (str_contains($url, '?') ? '&' : '?') . VIA_PARAM . '=' . rawurlencode($via);
        return $m[1] . h($url . ($fragment !== null ? '#' . $fragment : '')) . $m[3];
    }, $html);
    return $out ?? $html;                              // a regex failure must never blank a page
}

// ---- Credits ------------------------------------------------------------------------------
//
// Signed-in customers top up any amount; one credit is worth cfg('credit_price_cents') (10 cents
// by default). A redesign costs a number of credits worked out from the size of the page, so a
// long page or a page that matches another page's look costs more than a short one. The price is
// set so that even the most expensive run the code allows (the longest build, both continuations
// and the photo retry) still costs less than what the customer paid. See estimate_credits().

/** Value of one credit, in cents. */
function credit_price_cents(): int
{
    return max(1, (int)(cfg('credit_price_cents') ?: 10));
}

/** Smallest and largest top-up, in cents. */
function topup_limits(): array
{
    $min = max(100, (int)(cfg('topup_min_cents') ?: 500));
    return [$min, max($min, (int)(cfg('topup_max_cents') ?: 50000))];
}

/** Suggested top-up amounts, in cents. */
function topup_presets(): array
{
    [$min, $max] = topup_limits();
    $list = array_values(array_filter((array)(cfg('topup_presets') ?: [1000, 2500, 5000, 10000]), fn($c) => $c >= $min && $c <= $max));
    return $list ?: [$min];
}

/** How many credits a payment of $cents buys. */
function credits_for_cents(int $cents): int
{
    return intdiv(max(0, $cents), credit_price_cents());
}

/** Credits shown as money, e.g. "€2.40". */
function credits_money(int $credits): string
{
    return money($credits * credit_price_cents());
}

/** Old fixed packs, kept so a pack checkout started before the switch to credits is still honoured. */
function pack_defs(): array
{
    return [
        'pack10' => [10, (int)(cfg('price_pack10_cents') ?: 2900)],
        'pack5' => [5, (int)(cfg('price_pack5_cents') ?: 1900)],
    ];
}

/**
 * The size figures a price is worked out from, from extract_content()'s output:
 * characters of page text, number of images, and whether the text is in Cyrillic (more tokens per character).
 */
function page_stats(array $x): array
{
    if (isset($x['stats']) && is_array($x['stats'])) {
        // A page ordered as part of a whole site stores only its size figures.
        return $x['stats'] + ['chars' => 0, 'imgs' => 0, 'nav' => 0, 'cyr' => false];
    }
    $text = (string)($x['text'] ?? '');
    return [
        'chars' => mb_strlen($text),
        'imgs' => count((array)($x['images'] ?? [])),
        'nav' => count((array)($x['nav'] ?? [])),
        'cyr' => (bool)preg_match('/\p{Cyrillic}{3}/u', mb_substr($text, 0, 3000)),
    ];
}

/**
 * Token counts for one redesign run of a page: [expected input, expected output, worst input, worst output].
 * Mirrors generate_redesign(): a brief call, then the build with up to two continuations,
 * and one more build if the first ignored the stock photos. A new version (the free retry)
 * also sends the previous page back, which $retry adds.
 */
function redesign_tokens(array $stats, bool $match, bool $retry = false): array
{
    $perChar = $stats['cyr'] ? 2.4 : 3.6;
    $sheet = 900 + (int)(min(14000, $stats['chars']) / $perChar) + min(30, $stats['imgs']) * 45 + $stats['nav'] * 15;
    $shots = 2 * 1600;
    $stock = 16 * 260;
    $styleRef = $match ? 13000 : 0;
    $previous = $retry ? 17000 : 0;
    $build = (int)(cfg('ai_build_tokens') ?: 32000);

    $briefIn = 1300 + $shots + $sheet;
    $briefOut = 1600;
    $buildIn = 3200 + $shots + $sheet + $briefOut + $stock + $styleRef + $previous;
    // A typical build writes 14-22k tokens; longer pages write more.
    $buildOut = min($build, 14000 + (int)(min(14000, $stats['chars']) / $perChar * 0.9));

    $expIn = $briefIn + (int)($buildIn * 1.15);
    $expOut = $briefOut + (int)($buildOut * 1.15);
    // Worst case: the build hits the length limit three times (input grows with each continuation), twice.
    $worstIn = $briefIn + 2 * (3 * $buildIn + 3 * $build);
    $worstOut = 2000 + 2 * 3 * $build;
    return [$expIn, $expOut, $worstIn, $worstOut];
}

/**
 * Credits a redesign of one page costs: the complete package (the page, the HTML download and one
 * free new version). The price is the highest of:
 *  - the worst case of one run plus a typical new version, plus card fees and a safety margin,
 *  - the typical cost of both runs times the markup (cfg credit_markup, 5 by default),
 *  - the real average cost of recent credit redesigns times 2.5 (so wrong price settings correct themselves),
 *  - the minimum (cfg credit_min_page, 25 credits by default).
 */
function estimate_credits(array $stats, bool $match = false): int
{
    $model = (string)(cfg('ai_model_build') ?: cfg('ai_model'));
    $eurPerUsd = (float)(cfg('usd_to_eur') ?: 0.92);
    [$expIn, $expOut, $worstIn, $worstOut] = redesign_tokens($stats, $match);
    [$rIn, $rOut] = redesign_tokens($stats, $match, true);
    $retries = max(0, (int)(cfg('free_retries') ?? 1));

    $expected = ai_usd($model, $expIn, $expOut) + $retries * ai_usd($model, $rIn, $rOut);
    $worst = ai_usd($model, $worstIn, $worstOut) + $retries * ai_usd($model, $rIn, $rOut);
    $fees = 1 + (float)(cfg('stripe_fee_pct') ?? 1.5) / 100 + (int)(cfg('stripe_fee_fixed_cents') ?? 25) / max(100, topup_limits()[0]);

    $eur = max(
        $worst * $eurPerUsd * $fees * 1.1,
        $expected * $eurPerUsd * max(1.0, (float)(cfg('credit_markup') ?: 5)),
        recent_credit_cost_usd() * $eurPerUsd * 2.5
    );
    $credits = (int)ceil($eur * 100 / credit_price_cents());
    return max((int)(cfg('credit_min_page') ?: 25), $credits);
}

/** Average real AI cost (US dollars) of the last 30 finished credit redesigns, or 0 before there are 5. */
function recent_credit_cost_usd(): float
{
    static $avg = null;
    if ($avg === null) {
        try {
            $rows = db()->query("SELECT ai_usd FROM audits WHERE credit_used = 1 AND redesign_status = 'done' AND ai_usd > 0
                                 ORDER BY id DESC LIMIT 30")->fetchAll(PDO::FETCH_COLUMN);
            $avg = count($rows) >= 5 ? array_sum(array_map('floatval', $rows)) / count($rows) : 0.0;
        } catch (Throwable $e) {
            $avg = 0.0;
        }
    }
    return $avg;
}

/** The price in credits of redesigning a scanned audit. */
function audit_credit_price(array $audit, bool $match = false): int
{
    $x = json_decode((string)($audit['extract'] ?? ''), true) ?: [];
    return estimate_credits(page_stats($x), $match);
}

/** A signed-in user's credit balance. */
function user_credits(int $userId): int
{
    $st = db()->prepare('SELECT credits FROM users WHERE id = ?');
    $st->execute([$userId]);
    return (int)$st->fetchColumn();
}

/** Adds (or with a negative delta, takes) credits, with a line in the history. */
function add_credits(int $userId, int $delta, string $reason, ?int $auditId = null, ?string $session = null): void
{
    db()->prepare('INSERT INTO credit_log (user_id, delta, reason, audit_id, stripe_session, created_at) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$userId, $delta, $reason, $auditId, $session, db_time()]);
    db()->prepare('UPDATE users SET credits = GREATEST(0, credits + ?) WHERE id = ?')->execute([$delta, $userId]);
}

/**
 * Spends credits on a scanned audit: it gets the complete package and its redesign is queued.
 * The price is worked out here, never taken from the form. $styleRef: another of this user's
 * finished redesigns of the same site to match, or 0. Returns false (and spends nothing) if the
 * balance is too low or the audit is already bought.
 */
function spend_credit(array $user, array $audit, int $styleRef = 0, bool $gallery = false): bool
{
    $cost = audit_credit_price($audit, $styleRef > 0);
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $take = $pdo->prepare('UPDATE users SET credits = credits - ? WHERE id = ? AND credits >= ?');
        $take->execute([$cost, $user['id'], $cost]);
        if ($take->rowCount() === 0) {
            $pdo->rollBack();
            return false;
        }
        $st = $pdo->prepare("UPDATE audits SET paid = 1, plan = 'full', credit_used = 1, credit_cost = ?, user_id = COALESCE(user_id, ?),
                             email = COALESCE(email, ?), style_ref = ?, gallery = ?, redesign_status = 'queued'
                             WHERE id = ? AND paid = 0 AND status = 'done'");
        $st->execute([$cost, $user['id'], $user['email'], $styleRef ?: null, $gallery ? 1 : 0, $audit['id']]);
        if ($st->rowCount() === 0) {
            $pdo->rollBack();
            return false;
        }
        $pdo->prepare('INSERT INTO credit_log (user_id, delta, reason, audit_id, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$user['id'], -$cost, 'spend', $audit['id'], db_time()]);
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * Gives the credits back for a credit redesign that failed without ever producing a page,
 * and returns the page to "not bought" so the customer can try again. Safe to call twice.
 */
function refund_failed_credit(int $auditId): void
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT id, user_id, credit_cost FROM audits WHERE id = ? AND credit_used = 1 AND redesign_status = 'failed'
                             AND redesign_html IS NULL AND credit_cost > 0 FOR UPDATE");
        $st->execute([$auditId]);
        $a = $st->fetch();
        if (!$a || !$a['user_id']) {
            $pdo->rollBack();
            return;
        }
        $pdo->prepare("UPDATE audits SET paid = 0, plan = NULL, credit_used = 0, credit_cost = NULL, redesign_status = 'none',
                       redesign_attempts = 0 WHERE id = ?")->execute([$auditId]);
        add_credits((int)$a['user_id'], (int)$a['credit_cost'], 'refund', $auditId);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log('refund_failed_credit: ' . $e->getMessage());
    }
}

/**
 * Other finished redesigns of the same site by this user, newest first, for "match the look".
 * Returns [id => url].
 */
function same_site_redesigns(int $userId, array $audit): array
{
    $host = preg_replace('/^www\./i', '', (string)parse_url((string)$audit['url'], PHP_URL_HOST));
    $st = db()->prepare("SELECT id, url FROM audits WHERE user_id = ? AND id <> ? AND paid = 1 AND redesign_status = 'done'
                         AND redesign_html IS NOT NULL ORDER BY id DESC LIMIT 30");
    $st->execute([$userId, $audit['id']]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        if (strcasecmp((string)preg_replace('/^www\./i', '', (string)parse_url((string)$r['url'], PHP_URL_HOST)), $host) === 0) {
            $out[(int)$r['id']] = (string)$r['url'];
        }
    }
    return $out;
}

/** Validates a "match the look" choice: the id must be one of this user's same-site redesigns. */
function valid_style_ref(?array $user, array $audit, $ref): int
{
    $ref = (int)$ref;
    return ($user && $ref > 0 && isset(same_site_redesigns((int)$user['id'], $audit)[$ref])) ? $ref : 0;
}

// ---- Share links and the public gallery ----------------------------------------------------

/**
 * The public share code for an audit (made the first time it is needed). A share link shows
 * only the scores, never the report or the redesign, so sharing does not give away paid content.
 */
function share_code(array $audit): string
{
    if (!empty($audit['share_code'])) {
        return (string)$audit['share_code'];
    }
    $code = bin2hex(random_bytes(8));
    db()->prepare('UPDATE audits SET share_code = ? WHERE id = ? AND share_code IS NULL')->execute([$code, $audit['id']]);
    $st = db()->prepare('SELECT share_code FROM audits WHERE id = ?');
    $st->execute([$audit['id']]);
    return (string)$st->fetchColumn();
}

function audit_by_share(string $code): ?array
{
    if (!preg_match('/^[a-f0-9]{16}$/', $code)) {
        return null;
    }
    $st = db()->prepare("SELECT * FROM audits WHERE share_code = ? AND status = 'done' AND overall IS NOT NULL");
    $st->execute([$code]);
    return $st->fetch() ?: null;
}

function audit_by_slug(string $slug): ?array
{
    if (!preg_match('/^[a-z0-9-]{3,120}$/', $slug)) {
        return null;
    }
    $st = db()->prepare("SELECT * FROM audits WHERE gallery_slug = ? AND gallery_state = 'public'");
    $st->execute([$slug]);
    return $st->fetch() ?: null;
}

/** A readable, unique address for a gallery example: example-com, example-com-2, … */
function gallery_slug_for(array $audit): string
{
    if (!empty($audit['gallery_slug'])) {
        return (string)$audit['gallery_slug'];
    }
    $p = parse_url((string)$audit['url']);
    $base = preg_replace('/^www\./i', '', (string)($p['host'] ?? 'site')) . rtrim((string)($p['path'] ?? ''), '/');
    $base = trim(substr(strtolower((string)preg_replace('/[^a-z0-9]+/i', '-', $base)), 0, 100), '-') ?: 'example';
    $slug = $base;
    for ($i = 2; ; $i++) {
        $st = db()->prepare('SELECT COUNT(*) FROM audits WHERE gallery_slug = ? AND id <> ?');
        $st->execute([$slug, $audit['id']]);
        if ((int)$st->fetchColumn() === 0) {
            return $slug;
        }
        $slug = $base . '-' . $i;
    }
}

/** The design score of an audit, or null when the free scan made no design review. */
function design_score(array $audit): ?int
{
    $d = json_decode((string)($audit['design'] ?? ''), true);
    return is_array($d) && isset($d['score']) ? (int)$d['score'] : null;
}
