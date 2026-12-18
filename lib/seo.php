<?php
declare(strict_types=1);
// Search engines, AI search and link previews: page addresses per language, <head> tags, structured data,
// which pages may be indexed, where visitors come from, page-view counts and IndexNow notifications.

// ---- Addresses per language ----------------------------------------------------------------
//
// The default language (config default_lang) lives at the plain address; the other language adds ?lang=xx.
// Visitors without a language cookie (search engines included) always get the default language at the
// plain address, so every address shows one language and each page has one canonical address per language.

function seo_default_lang(): string
{
    $d = (string)cfg('default_lang');
    return isset(available_langs()[$d]) ? $d : 'en';
}

/** Absolute address of a public page in a language. $path is relative to base_url, e.g. '/examples.php'. */
function seo_url(string $path, array $query = [], ?string $lang = null): string
{
    $lang ??= lang();
    unset($query['lang']);
    if ($lang !== seo_default_lang()) {
        $query['lang'] = $lang;
    }
    $q = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    return rtrim((string)cfg('base_url'), '/') . $path . ($q !== '' ? '?' . $q : '');
}

/** The landing page about AI redesign has its own address in each language. */
function seo_landing_url(?string $lang = null): string
{
    $lang ??= lang();
    return rtrim((string)cfg('base_url'), '/') . ($lang === 'bg' ? '/ai-redizain-na-sait' : '/ai-website-redesign');
}

/** Language versions of the current page: [lang => absolute url]. Pages set this before page_top(). */
function seo_alternates(?array $set = null): array
{
    static $alt = [];
    if ($set !== null) {
        $alt = $set;
    }
    return $alt;
}

/** Alternates for a page that uses seo_url(). */
function seo_alternates_for(string $path, array $query = []): array
{
    $out = [];
    foreach (array_keys(available_langs()) as $l) {
        $out[$l] = seo_url($path, $query, $l);
    }
    return seo_alternates($out);
}

// ---- What may be indexed ---------------------------------------------------------------------

/** Scripts whose pages are public marketing pages. Everything else is sent with noindex. */
function seo_indexable_script(): bool
{
    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    return in_array($script, ['index.php', 'examples.php', 'example.php', 'redesign.php', 'terms.php', 'privacy.php'], true);
}

/** Sent from bootstrap for every web request: private pages say noindex even if someone links to them. */
function seo_robots_header(): void
{
    if (PHP_SAPI === 'cli' || headers_sent() || seo_indexable_script()) {
        return;
    }
    header('X-Robots-Tag: noindex, nofollow');
}

// ---- <head> --------------------------------------------------------------------------------

/**
 * Description, canonical, hreflang, Open Graph, X card and JSON-LD for a public page.
 * $o: desc, canonical, image, image_w, image_h, type (website|article), title (for og), jsonld (list of arrays), noindex.
 */
function seo_head(array $o): string
{
    $title = (string)($o['title'] ?? '');
    $desc = (string)($o['desc'] ?? '');
    $canon = (string)($o['canonical'] ?? '');
    $img = (string)($o['image'] ?? '');
    $locale = ['en' => 'en_GB', 'bg' => 'bg_BG'];
    $h = '';
    if (!empty($o['noindex'])) {
        $h .= '<meta name="robots" content="noindex">';
    }
    if ($desc !== '') {
        $h .= '<meta name="description" content="' . h($desc) . '">';
    }
    if ($canon !== '') {
        $h .= '<link rel="canonical" href="' . h($canon) . '">';
    }
    $alt = seo_alternates();
    if ($alt && empty($o['noindex'])) {
        foreach ($alt as $l => $u) {
            $h .= '<link rel="alternate" hreflang="' . h($l) . '" href="' . h($u) . '">';
        }
        $def = $alt[seo_default_lang()] ?? reset($alt);
        $h .= '<link rel="alternate" hreflang="x-default" href="' . h($def) . '">';
    }
    $h .= '<meta property="og:site_name" content="' . h((string)cfg('site_name')) . '">'
        . '<meta property="og:type" content="' . h((string)($o['type'] ?? 'website')) . '">'
        . '<meta property="og:locale" content="' . h($locale[lang()] ?? 'en_GB') . '">';
    foreach (array_keys($alt) as $l) {
        if ($l !== lang() && isset($locale[$l])) {
            $h .= '<meta property="og:locale:alternate" content="' . $locale[$l] . '">';
        }
    }
    if ($title !== '') {
        $h .= '<meta property="og:title" content="' . h($title) . '"><meta name="twitter:title" content="' . h($title) . '">';
    }
    if ($desc !== '') {
        $h .= '<meta property="og:description" content="' . h($desc) . '"><meta name="twitter:description" content="' . h($desc) . '">';
    }
    if ($canon !== '') {
        $h .= '<meta property="og:url" content="' . h($canon) . '">';
    }
    if ($img !== '') {
        $h .= '<meta property="og:image" content="' . h($img) . '"><meta name="twitter:image" content="' . h($img) . '">';
        if (!empty($o['image_w'])) {
            $h .= '<meta property="og:image:width" content="' . (int)$o['image_w'] . '"><meta property="og:image:height" content="' . (int)$o['image_h'] . '">';
        }
        if (!empty($o['image_alt'])) {
            $h .= '<meta property="og:image:alt" content="' . h((string)$o['image_alt']) . '">';
        }
        $h .= '<meta name="twitter:card" content="summary_large_image">';
    }
    foreach ((array)($o['jsonld'] ?? []) as $data) {
        $h .= seo_jsonld($data);
    }
    return $h;
}

