<?php
// One public before/after example, published from the admin panel with the owner's consent.
//   example.php?s=SLUG               the example page
//   example.php?s=SLUG&img=before    its pictures: before, after, before-m, after-m
//   example.php?s=SLUG&view=page     the redesigned page itself, sandboxed (no scripts, no forms)
require __DIR__ . '/lib/bootstrap.php';
ensure_schema();

/**
 * A before/after slider whose pictures are whole pages: they scroll together inside the frame (compare.js).
 * $href: example.php?s=… of the page; $mobile: whether phone pictures exist.
 */
function ba_scroll_slider(string $href, bool $mobile, string $altBefore, string $altAfter, string $extraClass = '', string $suffix = ''): string
{
    // $suffix '-m' shows the phone pictures at every screen size (the phone view of an example page).
    $pic = fn(string $kind, string $alt, string $cls) => '<picture' . $cls . '>' . ($mobile && $suffix === '' ? '<source media="(max-width:640px)" srcset="' . h($href) . '&amp;img=' . $kind . '-m">' : '')
        . '<img src="' . h($href) . '&amp;img=' . $kind . $suffix . '" alt="' . h($alt) . '" loading="lazy"></picture>';
    return '<div class="baslide scroll' . $extraClass . '" data-compare data-scroll><div class="bascroll" tabindex="0" aria-label="' . h(t('home.re.scroll_aria')) . '"><div class="bastage">'
        . $pic('before', $altBefore, '') . $pic('after', $altAfter, ' class="after"')
        . '<span class="balabel l">' . h(t('home.re.after')) . '</span><span class="balabel r">' . h(t('home.re.before')) . '</span>'
        . '<span class="bahandle" aria-hidden="true"></span><input type="range" min="0" max="100" value="45" aria-label="' . h(t('home.re.slider')) . '">'
        . '<span class="bahint" aria-hidden="true">' . h(t('home.re.scroll_hint')) . '</span><span class="baprogress" aria-hidden="true"><i></i></span>'
        . '</div><div class="baspacer"></div></div></div>';
}

/** Copy link, LinkedIn, Facebook and the phone's own share sheet, for a public example only. */
function share_bar(string $url): string
{
    $u = rawurlencode($url . (str_contains($url, '?') ? '&' : '?') . 'src=share');
    return '<section class="sharebar"><div class="wrap"><span>' . h(t('share.label')) . '</span>'
        . '<button type="button" class="btn small ghost" data-copy="' . h($url) . '" data-done="' . h(t('share.copied')) . '">' . h(t('share.copy')) . '</button>'
        . '<a class="btn small ghost" target="_blank" rel="noopener" href="https://www.linkedin.com/sharing/share-offsite/?url=' . $u . '">LinkedIn</a>'
        . '<a class="btn small ghost" target="_blank" rel="noopener" href="https://www.facebook.com/sharer/sharer.php?u=' . $u . '">Facebook</a>'
        . '<button type="button" class="btn small ghost" data-share="' . h($url) . '" hidden>' . h(t('share.native')) . '</button>'
        . '</div></section><script>(function(){'
        . 'document.querySelectorAll("[data-copy]").forEach(function(b){b.addEventListener("click",function(){'
        . 'var u=b.dataset.copy+(b.dataset.copy.indexOf("?")>-1?"&":"?")+"src=share";'
        . 'navigator.clipboard&&navigator.clipboard.writeText(u).then(function(){b.textContent=b.dataset.done;});});});'
        . 'document.querySelectorAll("[data-share]").forEach(function(b){if(!navigator.share)return;b.hidden=false;b.addEventListener("click",function(){'
        . 'navigator.share({title:document.title,url:b.dataset.share+(b.dataset.share.indexOf("?")>-1?"&":"?")+"src=share"}).catch(function(){});});});'
        . '})();</script>';
}

function site_host_of(string $url): string
{
    return (string)preg_replace('~^www\.~i', '', (string)parse_url($url, PHP_URL_HOST));
}

