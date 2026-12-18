<?php
// Whole-site orders: find a site's pages, price each one, and order redesigns of the chosen pages.

/** Largest number of pages one site scan lists. */
function site_max_pages(): int
{
    return max(5, min(200, (int)(cfg('site_max_pages') ?: 50)));
}

/** Host without "www.", lower case, for comparing addresses on the same site. */
function site_host(string $url): string
{
    return strtolower((string)preg_replace('/^www\./i', '', (string)parse_url($url, PHP_URL_HOST)));
}

/**
 * An address in one standard form, or '' if it is not a page worth listing:
 * another site, a file (PDF, image, archive), a feed, an admin, cart or account page, or an address with a query.
 */
function site_norm(string $url, string $host): string
{
    $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $url = (string)preg_replace('/#.*$/', '', $url);
    $p = parse_url($url);
    if (!$p || empty($p['host']) || !in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true) || isset($p['query'])) {
        return '';
    }
    if (strtolower((string)preg_replace('/^www\./i', '', $p['host'])) !== $host || isset($p['port']) || isset($p['user'])) {
        return '';
    }
    $path = $p['path'] ?? '/';
    if (preg_match('~\.(pdf|jpe?g|png|gif|webp|svg|avif|zip|rar|7z|docx?|xlsx?|pptx?|mp[34]|mov|avi|css|js|json|xml|txt|ics|woff2?|ttf)$~i', $path)
        || preg_match('~/(wp-admin|wp-login|wp-json|cart|checkout|basket|my-account|account|login|logout|register|feed|xmlrpc|cdn-cgi|tag|author|search)(/|$)~i', $path)
        || preg_match('~/page/\d+/?$~i', $path)) {
        return '';
    }
    $path = $path === '' ? '/' : $path;
    if ($path !== '/') {
        $path = rtrim($path, '/');
    }
    return strtolower($p['scheme']) . '://' . strtolower($p['host']) . $path;
}

/** Page addresses linked from a page's HTML, in the order they appear (menu links come first in most sites). */
function site_links(string $html, string $base, string $host): array
{
    $out = [];
    if (preg_match_all('~<a\b[^>]*\bhref\s*=\s*(["\'])(.*?)\1~is', $html, $m)) {
        foreach ($m[2] as $href) {
            $href = trim($href);
            if ($href === '' || $href[0] === '#' || preg_match('~^(mailto|tel|javascript|data):~i', $href)) {
                continue;
            }
            $u = site_norm(absolute_url($href, $base), $host);
            if ($u !== '') {
                $out[$u] = true;
            }
        }
    }
    return array_keys($out);
}

/** Page addresses from the site's sitemap (robots.txt's Sitemap lines, else /sitemap.xml), following one level of index. */
function site_sitemap_urls(string $origin, string $host, int $limit, float $deadline): array
{
    $maps = [];
    try {
        $r = fetch_page($origin . '/robots.txt', 200000, 6);
        if ($r['code'] < 400 && preg_match_all('/^\s*sitemap:\s*(\S+)/mi', $r['body'], $m)) {
            $maps = array_slice($m[1], 0, 3);
        }
    } catch (Throwable $e) {
    }
    if (!$maps) {
        $maps = [$origin . '/sitemap.xml', $origin . '/sitemap_index.xml'];
    }
    $urls = [];
    $seen = [];
    while ($maps && count($urls) < $limit && microtime(true) < $deadline && count($seen) < 8) {
        $map = array_shift($maps);
        if (isset($seen[$map]) || site_host($map) !== $host) {
            continue;
        }
        $seen[$map] = true;
        try {
            $r = fetch_page($map, 3000000, 8);
        } catch (Throwable $e) {
            continue;
        }
        if ($r['code'] >= 400 || !preg_match_all('~<loc>\s*(.*?)\s*</loc>~is', $r['body'], $m)) {
            continue;
        }
        $isIndex = stripos($r['body'], '<sitemapindex') !== false;
        foreach ($m[1] as $loc) {
            $loc = trim(html_entity_decode($loc, ENT_QUOTES | ENT_XML1, 'UTF-8'));
            if ($isIndex) {
                // Skip sitemaps of media files, authors and tags (WordPress lists every image as a "page").
                if (!preg_match('~(attachment|image|video|media|author|post_tag|tag)[-_]?sitemap|sitemap[-_]?(attachment|image|video|media|author|tag)~i', $loc)) {
                    $maps[] = $loc;
                }
            } elseif (($u = site_norm($loc, $host)) !== '') {
                $urls[$u] = true;
            }
        }
    }
    return array_keys($urls);
}