/** One JSON-LD block. Escaped so text from a page can never close the script tag. */
function seo_jsonld(array $data): string
{
    $json = json_encode(['@context' => 'https://schema.org'] + $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    return $json ? '<script type="application/ld+json">' . $json . '</script>' : '';
}

/** The business behind the site, from the configuration only (no invented details). */
function seo_org(): array
{
    $org = [
        '@type' => 'Organization',
        '@id' => rtrim((string)cfg('base_url'), '/') . '/#org',
        'name' => (string)cfg('site_name'),
        'url' => seo_url('/', [], seo_default_lang()),
        'logo' => rtrim((string)cfg('base_url'), '/') . '/img/logo.png',
    ];
    if ((string)cfg('upsell_email') !== '') {
        $org['email'] = (string)cfg('upsell_email');
    }
    // The legal seller, only when it is filled in config (business => name, address).
    $b = (array)(cfg('business') ?? []);
    if (trim((string)($b['name'] ?? '')) !== '') {
        $org['legalName'] = trim((string)$b['name']);
    }
    if (trim((string)($b['address'] ?? '')) !== '') {
        $org['address'] = trim((string)$b['address']);
    }
    $same = array_values(array_filter((array)(cfg('same_as') ?? [])));
    if ($same) {
        $org['sameAs'] = $same;
    }
    return $org;
}

/** The product: what it is, what it costs, which languages. Prices come from the configuration. */
function seo_app(): array
{
    $cur = strtoupper((string)(cfg('currency') ?: 'eur'));
    $offer = fn(string $name, int $cents, string $desc) => ['@type' => 'Offer', 'name' => $name, 'price' => number_format($cents / 100, 2, '.', ''),
        'priceCurrency' => $cur, 'description' => $desc, 'url' => seo_url('/', [], lang()) . '#pricing'];
    return [
        '@type' => 'WebApplication',
        '@id' => rtrim((string)cfg('base_url'), '/') . '/#app',
        'name' => (string)cfg('site_name'),
        'url' => seo_url('/'),
        'description' => t('seo.app.desc'),
        'applicationCategory' => 'DesignApplication',
        'operatingSystem' => 'Any (web browser)',
        'browserRequirements' => 'Requires a modern web browser',
        'inLanguage' => array_keys(available_langs()),
        'isAccessibleForFree' => true,
        'featureList' => array_map(fn($i) => t("seo.feat{$i}"), [1, 2, 3, 4, 5, 6]),
        'offers' => [
            $offer(t('seo.offer.free'), 0, t('seo.offer.free_d')),
            $offer(t('home.plan2.t'), plan_price('preview'), t('seo.offer.preview_d')),
            $offer(t('home.plan3.t'), plan_price('full'), t('seo.offer.full_d')),
        ],
        'publisher' => ['@id' => rtrim((string)cfg('base_url'), '/') . '/#org'],
    ];
}

/** BreadcrumbList from [name => url] pairs. */
function seo_breadcrumbs(array $items): array
{
    $list = [];
    $i = 1;
    foreach ($items as $name => $url) {
        $list[] = ['@type' => 'ListItem', 'position' => $i++, 'name' => (string)$name, 'item' => $url];
    }
    return ['@type' => 'BreadcrumbList', 'itemListElement' => $list];
}

/** FAQPage from visible question/answer pairs. Only for FAQs that are shown on the page. */
function seo_faq(array $pairs): array
{
    $q = [];
    foreach ($pairs as [$question, $answer]) {
        $q[] = ['@type' => 'Question', 'name' => $question, 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $answer]];
    }
    return ['@type' => 'FAQPage', 'mainEntity' => $q];
}

