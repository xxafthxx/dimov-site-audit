<?php
// A shared score: only the scores and the eight area marks, never the report or the redesign.
// The owner gets this link from their report; it is safe to post anywhere.
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/audit.php';
require __DIR__ . '/lib/review.php';
ensure_schema();

$code = (string)($_GET['c'] ?? '');
$a = audit_by_share($code);
if (!$a) {
    http_response_code(404);
    page_top(t('res.notfound'));
    echo '<section class="wait"><h1>' . h(t('res.notfound')) . '</h1><p><a class="btn" href="./">' . h(t('res.scan_btn')) . '</a></p></section>';
    page_bottom();
    exit;
}
if (!isset($_GET['lang'])) {
    lang((string)($a['lang'] ?? '') ?: null);
}
$base = (string)cfg('base_url');
$page = preg_replace('~^https?://(www\.)?~i', '', rtrim((string)$a['url'], '/'));
$design = json_decode((string)($a['design'] ?? ''), true) ?: null;
$ds = $design ? (int)$design['score'] : null;
$tech = (int)$a['overall'];
$grade100 = fn(int $s, int $good, int $mid): string => $s >= $good ? 'good' : ($s >= $mid ? 'mid' : 'bad');
$title = t('sh.title', $page);
$desc = $ds !== null ? t('sh.desc', $ds, $tech) : t('sh.desc_tech', $tech);
$img = $base . '/og.php?c=' . $code;
$head = '<meta name="robots" content="noindex">'
    . '<meta property="og:type" content="website"><meta property="og:title" content="' . h($title) . '">'
    . '<meta property="og:description" content="' . h($desc) . '"><meta property="og:url" content="' . h($base . '/s.php?c=' . $code) . '">'
    . '<meta property="og:image" content="' . h($img) . '"><meta property="og:image:width" content="1200"><meta property="og:image:height" content="630">'
    . '<meta name="twitter:card" content="summary_large_image">';
page_top($title, false, $head);
?>
<div class="reporthead">
  <span class="eyebrow"><?= h(t('sh.eyebrow')) ?> &middot; <?= h(date(t('date'), strtotime((string)$a['created_at']))) ?></span>
  <h1><?= h($page) ?></h1>
</div>
<section class="summary">
  <?php if ($ds !== null): ?>
    <div class="scorecard"><div class="ring <?= $grade100($ds, 75, 50) ?>" style="--v:<?= $ds ?>"><span><?= $ds ?></span></div>
      <div><b><?= h(t('res.design_score')) ?></b><span class="note"><?= h(t('res.design_note')) ?></span></div></div>
  <?php endif; ?>
  <div class="scorecard"><div class="ring <?= $grade100($tech, 90, 50) ?>" style="--v:<?= $tech ?>"><span><?= $tech ?></span></div>
    <div><b><?= h(t('res.tech_score')) ?></b></div></div>
</section>
<?php if ($design): ?>
  <section class="design">
    <?php foreach ($design['categories'] as $c):
        $cg = $c['score'] >= 7 ? 'good' : ($c['score'] >= 5 ? 'mid' : 'bad'); ?>
      <div class="cat">
        <div class="cathead"><span><?= h(rubric_label($c)) ?></span><span class="<?= $cg ?>"><?= (int)$c['score'] ?>/10</span></div>
        <div class="bar"><i class="<?= $cg ?>" style="width:<?= (int)$c['score'] * 10 ?>%"></i></div>
      </div>
    <?php endforeach; ?>
  </section>
<?php endif; ?>
<section class="cta">
  <div class="wrap">
    <h2><?= h(t('sh.cta.h')) ?></h2>
    <p><?= h(t('ex.cta.p')) ?></p>
    <a class="btn big" href="./?src=share"><?= h(t('home.cta.btn')) ?></a>
  </div>
</section>
<?php page_bottom();
