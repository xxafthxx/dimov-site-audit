<?php
require_once __DIR__ . '/site.php';
// A finished whole-site order as one website: the pack (ZIP) with working links between the
// pages, and the full-site preview (sitepreview.php + sitepage.php), where clicking a menu link
// in one redesigned page opens the redesigned version of that page.

/**
 * The finished pages of a site, homepage first: list of
 * ['key' => 'about', 'file' => 'about.html', 'path' => '/about', 'title' => …, 'locked' => bool, 'html' => …,
 *  'audit' => row, 'versions' => [['v' => 1, 'id' => 'a12' | 'r5', 'html' => …, 'locked' => bool, 'time' => …, 'audit' => row], …], 'def' => v].
 * Complete-package pages only, unless $withPreview: then the live-preview tier's pages are included too,
 * marked 'locked' (the viewer shows them protected and watermarked; they never go into a download).
 * A page made more than once (bought again, or revised with a comment) has all its designs as versions,
 * oldest first; the newest is shown by default. The public gallery shows one version: the newest approved one.
 */
function site_pack_pages(int $siteId, bool $publicOnly = false, bool $withPreview = false): array
{
    // For the public gallery, only complete pages whose owner agreed to be shown and that were not taken down.
    $plans = ($withPreview && !$publicOnly) ? '' : " AND (plan IS NULL OR plan = 'full')";
    $st = db()->prepare("SELECT * FROM audits WHERE site_id = ? AND paid = 1{$plans} AND redesign_status = 'done'
                         AND redesign_html IS NOT NULL" . ($publicOnly ? " AND gallery = 1 AND (gallery_state IS NULL OR gallery_state <> 'hidden')" : '') . ' ORDER BY id');
    $st->execute([$siteId]);
    $groups = [];
    foreach ($st->fetchAll() as $a) {
        $u = site_norm((string)$a['url'], site_host((string)$a['url'])) ?: (string)$a['url'];
        $u = (string)preg_replace('~^(https?://)www\.~i', '$1', $u);
        $groups[$u][] = $a;
    }
    // Earlier designs that a revision replaced (not shown in the public gallery).
    $old = [];
    if (!$publicOnly && $groups) {
        $ids = array_merge(...array_map(fn($g) => array_map(fn($a) => (int)$a['id'], $g), array_values($groups)));
        $q = db()->query('SELECT id, audit_id, html, created_at FROM redesign_versions WHERE audit_id IN (' . implode(',', $ids) . ') ORDER BY id');
        foreach ($q->fetchAll() as $r) {
            $old[(int)$r['audit_id']][] = $r;
        }
    }
    $pages = [];
    foreach ($groups as $list) {
        $vs = [];
        foreach ($list as $a) {
            $locked = audit_plan($a) !== 'full';
            foreach ($old[(int)$a['id']] ?? [] as $r) {
                $vs[] = ['id' => 'r' . $r['id'], 'html' => (string)$r['html'], 'locked' => $locked, 'time' => (string)$r['created_at'], 'audit' => $a];
            }
            $vs[] = ['id' => 'a' . $a['id'], 'html' => (string)$a['redesign_html'], 'locked' => $locked,
                'time' => (string)($a['redesign_started'] ?: $a['created_at']), 'audit' => $a];
        }
        usort($vs, fn($x, $y) => [$x['time'], $x['id'][0] === 'a', (int)substr($x['id'], 1)] <=> [$y['time'], $y['id'][0] === 'a', (int)substr($y['id'], 1)]);
        if ($publicOnly) {
            $vs = [end($vs)];
        }
        foreach ($vs as $i => &$v) {
            $v['v'] = $i + 1;
        }
        unset($v);
        $def = end($vs);
        $pages[] = ['versions' => $vs, 'def' => $def['v'], 'html' => $def['html'], 'locked' => $def['locked'], 'audit' => $def['audit'],
            'first' => (int)$list[0]['id']];
    }
    // Homepage first, then the order the pages were first made in.
    usort($pages, fn($a, $b) => [(string)(parse_url($a['audit']['url'], PHP_URL_PATH) ?: '/') !== '/', $a['first']]
        <=> [(string)(parse_url($b['audit']['url'], PHP_URL_PATH) ?: '/') !== '/', $b['first']]);
    $used = [];
    foreach ($pages as &$pg) {
        $path = (string)(parse_url($pg['audit']['url'], PHP_URL_PATH) ?: '/');
        $base = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower(rawurldecode(trim($path, '/')))), '-');
        $base = $base === '' ? 'index' : substr($base, 0, 60);
        $key = $base;
        for ($i = 2; isset($used[$key]); $i++) {
            $key = $base . '-' . $i;
        }
        $used[$key] = true;
        $title = '';
        if (preg_match('~<title[^>]*>(.*?)</title>~is', $pg['html'], $m)) {
            $title = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        $pg = ['key' => $key, 'file' => $key . '.html', 'path' => $path, 'title' => mb_substr($title, 0, 90)] + $pg;
    }
    unset($pg);
    return $pages;
}