// ---- Where visitors come from -----------------------------------------------------------------

/**
 * Sorts a visit source (from current_source()) into a channel and a group:
 * ['Google', 'Search'], ['ChatGPT', 'AI assistants'], ['LinkedIn', 'Social'], ['outreach', 'Campaigns'], ['Direct', 'Direct'].
 * AI services only show up when they pass a referrer or tag the link (ChatGPT adds utm_source=chatgpt.com); many do not.
 */
function source_channel(string $src): array
{
    $s = strtolower(trim($src));
    if ($s === '' || $s === 'direct' || $s === 'unknown') {
        return ['Direct', 'Direct'];
    }
    $host = str_starts_with($s, 'ref:') ? substr($s, 4) : $s;
    $map = [
        // AI assistants first: some live on search engines' domains (gemini.google.com, copilot.microsoft.com).
        ['~(^|\.)(chatgpt\.com|chat\.openai\.com|openai)$~', 'ChatGPT', 'AI assistants'],
        ['~(^|\.)perplexity(\.ai)?$~', 'Perplexity', 'AI assistants'],
        ['~(^|\.)claude(\.ai)?$~', 'Claude', 'AI assistants'],
        ['~(^|\.)gemini(\.google\.com)?$|^bard\.google\.com$~', 'Gemini', 'AI assistants'],
        ['~(^|\.)copilot(\.microsoft\.com)?$~', 'Copilot', 'AI assistants'],
        ['~(^|\.)(you\.com|phind\.com|kagi\.com)$~', 'Other AI search', 'AI assistants'],
        ['~(^|\.)google(\.[a-z.]+)?$~', 'Google', 'Search'],
        ['~(^|\.)bing(\.com)?$~', 'Bing', 'Search'],
        ['~(^|\.)(duckduckgo\.com|search\.yahoo\.com|yandex\.[a-z]+|ecosia\.org|search\.brave\.com|startpage\.com)$~', 'Other search', 'Search'],
        ['~(^|\.)(linkedin\.com|lnkd\.in|linkedin)$~', 'LinkedIn', 'Social'],
        ['~(^|\.)(facebook\.com|fb\.com|fb\.me|facebook|fb|instagram\.com|instagram|messenger\.com)$~', 'Facebook / Instagram', 'Social'],
        ['~(^|\.)(youtube\.com|youtu\.be|youtube)$~', 'YouTube', 'Social'],
        ['~(^|\.)(reddit\.com|reddit)$~', 'Reddit', 'Social'],
        ['~(^|\.)(x\.com|twitter\.com|t\.co|twitter)$~', 'X', 'Social'],
        ['~(^|\.)(viber\.com|whatsapp\.com|t\.me|telegram\.org)$~', 'Messaging apps', 'Social'],
    ];
    foreach ($map as [$re, $name, $group]) {
        if (preg_match($re, $host)) {
            return [$name, $group];
        }
    }
    if (str_starts_with($s, 'ref:')) {
        return [$host, 'Other sites'];
    }
    return [$s, 'Campaigns'];
}

