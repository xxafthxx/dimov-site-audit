<?php
// /sitemap.xml: the public pages in every language, with the date each last changed.
// Private pages (reports, previews, accounts, admin, checkout) are never listed.
require __DIR__ . '/lib/bootstrap.php';
ensure_schema();

header('Content-Type: application/xml; charset=utf-8');
header('Cache-Control: public, max-age=3600');
header('X-Robots-Tag: noindex');

$langs = array_keys(available_langs());
$fileDate = fn(string $f) => gmdate('Y-m-d', (int)filemtime(__DIR__ . '/' . $f));

/** One <url> per language, each listing all language versions (hreflang). */
function sitemap_entry(array $urls, ?string $lastmod): string
{
    $out = '';
    foreach ($urls as $u) {
        $out .= "  <url>\n    <loc>" . htmlspecialchars($u, ENT_XML1) . "</loc>\n";
        if ($lastmod) {
            $out .= "    <lastmod>{$lastmod}</lastmod>\n";
        }
        foreach ($urls as $l => $alt) {
            $out .= '    <xhtml:link rel="alternate" hreflang="' . $l . '" href="' . htmlspecialchars($alt, ENT_XML1) . "\"/>\n";
        }
        $out .= '    <xhtml:link rel="alternate" hreflang="x-default" href="' . htmlspecialchars($urls[seo_default_lang()] ?? reset($urls), ENT_XML1) . "\"/>\n  </url>\n";
    }
    return $out;
}
$per = function (callable $make) use ($langs): array {
    $o = [];
    foreach ($langs as $l) {
        $o[$l] = $make($l);
    }
    return $o;
};

$xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
    . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">' . "\n";

// Gallery dates: the newest published example also dates the gallery list.
$pages = db()->query("SELECT gallery_slug, DATE(COALESCE(gallery_at, created_at)) AS d FROM audits
                      WHERE gallery = 1 AND gallery_state = 'public' AND gallery_slug IS NOT NULL ORDER BY gallery_at DESC LIMIT 2000")->fetchAll();
$sites = db()->query("SELECT gallery_slug, DATE(gallery_at) AS d FROM site_scans
                      WHERE gallery_state = 'public' AND gallery_slug IS NOT NULL ORDER BY gallery_at DESC LIMIT 500")->fetchAll();
$newest = max(array_merge([$fileDate('examples.php')], array_column($pages, 'd'), array_column($sites, 'd')));

$xml .= sitemap_entry($per(fn($l) => seo_url('/', [], $l)), $fileDate('index.php'));
$xml .= sitemap_entry($per(fn($l) => seo_landing_url($l)), $fileDate('redesign.php'));
$xml .= sitemap_entry($per(fn($l) => seo_url('/examples.php', [], $l)), $newest);
foreach ($sites as $r) {
    $xml .= sitemap_entry($per(fn($l) => seo_url('/example.php', ['site' => (string)$r['gallery_slug']], $l)), $r['d']);
}
foreach ($pages as $r) {
    $xml .= sitemap_entry($per(fn($l) => seo_url('/example.php', ['s' => (string)$r['gallery_slug']], $l)), $r['d']);
}
$xml .= sitemap_entry($per(fn($l) => seo_url('/terms.php', [], $l)), $fileDate('terms.php'));
$xml .= sitemap_entry($per(fn($l) => seo_url('/privacy.php', [], $l)), $fileDate('privacy.php'));
echo $xml . "</urlset>\n";
