<?php
// The public gallery: every published before/after example, newest first.
require __DIR__ . '/lib/bootstrap.php';
ensure_schema();

require __DIR__ . '/lib/site.php';
require __DIR__ . '/lib/gallery_cards.php';
// Whole sites: one card each, shown with their homepage (or first published page).
$sites = db()->query("SELECT s.id, s.url, s.gallery_slug, s.gallery_label, COUNT(a.id) AS n,
                      (SELECT a2.gallery_slug FROM audits a2 WHERE a2.site_id = s.id AND a2.gallery = 1 AND a2.gallery_state = 'public'
                       ORDER BY (a2.url REGEXP '^https?://[^/]+/?$') DESC, a2.id LIMIT 1) AS cover
                      FROM site_scans s JOIN audits a ON a.site_id = s.id AND a.gallery = 1 AND a.gallery_state = 'public'
                      WHERE s.gallery_state = 'public' GROUP BY s.id ORDER BY s.gallery_at DESC LIMIT 60")->fetchAll();
// Single pages, leaving out pages already shown as part of a whole site.
$rows = db()->query("SELECT a.url, a.gallery_slug, a.gallery_label, a.design, a.overall FROM audits a
                     LEFT JOIN site_scans s ON s.id = a.site_id AND s.gallery_state = 'public'
                     WHERE a.gallery_state = 'public' AND a.gallery = 1 AND s.id IS NULL ORDER BY a.gallery_at DESC LIMIT 120")->fetchAll();
$base = (string)cfg('base_url');
seo_alternates_for('/examples.php');
seo_track_view('examples');
$itemList = [];
foreach (array_merge(array_map(fn($r) => ['site', $r['gallery_slug']], $sites), array_map(fn($r) => ['s', $r['gallery_slug']], $rows)) as $n => [$k, $slug]) {
    $itemList[] = ['@type' => 'ListItem', 'position' => $n + 1, 'url' => seo_url('/example.php', [$k => (string)$slug])];
}
$jsonld = [seo_breadcrumbs([t('ex.crumb_home') => seo_url('/'), t('exs.title') => seo_url('/examples.php')])];
if ($itemList) {
    $jsonld[] = ['@type' => 'CollectionPage', 'name' => t('exs.title'), 'url' => seo_url('/examples.php'), 'inLanguage' => lang(),
        'mainEntity' => ['@type' => 'ItemList', 'itemListElement' => array_slice($itemList, 0, 60)]];
}
$head = seo_head([
    'title' => t('exs.title'),
    'desc' => t('seo.examples.desc'),
    'canonical' => seo_url('/examples.php'),
    'image' => $rows ? seo_url('/example.php', ['s' => (string)$rows[0]['gallery_slug'], 'img' => 'og'], seo_default_lang()) : rtrim($base, '/') . '/img/og-home-' . lang() . '.jpg',
    'image_w' => 1200, 'image_h' => 630,
    'jsonld' => $jsonld,
]);
page_top(t('exs.title'), true, $head);
?>
<section class="exhead gallery-head">
  <div class="wrap">
    <span class="eyebrow"><?= h(t('exs.eyebrow')) ?></span>
    <h1><?= h(t('exs.h1')) ?></h1>
    <p class="lead"><?= h(t('exs.lead')) ?></p>
    <?php if ($sites || $rows): ?>
      <ul class="gfacts">
        <li><b><?= count($sites) + count($rows) ?></b> <?= h(t('exs.fact_count')) ?></li>
        <li><?= h(t('exs.fact_real')) ?></li>
        <li class="hoverhint"><?= h(t('exs.fact_hint')) ?></li>
      </ul>
    <?php endif; ?>
  </div>
</section>

<section class="section gallery">
  <div class="wrap">
    <?php if (!$rows && !$sites): ?>
      <div class="empty">
        <p class="muted"><?= h(t('exs.empty')) ?></p>
        <a class="btn" href="<?= h(seo_url('/')) ?>#how"><?= h(t('exs.see_home')) ?></a>
      </div>
    <?php else: ?>
      <div class="gcards">
        <?php foreach ($sites as $r) {
            echo gallery_card([
                'href' => seo_url('/example.php', ['site' => (string)$r['gallery_slug']]),
                'pic' => 'example.php?s=' . rawurlencode((string)$r['cover']),
                'host' => site_host((string)$r['url']),
                'label' => (string)($r['gallery_label'] ?? ''),
                'score' => null,
                'pages' => (int)$r['n'],
            ]);
        }
        foreach ($rows as $r) {
            $d = json_decode((string)($r['design'] ?? ''), true);
            echo gallery_card([
                'href' => seo_url('/example.php', ['s' => (string)$r['gallery_slug']]),
                'pic' => 'example.php?s=' . rawurlencode((string)$r['gallery_slug']),
                'host' => preg_replace('~^https?://(www\.)?~i', '', rtrim((string)$r['url'], '/')),
                'label' => (string)($r['gallery_label'] ?? ''),
                'score' => is_array($d) && isset($d['score']) ? (int)$d['score'] : null,
                'pages' => 0,
            ]);
        } ?>
      </div>
      <?= gallery_cards_script() ?>
    <?php endif; ?>
  </div>
</section>

<section class="cta">
  <div class="wrap">
    <h2><?= h(t('ex.cta.h')) ?></h2>
    <p><?= h(t('ex.cta.p')) ?></p>
    <a class="btn big" href="<?= h(seo_url('/', ['src' => 'gallery'])) ?>"><?= h(t('home.cta.btn')) ?></a>
  </div>
</section>
<?php page_bottom();