/** True for crawlers, link-preview fetchers and scripts, so page-view counts are about people. */
function is_bot_ua(?string $ua = null): bool
{
    $ua ??= (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    return $ua === '' || (bool)preg_match('~bot|crawl|spider|slurp|fetch|preview|scan|lighthouse|pagespeed|headless|curl|wget|python|httpclient|okhttp|java/|go-http|facebookexternalhit|whatsapp|telegram|discord|embedly|quora link|bitlybot|vkshare|skype|monitor|uptime~i', $ua);
}

/** Counts one view of a public page per day, path and channel. No cookies and nothing about the visitor is stored. */
function seo_track_view(string $page): void
{
    if (PHP_SAPI === 'cli' || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || is_bot_ua()) {
        return;
    }
    // Moving between our own pages is not a new visit from anywhere.
    $ref = (string)parse_url((string)($_SERVER['HTTP_REFERER'] ?? ''), PHP_URL_HOST);
    $own = (string)parse_url((string)cfg('base_url'), PHP_URL_HOST);
    // A link that carries ?via= is one of our own (see carry_source_links): the arrival was already counted.
    $internal = carried_visit()
        || ($ref !== '' && strcasecmp($ref, $own) === 0 && empty($_GET['src']) && empty($_GET['utm_source']));
    $tags = visit_tags();
    $channel = $internal ? 'internal' : $tags['source'];
    try {
        db()->prepare('INSERT INTO pageviews (day, page, source, lang, n) VALUES (CURDATE(), ?, ?, ?, 1) ON DUPLICATE KEY UPDATE n = n + 1')
            ->execute([mb_substr($page, 0, 80), mb_substr($channel, 0, 40), lang()]);
        // Arrivals from a tagged campaign link are also counted per campaign and post, for Admin → per-post figures.
        if (!$internal && ($tags['campaign'] !== '' || $tags['content'] !== '')) {
            db()->prepare('INSERT INTO campaign_views (day, source, campaign, content, n) VALUES (CURDATE(), ?, ?, ?, 1) ON DUPLICATE KEY UPDATE n = n + 1')
                ->execute([$tags['source'], $tags['campaign'], $tags['content']]);
        }
    } catch (Throwable $e) {
        // Counting is best-effort; it never breaks a page.
    }
}

// ---- IndexNow (Bing, Yandex, Seznam, Naver…): tells them a public page is new or changed --------

/** The site's IndexNow key, made once and kept in meta. It is served at {base_url}/{key}.txt. */
function indexnow_key(): string
{
    $k = (string)(meta_get('indexnow_key') ?? '');
    if (!preg_match('/^[a-f0-9]{32}$/', $k)) {
        $k = bin2hex(random_bytes(16));
        meta_set('indexnow_key', $k);
    }
    return $k;
}

/** Queues public addresses (both languages) for IndexNow. Sent by the worker in one batch. */
function indexnow_queue(array $urls): void
{
    if (cfg('indexnow') === false) {
        return;
    }
    $st = db()->prepare("INSERT IGNORE INTO seo_pings (url, state, created_at) VALUES (?, 'queued', NOW())");
    foreach (array_unique($urls) as $u) {
        if (preg_match('~^https://~', $u)) {
            $st->execute([mb_substr($u, 0, 500)]);
        }
    }
}

/** Every language version of a gallery example, plus the gallery list itself. */
function indexnow_queue_example(string $param, string $slug): void
{
    $urls = [];
    foreach (array_keys(available_langs()) as $l) {
        $urls[] = seo_url('/example.php', [$param => $slug], $l);
        $urls[] = seo_url('/examples.php', [], $l);
    }
    indexnow_queue($urls);
}

/** Sends queued addresses (cron). Returns a short status line or '' when nothing was waiting. */
function indexnow_send(): string
{
    $rows = db()->query("SELECT id, url FROM seo_pings WHERE state IN ('queued','retry') AND (next_at IS NULL OR next_at <= NOW()) ORDER BY id LIMIT 100")->fetchAll();
    if (!$rows) {
        return '';
    }
    $host = (string)parse_url((string)cfg('base_url'), PHP_URL_HOST);
    $key = indexnow_key();
    $body = json_encode([
        'host' => $host,
        'key' => $key,
        'keyLocation' => rtrim((string)cfg('base_url'), '/') . '/' . $key . '.txt',
        'urlList' => array_column($rows, 'url'),
    ], JSON_UNESCAPED_SLASHES);
    $ch = curl_init('https://api.indexnow.org/indexnow');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=utf-8']]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    $ids = implode(',', array_map('intval', array_column($rows, 'id')));
    if ($code === 200 || $code === 202) {
        db()->exec("UPDATE seo_pings SET state = 'sent', sent_at = NOW(), result = '{$code}' WHERE id IN ({$ids})");
        return 'IndexNow: sent ' . count($rows) . " address(es), HTTP {$code}.";
    }
    $why = mb_substr($err !== '' ? $err : ('HTTP ' . $code . ' ' . trim(strip_tags((string)$resp))), 0, 200);
    // 4xx other than 429 will not get better by retrying (bad key or address); others retry with a growing pause, three times.
    $final = $code >= 400 && $code < 500 && $code !== 429;
    // MySQL applies the assignments left to right, so state and next_at read the old tries.
    $st = db()->prepare("UPDATE seo_pings SET result = ?, state = IF(? OR tries + 1 >= 3, 'failed', 'retry'),
        next_at = NOW() + INTERVAL (30 * (tries + 1)) MINUTE, tries = tries + 1 WHERE id IN ({$ids})");
    $st->execute([$why, $final ? 1 : 0]);
    return 'IndexNow failed: ' . $why;
}