/** A site scan of this user, or null. */
function site_scan(int $id, int $userId): ?array
{
    $st = db()->prepare('SELECT * FROM site_scans WHERE id = ? AND user_id = ?');
    $st->execute([$id, $userId]);
    $row = $st->fetch();
    return $row ?: null;
}

function save_site_pages(int $id, array $pages, ?array $queue = null, ?string $status = null, ?string $error = null): void
{
    $sql = 'UPDATE site_scans SET pages = ?, updated_at = ?' . ($queue !== null ? ', queue = ?' : '') . ($status !== null ? ', status = ?' : '')
        . ($error !== null ? ', error = ?' : '') . ' WHERE id = ?';
    $args = [json_encode($pages, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), db_time()];
    if ($queue !== null) {
        $args[] = json_encode($queue, JSON_UNESCAPED_SLASHES);
    }
    if ($status !== null) {
        $args[] = $status;
    }
    if ($error !== null) {
        $args[] = substr($error, 0, 300);
    }
    $args[] = $id;
    db()->prepare($sql)->execute($args);
}

/**
 * One step of a site scan, at most $budget seconds, so it fits in any hosting's request limit.
 * The first step finds the pages; the following steps read and price them. Returns the scan.
 */
function site_scan_step(array $scan, float $budget = 18.0): array
{
    $deadline = microtime(true) + $budget;
    $id = (int)$scan['id'];
    $pages = json_decode((string)($scan['pages'] ?? ''), true) ?: [];
    if ($scan['status'] === 'new') {
        try {
            $start = fetch_page((string)$scan['url']);
            if ($start['code'] >= 400) {
                throw new RuntimeException(t('site.err_load', (string)$start['code']));
            }
        } catch (Throwable $e) {
            save_site_pages($id, [], [], 'failed', $e->getMessage());
            return site_scan($id, (int)$scan['user_id']);
        }
        $host = site_host($start['url']);
        $p = parse_url($start['url']);
        $origin = strtolower($p['scheme']) . '://' . strtolower($p['host']);
        $first = site_norm($start['url'], $host) ?: $origin . '/';
        $found = [$origin . '/' => true, $first => true];
        foreach (site_links($start['body'], $start['url'], $host) as $u) {
            $found[$u] = true;
        }
        if ($first !== $origin . '/') {
            // They entered an inner page: the homepage's menu lists the rest of the site.
            try {
                $home = fetch_page($origin . '/', 1500000, 10);
                foreach (site_links($home['body'], $home['url'], $host) as $u) {
                    $found[$u] = true;
                }
            } catch (Throwable $e) {
            }
        }
        $linked = $found;
        foreach (site_sitemap_urls($origin, $host, site_max_pages() * 4, $deadline + 10) as $u) {
            $found[$u] = true;
        }
        $all = array_keys($found);
        // Homepage first, then the address they entered, then pages the site links to (shortest paths first),
        // then pages only in the sitemap.
        $rank = fn(string $u): int => ($u === $origin . '/' ? 0 : ($u === $first ? 1
            : (isset($linked[$u]) ? 10 : 50) + substr_count((string)parse_url($u, PHP_URL_PATH), '/')));
        $order = array_flip($all);
        usort($all, fn($a, $b) => [$rank($a), $order[$a]] <=> [$rank($b), $order[$b]]);
        $total = count($all);
        $pages = [];
        foreach (array_slice($all, 0, site_max_pages()) as $u) {
            $pages[] = ['u' => $u, 's' => 'todo'];
        }
        save_site_pages($id, $pages, ['total' => $total, 'host' => $host], 'running');
        $scan = site_scan($id, (int)$scan['user_id']);
    }
    if ($scan['status'] !== 'running') {
        return $scan;
    }
    $seenFinal = [];
    foreach ($pages as $p) {
        if (!empty($p['f'])) {
            $seenFinal[$p['f']] = true;
        }
    }
    $host = site_host((string)$scan['url']);
    foreach ($pages as $i => $p) {
        if ($p['s'] !== 'todo') {
            continue;
        }
        if (microtime(true) > $deadline) {
            break;
        }
        try {
            $r = fetch_page($p['u'], 1500000, 10);
            $type = strtolower((string)($r['headers']['content-type'] ?? 'text/html'));
            $final = site_norm($r['url'], $host);
            if ($r['code'] >= 400 || strpos($type, 'html') === false || $final === '') {
                $pages[$i]['s'] = 'skip';
            } elseif (isset($seenFinal[$final])) {
                $pages[$i]['s'] = 'dup'; // redirects to a page already listed
            } else {
                $seenFinal[$final] = true;
                $x = extract_content($r);
                $stats = page_stats($x);
                $pages[$i] = ['u' => $p['u'], 'f' => $final, 's' => 'ok', 't' => mb_substr((string)$x['title'], 0, 90),
                    'st' => $stats, 'c' => estimate_credits($stats), 'cm' => estimate_credits($stats, true)];
            }
        } catch (Throwable $e) {
            $pages[$i]['s'] = 'skip';
        }
    }
    $left = count(array_filter($pages, fn($p) => $p['s'] === 'todo'));
    save_site_pages($id, $pages, null, $left ? 'running' : 'done');
    return site_scan($id, (int)$scan['user_id']);
}