/** One version of a page (by number), or the page's default version. */
function site_page_version(array $page, int $v): array
{
    foreach ($page['versions'] as $ver) {
        if ($ver['v'] === $v) {
            return $ver;
        }
    }
    return $page['versions'][$page['def'] - 1];
}

/**
 * Points every link to another page of the order at that page's new version: $href(key) gives the
 * new address. Links to pages that were not redesigned stay as they are; in the preview they open
 * in a new tab ($external = true). Returns the changed HTML.
 */
function site_rewrite_links(string $html, string $pageUrl, array $pages, callable $href, bool $external = false): string
{
    $host = site_host($pageUrl);
    $map = [];
    foreach ($pages as $p) {
        $n = site_norm((string)$p['audit']['url'], $host);
        if ($n !== '') {
            $map[$n] = $p['key'];
            // The same page with or without "www.".
            $map[(string)preg_replace('~^(https?://)www\.~i', '$1', $n)] = $p['key'];
        }
    }
    return (string)preg_replace_callback('~<a\b[^>]*>~i', function ($m) use ($pageUrl, $host, $map, $href, $external) {
        $tag = $m[0];
        if (!preg_match('~\shref\s*=\s*(["\'])(.*?)\1~is', $tag, $hm)) {
            return $tag;
        }
        $raw = html_entity_decode($hm[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($raw === '' || $raw[0] === '#' || preg_match('~^(mailto|tel|javascript|data|sms):~i', $raw)) {
            return $tag;
        }
        $abs = absolute_url($raw, $pageUrl);
        $frag = strpos($abs, '#') !== false ? substr($abs, strpos($abs, '#')) : '';
        $n = site_norm($abs, $host);
        $n2 = (string)preg_replace('~^(https?://)www\.~i', '$1', $n);
        $key = $map[$n] ?? $map[$n2] ?? null;
        if ($key !== null) {
            $tag = str_replace($hm[0], ' href="' . htmlspecialchars($href($key) . $frag, ENT_QUOTES, 'UTF-8') . '"', $tag);
            return (string)preg_replace('~\s(target|rel)\s*=\s*(["\']).*?\2~is', '', $tag);
        }
        if ($external && preg_match('~^https?://~i', $abs)) {
            $tag = (string)preg_replace('~\s(target|rel)\s*=\s*(["\']).*?\2~is', '', $tag);
            return substr($tag, 0, -1) . ' target="_blank" rel="noopener noreferrer">';
        }
        return $tag;
    }, $html);
}

/** The private key that opens the full-site preview without signing in (made the first time it is needed). */
function site_share_key(array $scan, bool $renew = false): string
{
    if (!$renew && preg_match('/^[a-f0-9]{32}$/', (string)($scan['share_key'] ?? ''))) {
        return (string)$scan['share_key'];
    }
    $key = bin2hex(random_bytes(16));
    db()->prepare('UPDATE site_scans SET share_key = ? WHERE id = ?')->execute([$key, $scan['id']]);
    return $key;
}

/** A site order opened by its preview key, or null. */
function site_by_share(int $id, string $key): ?array
{
    if (!preg_match('/^[a-f0-9]{32}$/', $key)) {
        return null;
    }
    $st = db()->prepare("SELECT * FROM site_scans WHERE id = ? AND status IN ('ordered','finished')");
    $st->execute([$id]);
    $s = $st->fetch();
    return ($s && hash_equals((string)($s['share_key'] ?? ''), $key)) ? $s : null;
}

/**
 * Sends the pack: every finished page as an HTML file with working links between them (the homepage
 * as index.html), the design tokens, and a short read-me. Scripts stay switched off in every file.
 */
function send_site_pack(array $scan): bool
{
    if (!class_exists('ZipArchive')) {
        return false;
    }
    $pages = site_pack_pages((int)$scan['id']);
    if (!$pages) {
        return false;
    }
    $host = site_host((string)$scan['url']);
    $tmp = tempnam(sys_get_temp_dir(), 'site');
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::OVERWRITE);
    $list = '';
    foreach ($pages as $p) {
        lang((string)($p['audit']['lang'] ?? '') ?: null);
        $a = $p['audit'];
        $a['redesign_html'] = site_rewrite_links((string)$p['html'], (string)$a['url'], $pages, fn($k) => $k . '.html');
        $zip->addFromString($p['file'], redesign_for_download($a));
        $list .= str_pad($p['file'], 34) . $p['path'] . "\n";
    }
    $zip->addFromString('tokens.css', tokens_css($pages[0]['audit']));
    $zip->addFromString('README.txt', "Redesign concept for {$host}\nMade by " . cfg('site_name') . ' on ' . date('Y-m-d') . ".\n\n"
        . "Open index.html in a browser. Menu links between the redesigned pages work offline;\n"
        . "links to pages that were not redesigned go to the original site.\n"
        . "Photos load from their original addresses, so an internet connection is needed to see them.\n"
        . "tokens.css holds the colours, fonts and spacing as CSS variables for developers.\n\nPages:\n" . $list);
    $zip->close();
    $name = preg_replace('/[^a-z0-9.-]+/i', '-', $host) . '-redesign.zip';
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($tmp));
    header('Cache-Control: private, no-store');
    readfile($tmp);
    @unlink($tmp);
    return true;
}