/** The branded before/after picture for link previews. Null if the pictures or GD are missing. */
function example_og_jpeg(array $a): ?string
{
    if (empty($a['gallery_before']) || empty($a['gallery_after']) || !function_exists('imagettftext')) {
        return null;
    }
    $before = @imagecreatefromstring((string)$a['gallery_before']);
    $after = @imagecreatefromstring((string)$a['gallery_after']);
    if (!$before || !$after) {
        return null;
    }
    $W = 1200;
    $H = 630;
    $im = imagecreatetruecolor($W, $H);
    $col = fn(string $hex) => imagecolorallocate($im, hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2)));
    imagefill($im, 0, 0, $col('15171c'));
    $bold = __DIR__ . '/fonts/Manrope-800.ttf';
    $reg = __DIR__ . '/fonts/Manrope-500.ttf';
    // Two panels, 560 x 436, each the top of a whole-page picture scaled to the panel's width.
    $panel = function ($src, int $x, string $label, string $tagHex) use ($im, $col, $bold): void {
        $pw = 560;
        $ph = 436;
        $sw = imagesx($src);
        $sh = min(imagesy($src), (int)round($sw * $ph / $pw));
        imagecopyresampled($im, $src, $x, 40, 0, 0, $pw, $ph, $sw, $sh);
        $box = imagettfbbox(18, 0, $bold, $label);
        $tw = $box[2] - $box[0];
        imagefilledrectangle($im, $x + 14, 54, $x + 14 + $tw + 28, 88, $col($tagHex));
        imagettftext($im, 18, 0, $x + 28, 79, $col('ffffff'), $bold, $label);
    };
    $panel($before, 40, mb_strtoupper(t('home.re.before')), '3c404a');
    $panel($after, 600, mb_strtoupper(t('home.re.after')), 'ff5a1f');
    // Brand line and the page address.
    $page = preg_replace('~^https?://(www\.)?~i', '', rtrim((string)$a['url'], '/'));
    if (mb_strlen($page) > 46) {
        $page = mb_substr($page, 0, 45) . '…';
    }
    imagefilledellipse($im, 58, 540, 28, 28, $col('585c66'));
    imagefilledellipse($im, 58, 540, 14, 14, $col('15171c'));
    imagefilledarc($im, 58, 540, 28, 28, 270, 17, $col('ff5a1f'), IMG_ARC_PIE);
    imagefilledellipse($im, 58, 540, 14, 14, $col('15171c'));
    imagettftext($im, 22, 0, 84, 549, $col('ffffff'), $bold, (string)cfg('site_name'));
    imagettftext($im, 20, 0, 40, 598, $col('b2b7c1'), $reg, $page);
    $tag = t('og.example_tag');
    $box = imagettfbbox(18, 0, $bold, $tag);
    imagettftext($im, 18, 0, $W - 40 - ($box[2] - $box[0]), 549, $col('ff5a1f'), $bold, $tag);
    ob_start();
    imagejpeg($im, null, 85);
    return (string)ob_get_clean();
}