/**
 * What an order of the chosen pages costs: [total credits, [url => credits]].
 * With one shared look, the first page sets the style (homepage if chosen) and the others match it.
 */
function site_order_quote(array $pages, array $chosen, bool $oneLook): array
{
    $ok = [];
    foreach ($pages as $p) {
        if ($p['s'] === 'ok' && in_array($p['f'], $chosen, true)) {
            $ok[] = $p;
        }
    }
    $each = [];
    foreach ($ok as $i => $p) {
        $each[$p['f']] = ($oneLook && $i > 0) ? (int)$p['cm'] : (int)$p['c'];
    }
    return [array_sum($each), $each];
}

/**
 * Places a whole-site order: takes the credits and queues one redesign per page, in one transaction.
 * Returns the number of pages queued, or 0 if the balance is too low or the order was already placed.
 */
function place_site_order(array $user, array $scan, array $chosen, bool $oneLook, bool $gallery): int
{
    $pages = json_decode((string)$scan['pages'], true) ?: [];
    [$total, $each] = site_order_quote($pages, $chosen, $oneLook);
    if (!$each) {
        return 0;
    }
    $stats = [];
    foreach ($pages as $p) {
        if (isset($each[$p['f'] ?? ''])) {
            $stats[$p['f']] = $p['st'] ?? [];
        }
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $claim = $pdo->prepare("UPDATE site_scans SET status = 'ordered', ordered_at = ? WHERE id = ? AND user_id = ? AND status = 'done'");
        $claim->execute([db_time(), $scan['id'], $user['id']]);
        $take = $pdo->prepare('UPDATE users SET credits = credits - ? WHERE id = ? AND credits >= ?');
        $take->execute([$total, $user['id'], $total]);
        if ($claim->rowCount() === 0 || $take->rowCount() === 0) {
            $pdo->rollBack();
            return 0;
        }
        $ins = $pdo->prepare("INSERT INTO audits (token, url, status, issues, extract, lang, user_id, email, source, paid, plan, credit_used,
                              credit_cost, site_id, style_ref, gallery, redesign_status)
                              VALUES (?, ?, 'done', '[]', ?, ?, ?, ?, 'site', 1, 'full', 1, ?, ?, ?, ?, 'queued')");
        $ref = null;
        foreach ($each as $url => $cost) {
            $ins->execute([bin2hex(random_bytes(16)), substr($url, 0, 500), json_encode(['stats' => $stats[$url]]), lang(), $user['id'],
                $user['email'], $cost, $scan['id'], $oneLook ? $ref : null, $gallery ? 1 : 0]);
            $ref ??= (int)$pdo->lastInsertId();
        }
        $pdo->prepare('INSERT INTO credit_log (user_id, delta, reason, audit_id, created_at) VALUES (?, ?, ?, NULL, ?)')
            ->execute([$user['id'], -$total, 'site', db_time()]);
        $pdo->commit();
        return count($each);
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}