/**
 * Sites where a user has two or more different finished pages (any paid tier), bought page by page or in a
 * whole-site order: [host => ['n' => pages, 'full' => complete-package pages, 'site' => site id or 0, 'url' => an address]].
 */
function site_groups(int $userId): array
{
    $st = db()->prepare("SELECT id, url, site_id, plan, paid FROM audits WHERE user_id = ? AND paid = 1
                         AND redesign_status = 'done' AND redesign_html IS NOT NULL ORDER BY id");
    $st->execute([$userId]);
    $out = [];
    $seen = [];
    foreach ($st->fetchAll() as $a) {
        $host = site_host((string)$a['url']);
        $out[$host] ??= ['n' => 0, 'full' => 0, 'site' => 0, 'url' => (string)$a['url']];
        // Count each page once, even if it was redesigned again.
        $u = (string)preg_replace('~^(https?://)www\.~i', '$1', site_norm((string)$a['url'], $host) ?: (string)$a['url']);
        if (!isset($seen[$u])) {
            $seen[$u] = true;
            $out[$host]['n']++;
        }
        if (audit_plan($a) === 'full') {
            $out[$host]['full']++;
        }
        if ($a['site_id']) {
            $out[$host]['site'] = max($out[$host]['site'], (int)$a['site_id']);
        }
    }
    return array_filter($out, fn($g) => $g['n'] >= 2);
}

/**
 * Puts every finished complete-package redesign of one site by this user into one group, so it can be
 * previewed as a website and downloaded as a pack. Uses the site's existing order if there is one,
 * otherwise makes a finished one. Returns its id, or 0.
 */
function site_group_make(array $user, string $host): int
{
    $groups = site_groups((int)$user['id']);
    if (!isset($groups[$host])) {
        return 0;
    }
    $g = $groups[$host];
    $siteId = $g['site'];
    if (!$siteId) {
        $p = parse_url($g['url']);
        db()->prepare("INSERT INTO site_scans (user_id, url, status, created_at, ordered_at) VALUES (?, ?, 'finished', ?, ?)")
            ->execute([$user['id'], strtolower($p['scheme'] . '://' . $p['host']) . '/', db_time(), db_time()]);
        $siteId = (int)db()->lastInsertId();
    }
    $st = db()->prepare("SELECT id, url FROM audits WHERE user_id = ? AND site_id IS NULL AND paid = 1
                         AND redesign_status = 'done' AND redesign_html IS NOT NULL");
    $st->execute([$user['id']]);
    $set = db()->prepare('UPDATE audits SET site_id = ? WHERE id = ? AND site_id IS NULL');
    foreach ($st->fetchAll() as $a) {
        if (site_host((string)$a['url']) === $host) {
            $set->execute([$siteId, $a['id']]);
        }
    }
    return $siteId;
}

/**
 * Puts a finished, paid page of a signed-in customer into its website group at once, so pages bought
 * separately become one site with working links between them in the viewer. Uses the newest whole-site
 * order or group for the same domain, or starts a new group. Returns the site id, or 0.
 */
function site_attach(array $audit): int
{
    if (empty($audit['user_id']) || !empty($audit['site_id']) || empty($audit['paid'])) {
        return (int)($audit['site_id'] ?? 0);
    }
    $host = site_host((string)$audit['url']);
    if ($host === '') {
        return 0;
    }
    $siteId = 0;
    $st = db()->prepare("SELECT id, url FROM site_scans WHERE user_id = ? AND status IN ('ordered','finished') ORDER BY id DESC");
    $st->execute([$audit['user_id']]);
    foreach ($st->fetchAll() as $s) {
        if (site_host((string)$s['url']) === $host) {
            $siteId = (int)$s['id'];
            break;
        }
    }
    if (!$siteId) {
        $p = parse_url((string)$audit['url']);
        db()->prepare("INSERT INTO site_scans (user_id, url, status, created_at, ordered_at) VALUES (?, ?, 'finished', ?, ?)")
            ->execute([$audit['user_id'], strtolower(($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? $host)) . '/', db_time(), db_time()]);
        $siteId = (int)db()->lastInsertId();
    }
    db()->prepare('UPDATE audits SET site_id = ? WHERE id = ? AND site_id IS NULL')->execute([$siteId, $audit['id']]);
    return $siteId;
}

/** Pages of a site that the viewer shows (both tiers), and how many of them are different pages. */
function site_view_count(int $siteId): int
{
    return count(site_pack_pages($siteId, false, true));
}

// ---- A whole site in the public gallery --------------------------------------------------------

/** A whole site published to the gallery, by its slug, or null. */
function site_by_gallery(string $slug): ?array
{
    if (!preg_match('/^[a-z0-9-]{3,120}$/', $slug)) {
        return null;
    }
    $st = db()->prepare("SELECT * FROM site_scans WHERE gallery_slug = ? AND gallery_state = 'public'");
    $st->execute([$slug]);
    return $st->fetch() ?: null;
}

/** The gallery address name for a whole site: its host, made unique. */
function site_gallery_slug(array $scan): string
{
    if (!empty($scan['gallery_slug'])) {
        return (string)$scan['gallery_slug'];
    }
    $base = trim(substr((string)preg_replace('/[^a-z0-9]+/', '-', site_host((string)$scan['url'])), 0, 100), '-') . '-site';
    $slug = $base;
    for ($i = 2; ; $i++) {
        $st = db()->prepare('SELECT COUNT(*) FROM site_scans WHERE gallery_slug = ? AND id <> ?');
        $st->execute([$slug, $scan['id']]);
        if ((int)$st->fetchColumn() === 0) {
            return $slug;
        }
        $slug = $base . '-' . $i;
    }
}

/**
 * Publishes a whole site to the gallery: the site page goes public at once, and every finished page whose
 * owner agreed (or all of them, with $override) is queued for its before/after pictures, which cron takes
 * a few at a time. Returns the number of pages queued.
 */
function site_gallery_publish(array $scan, string $label, bool $override): int
{
    if ($override) {
        db()->prepare("UPDATE audits SET gallery = 1 WHERE site_id = ? AND paid = 1 AND redesign_status = 'done'")->execute([$scan['id']]);
    }
    $slug = site_gallery_slug($scan);
    db()->prepare("UPDATE site_scans SET gallery_state = 'public', gallery_slug = ?, gallery_label = ?, gallery_at = COALESCE(gallery_at, NOW()) WHERE id = ?")
        ->execute([$slug, $label !== '' ? $label : null, $scan['id']]);
    try {
        indexnow_queue_example('site', $slug);
    } catch (Throwable $e) {
        error_log('IndexNow queue: ' . $e->getMessage());
    }
    $st = db()->prepare("UPDATE audits SET gallery_state = 'queued', gallery_at = NOW(), gallery_tries = 0, gallery_error = NULL, gallery_label = COALESCE(gallery_label, ?)
                         WHERE site_id = ? AND gallery = 1 AND paid = 1 AND (plan IS NULL OR plan = 'full') AND redesign_status = 'done'
                         AND (gallery_state IS NULL OR gallery_state IN ('hidden', 'failed', 'queued'))");
    $st->execute([$label !== '' ? $label : null, $scan['id']]);
    return $st->rowCount();
}

/** Takes a whole site and all its pages out of the gallery. */
function site_gallery_hide(int $siteId): void
{
    db()->prepare("UPDATE site_scans SET gallery_state = 'hidden' WHERE id = ?")->execute([$siteId]);
    db()->prepare("UPDATE audits SET gallery_state = 'hidden' WHERE site_id = ? AND gallery_state IS NOT NULL")->execute([$siteId]);
}