// ---- A whole site: every published page, and a link to click through the redesigned site -----------
//   example.php?site=SLUG
if (isset($_GET['site'])) {
    require __DIR__ . '/lib/site.php';
    require __DIR__ . '/lib/sitepack.php';
    $site = site_by_gallery((string)$_GET['site']);
    $st = $site ? db()->prepare("SELECT id, url, gallery_slug, design, overall, gallery_before_m FROM audits
                                 WHERE site_id = ? AND gallery = 1 AND gallery_state = 'public' ORDER BY id") : null;
    $shown = [];
    if ($st) {
        $st->execute([$site['id']]);
        $shown = $st->fetchAll();
        // Homepage first.
        usort($shown, fn($a, $b) => [(string)(parse_url($a['url'], PHP_URL_PATH) ?: '/') !== '/', (int)$a['id']]
            <=> [(string)(parse_url($b['url'], PHP_URL_PATH) ?: '/') !== '/', (int)$b['id']]);
    }
    if (!$shown) {
        http_response_code(404);
        page_top(t('ex.notfound'));
        echo '<section class="wait"><h1>' . h(t('ex.notfound')) . '</h1><p><a class="btn" href="examples.php">' . h(t('ex.all')) . '</a></p></section>';
        page_bottom();
        exit;
    }
    $slug = (string)$site['gallery_slug'];
    $base = (string)cfg('base_url');
    $self = $base . '/example.php?site=' . rawurlencode($slug);
    $host = site_host((string)$site['url']);
    $label = trim((string)($site['gallery_label'] ?? ''));
    $nPages = count(site_pack_pages((int)$site['id'], true));
    $first = $base . '/example.php?s=' . rawurlencode((string)$shown[0]['gallery_slug']);
    $title = t('exsite.title', $host);
    $desc = $label !== '' ? $label : t('exsite.desc', $host, $nPages);
    seo_alternates_for('/example.php', ['site' => $slug]);
    seo_track_view('example-site');
    $self = seo_url('/example.php', ['site' => $slug]);
    $head = seo_head([
        'title' => $title, 'desc' => $desc, 'canonical' => $self, 'type' => 'article',
        'image' => $first . '&img=og', 'image_w' => 1200, 'image_h' => 630, 'image_alt' => $title,
        'jsonld' => [seo_breadcrumbs([t('ex.crumb_home') => seo_url('/'), t('exs.title') => seo_url('/examples.php'), $host => $self])],
    ]);
    page_top($title, true, $head);
    $slider = function (array $p, string $size = '') use ($base): string {
        $href = $base . '/example.php?s=' . rawurlencode((string)$p['gallery_slug']);
        $path = (string)(parse_url($p['url'], PHP_URL_PATH) ?: '/');
        return ba_scroll_slider($href, !empty($p['gallery_before_m']), t('ex.before_alt', $path), t('ex.after_alt', $path), $size);
    };
    ?>
<section class="exhead">
  <div class="wrap">
    <p class="crumbs"><a href="<?= h(seo_url('/examples.php')) ?>"><?= h(t('ex.all')) ?></a> / <?= h($host) ?></p>
    <span class="eyebrow"><?= h(t('exsite.eyebrow', $nPages)) ?></span>
    <h1><?= h($host) ?></h1>
    <?php if ($label !== ''): ?><p class="lead"><?= h($label) ?></p><?php endif; ?>
    <p class="exsite-go"><a class="btn big" href="sitepreview.php?g=<?= h(rawurlencode($slug)) ?>"><?= h(t('exsite.browse')) ?> &rarr;</a>
      <span><?= h(t('exsite.browse_note')) ?></span></p>
  </div>
</section>

<section class="section">
  <div class="wrap">
    <?php $firstPath = (string)(parse_url($shown[0]['url'], PHP_URL_PATH) ?: '/'); ?>
    <h2 class="expage"><?= h($firstPath === '/' ? t('sv.home') : $firstPath) ?></h2>
    <?= $slider($shown[0]) ?>
    <?php if (count($shown) > 1): ?>
      <h2 class="exmore"><?= h(t('exsite.more')) ?></h2>
      <div class="exsitegrid">
        <?php foreach (array_slice($shown, 1) as $p): ?>
          <figure>
            <?= $slider($p, ' small') ?>
            <figcaption><b><?= h((string)(parse_url($p['url'], PHP_URL_PATH) ?: '/')) ?></b>
              <a href="<?= h(seo_url('/example.php', ['s' => (string)$p['gallery_slug']])) ?>"><?= h(t('exsite.page_details')) ?></a></figcaption>
          </figure>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</section>

<section class="cta">
  <div class="wrap">
    <h2><?= h(t('exsite.cta.h')) ?></h2>
    <p><?= h(t('exsite.cta.p')) ?></p>
    <a class="btn big" href="site.php?src=gallery-site"><?= h(t('home.site.btn')) ?></a>
  </div>
</section>
<?= share_bar($self) ?>
<script src="compare.js?v=1" defer></script>
<?php
    page_bottom();
    exit;
}

$a = audit_by_slug((string)($_GET['s'] ?? ''));
if (!$a || empty($a['gallery'])) {
    http_response_code(404);
    page_top(t('ex.notfound'));
    echo '<section class="wait"><h1>' . h(t('ex.notfound')) . '</h1><p><a class="btn" href="examples.php">' . h(t('ex.all')) . '</a></p></section>';
    page_bottom();
    exit;
}

$img = (string)($_GET['img'] ?? '');
// og: the link-preview picture (1200 x 630): the first screen before and after, side by side, with the brand.
if ($img === 'og') {
    $jpg = example_og_jpeg($a);
    if ($jpg === null) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: image/jpeg');
    header('Cache-Control: public, max-age=604800');
    header('X-Robots-Tag: noindex');
    echo $jpg;
    exit;
}
// before-thumb / after-thumb: the first screen, 900 px wide, for the gallery cards (the stored pictures are whole pages).
if ($img === 'before-thumb' || $img === 'after-thumb') {
    $blob = $a[$img === 'before-thumb' ? 'gallery_before' : 'gallery_after'] ?? null;
    $im = ($blob && function_exists('imagecreatefromstring')) ? @imagecreatefromstring((string)$blob) : false;
    if (!$im) {
        http_response_code(404);
        exit;
    }
    $w = imagesx($im);
    $h = min(imagesy($im), (int)round($w * 10 / 16));
    $tw = min(1200, $w);
    $out = imagecreatetruecolor($tw, (int)round($h * $tw / $w));
    imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
    imagecopyresampled($out, $im, 0, 0, 0, 0, $tw, imagesy($out), $w, $h);
    header('Content-Type: image/jpeg');
    header('Cache-Control: public, max-age=604800');
    header('X-Robots-Tag: noindex');
    imagejpeg($out, null, 80);
    exit;
}
$cols = ['before' => 'gallery_before', 'after' => 'gallery_after', 'before-m' => 'gallery_before_m', 'after-m' => 'gallery_after_m'];
// after-top: the first screen of the redesign, for link previews (og:image); the stored pictures are whole pages.
$top = $img === 'after-top';
if ($top) {
    $img = 'after';
}
if (isset($cols[$img])) {
    $blob = $a[$cols[$img]] ?? null;
    if ($top && $blob && function_exists('imagecreatefromstring') && ($im = @imagecreatefromstring($blob))) {
        $im = imagecrop($im, ['x' => 0, 'y' => 0, 'width' => imagesx($im), 'height' => min(imagesy($im), (int)round(imagesx($im) * 0.525))]) ?: $im;
        ob_start();
        imagejpeg($im, null, 84);
        $blob = (string)ob_get_clean();
    }
    if (!$blob) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: image/jpeg');
    header('Cache-Control: public, max-age=604800');
    header('X-Content-Type-Options: nosniff');
    echo $blob;
    exit;
}

if (($_GET['view'] ?? '') === 'page') {
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: sandbox allow-popups; default-src 'none'; img-src https: http: data:; style-src 'unsafe-inline' https://fonts.googleapis.com; font-src https://fonts.gstatic.com data:");
    header('X-Robots-Tag: noindex');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    echo (string)$a['redesign_html'];
    exit;
}

$slug = (string)$a['gallery_slug'];
$base = (string)cfg('base_url');
$self = $base . '/example.php?s=' . rawurlencode($slug);
$page = preg_replace('~^https?://(www\.)?~i', '', rtrim((string)$a['url'], '/'));
$label = trim((string)($a['gallery_label'] ?? ''));
$design = json_decode((string)($a['design'] ?? ''), true) ?: null;
$ds = $design ? (int)$design['score'] : null;
$tech = $a['overall'] !== null ? (int)$a['overall'] : null;
// A page that is part of a published whole site links to it.
$siteSlug = '';
if (!empty($a['site_id'])) {
    $st = db()->prepare("SELECT gallery_slug FROM site_scans WHERE id = ? AND gallery_state = 'public'");
    $st->execute([$a['site_id']]);
    $siteSlug = (string)($st->fetchColumn() ?: '');
}
$hasMobile = !empty($a['gallery_before_m']) && !empty($a['gallery_after_m']);
$grade100 = fn(int $s, int $good, int $mid): string => $s >= $good ? 'good' : ($s >= $mid ? 'mid' : 'bad');

$title = t('ex.title', $page);
$desc = $label !== '' ? $label : t('ex.desc', $page);
$slug = (string)$a['gallery_slug'];
seo_alternates_for('/example.php', ['s' => $slug]);
seo_track_view('example');
$canon = seo_url('/example.php', ['s' => $slug]);
$crumbs = [t('ex.crumb_home') => seo_url('/'), t('exs.title') => seo_url('/examples.php')];
if ($siteSlug !== '') {
    $crumbs[site_host_of((string)$a['url'])] = seo_url('/example.php', ['site' => $siteSlug]);
}
$crumbs[$page] = $canon;
$head = seo_head([
    'title' => $title, 'desc' => $desc, 'canonical' => $canon, 'type' => 'article',
    'image' => $self . '&img=og', 'image_w' => 1200, 'image_h' => 630, 'image_alt' => $title,
    'jsonld' => [seo_breadcrumbs($crumbs)],
]);
page_top($title, true, $head);
?>
<section class="exhead exhero">
  <div class="wrap">
    <p class="crumbs"><a href="<?= h(seo_url('/examples.php')) ?>"><?= h(t('ex.all')) ?></a> / <?= h($page) ?></p>
    <span class="eyebrow"><?= h(t('ex.eyebrow')) ?></span>
    <h1><?= h($page) ?></h1>
    <?php if ($label !== ''): ?><p class="lead"><?= h($label) ?></p><?php endif; ?>
    <div class="exmeta">
      <?php if ($ds !== null): ?><span class="gchip <?= $grade100($ds, 75, 50) ?>"><?= h(t('ex.meta_design', $ds)) ?></span><?php endif; ?>
      <?php if ($tech !== null): ?><span class="gchip <?= $grade100($tech, 90, 50) ?>"><?= h(t('ex.meta_tech', $tech)) ?></span><?php endif; ?>
      <?php if ($siteSlug !== ''): ?><a class="gchip site" href="<?= h(seo_url('/example.php', ['site' => $siteSlug])) ?>"><?= h(t('exsite.part')) ?> &rarr;</a><?php endif; ?>
    </div>
    <div class="exactions">
      <a class="btn" href="<?= h($self) ?>&amp;view=page" target="_blank" rel="noopener"><?= h(t('ex.open_btn')) ?> &nearr;</a>
      <a class="btn ghost light" href="<?= h(seo_url('/', ['src' => 'example'])) ?>"><?= h(t('ex.try_btn')) ?></a>
    </div>
  </div>
</section>

<section class="section exstage">
  <div class="wrap">
    <div class="exbar">
      <?php if ($hasMobile): ?>
        <div class="vtabs light" role="tablist">
          <button type="button" class="on" data-exview="desktop" role="tab" aria-selected="true"><?= h(t('viewer.desktop')) ?></button>
          <button type="button" data-exview="phone" role="tab" aria-selected="false"><?= h(t('viewer.phone')) ?></button>
        </div>
      <?php endif; ?>
      <span class="exhint"><?= h(t('ex.hint')) ?></span>
    </div>
    <div data-exview-pane="desktop"><?= ba_scroll_slider($self, $hasMobile, t('ex.before_alt', $page), t('ex.after_alt', $page)) ?></div>
    <?php if ($hasMobile): ?>
      <div data-exview-pane="phone" class="exphone" hidden><?= ba_scroll_slider($self, true, t('ex.before_alt', $page), t('ex.after_alt', $page), ' phoneview', '-m') ?></div>
    <?php endif; ?>

    <div class="exgrid flip">
      <?php if ($design && !empty($design['priorities'])): ?>
        <div class="exfixes">
          <h2><?= h(t('ex.fixed')) ?></h2>
          <ol class="fixlist">
          <?php foreach (array_slice($design['priorities'], 0, 3) as $i => $pr): ?>
            <li><span class="fixn"><?= $i + 1 ?></span><div><h3><?= h($pr['title']) ?></h3><p><?= h($pr['fix']) ?></p></div></li>
          <?php endforeach; ?>
          </ol>
        </div>
      <?php endif; ?>
      <?php if ($ds !== null || $tech !== null): ?>
      <div class="exscores">
        <h2><?= h(t('ex.scores')) ?></h2>
        <?php if ($ds !== null): ?>
          <div class="scorecard"><div class="ring <?= $grade100($ds, 75, 50) ?> sm" style="--v:<?= $ds ?>"><span><?= $ds ?></span></div><div><b><?= h(t('res.design_score')) ?></b><span class="muted small"><?= h(t('ex.score_note_design')) ?></span></div></div>
        <?php endif; ?>
        <?php if ($tech !== null): ?>
        <div class="scorecard"><div class="ring <?= $grade100($tech, 90, 50) ?> sm" style="--v:<?= $tech ?>"><span><?= $tech ?></span></div><div><b><?= h(t('res.tech_score')) ?></b><span class="muted small"><?= h(t('ex.score_note_tech')) ?></span></div></div>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    </div>
  </div>
</section>

<?= share_bar($canon) ?>

<?php
require_once __DIR__ . '/lib/gallery_cards.php';
$more = db()->prepare("SELECT url, gallery_slug, gallery_label, design FROM audits WHERE gallery = 1 AND gallery_state = 'public' AND id <> ? ORDER BY gallery_at DESC LIMIT 3");
$more->execute([(int)$a['id']]);
$more = $more->fetchAll();
if ($more): ?>
<section class="section alt exmore-sec">
  <div class="wrap">
    <div class="exbar"><h2><?= h(t('ex.more')) ?></h2><a href="<?= h(seo_url('/examples.php')) ?>"><?= h(t('ex.all')) ?> &rarr;</a></div>
    <div class="gcards three">
      <?php foreach ($more as $r) {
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
  </div>
</section>
<?php endif; ?>

<section class="cta">
  <div class="wrap">
    <h2><?= h(t('ex.cta.h')) ?></h2>
    <p><?= h(t('ex.cta.p')) ?></p>
    <a class="btn big" href="<?= h(seo_url('/', ['src' => 'example'])) ?>"><?= h(t('home.cta.btn')) ?></a>
  </div>
</section>
<script src="compare.js?v=1" defer></script>
<script>
  document.querySelectorAll('[data-exview]').forEach(function (b) {
    b.addEventListener('click', function () {
      var v = b.dataset.exview;
      document.querySelectorAll('[data-exview]').forEach(function (x) { x.classList.toggle('on', x === b); x.setAttribute('aria-selected', x === b); });
      document.querySelectorAll('[data-exview-pane]').forEach(function (p) { p.hidden = p.dataset.exviewPane !== v; });
      window.dispatchEvent(new Event('resize'));
    });
  });
</script>
<?php page_bottom();
