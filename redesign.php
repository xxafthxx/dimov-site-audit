<?php
// Landing page for "AI website redesign": what the redesign is, how it works, prices, real examples and a FAQ.
// One address per language (see .htaccess): /ai-website-redesign (English) and /ai-redizain-na-sait (Bulgarian).
require __DIR__ . '/lib/bootstrap.php';
ensure_schema();

$forced = (string)($_GET['l'] ?? '');
if (isset(available_langs()[$forced])) {
    lang($forced);
} elseif (!isset($_GET['lang'])) {
    // Opened as redesign.php without a language: send to the clean address for the visitor's language.
    redirect(substr(seo_landing_url(), strlen((string)cfg('base_url'))));
}
$pPreview = money(plan_price('preview'));
$pFull = money(plan_price('full'));
$self = seo_landing_url();
seo_alternates(['en' => seo_landing_url('en'), 'bg' => seo_landing_url('bg')]);
seo_track_view('landing:redesign');

// Real examples only: the newest published single pages.
$ex = [];
try {
    $ex = db()->query("SELECT url, gallery_slug, gallery_label FROM audits WHERE gallery = 1 AND gallery_state = 'public' AND gallery_slug IS NOT NULL
                       ORDER BY gallery_at DESC LIMIT 3")->fetchAll();
} catch (Throwable $e) {
}

$faq = [];
$args = [4 => [$pFull, $pPreview], 6 => [$pPreview, $pFull]];
for ($i = 1; $i <= 8; $i++) {
    $faq[] = [t("lp.q{$i}"), t("lp.a{$i}", ...($args[$i] ?? []))];
}
$home = seo_url('/');
$head = seo_head([
    'title' => t('lp.title'),
    'desc' => t('lp.desc', $pPreview),
    'canonical' => $self,
    'image' => rtrim((string)cfg('base_url'), '/') . '/img/og-home-' . lang() . '.jpg',
    'image_w' => 1200, 'image_h' => 630,
    'jsonld' => [
        seo_breadcrumbs([t('ex.crumb_home') => $home, t('lp.eyebrow') => $self]),
        seo_faq($faq),
    ],
]);
page_top(t('lp.title'), true, $head);
$src = current_source();
?>
<section class="hero lp" id="top">
  <div class="wrap heroin">
    <div>
      <span class="eyebrow"><?= h(t('lp.eyebrow')) ?></span>
      <h1><?= t('lp.h1_html') ?></h1>
      <p class="lead"><?= h(t('lp.lead', $pPreview)) ?></p>
      <form class="scan" method="post" action="scan.php">
        <input type="text" name="url" placeholder="<?= h(t('home.placeholder')) ?>" required autocomplete="url" aria-label="<?= h(t('home.placeholder')) ?>">
        <button type="submit"><?= h(t('home.button')) ?> &rarr;</button>
        <input type="hidden" name="own" value="" id="ownfield">
        <input type="hidden" name="src" value="<?= h($src === 'direct' ? 'landing' : $src) ?>">
        <input type="hidden" name="cmp" value="<?= h(visit_tags()['campaign']) ?>">
        <input type="hidden" name="cnt" value="<?= h(visit_tags()['content']) ?>">
      </form>
      <label class="own"><input type="checkbox" id="owncheck"> <span><?= h(t('home.own')) ?></span></label>
      <div class="assure"><span><?= h(t('home.a1')) ?></span><span><?= h(t('home.a2')) ?></span><span><?= h(t('home.a3')) ?></span></div>
    </div>
    <div class="heroart" aria-hidden="true">
      <figure class="hbrowser">
        <div class="bar3"><i></i><i></i><i></i><span><?= h(t('home.hero.redesign')) ?></span></div>
        <img src="img/example/izbiratel-after.webp" width="1600" height="1000" alt="" fetchpriority="high">
      </figure>
      <figure class="hphone"><img src="img/example/izbiratel-after-phone-sm.webp" width="390" height="844" alt=""></figure>
    </div>
  </div>
</section>

<section class="section" id="how">
  <div class="wrap">
    <div class="sectionhead">
      <span class="eyebrow"><?= h(t('lp.how.eyebrow')) ?></span>
      <h2><?= h(t('lp.how.h2')) ?></h2>
    </div>
    <ol class="steps five">
      <?php for ($i = 1; $i <= 5; $i++): ?>
        <li class="step"><span class="n"><?= $i ?></span><h3><?= h(t("lp.st{$i}.t")) ?></h3><p><?= h(t("lp.st{$i}.p")) ?></p></li>
      <?php endfor; ?>
    </ol>
  </div>
</section>

<section class="section alt">
  <div class="wrap">
    <div class="sectionhead">
      <span class="eyebrow"><?= h(t('lp.keep.eyebrow')) ?></span>
      <h2><?= h(t('lp.keep.h2')) ?></h2>
    </div>
    <div class="areas lpkeep">
      <?php for ($i = 1; $i <= 4; $i++): ?>
        <div class="area"><h3><?= h(t("lp.keep{$i}.t")) ?></h3><span><?= h(t("lp.keep{$i}.p")) ?></span></div>
      <?php endfor; ?>
    </div>
  </div>
</section>

<?php if ($ex): ?>
<section class="section">
  <div class="wrap">
    <div class="sectionhead">
      <span class="eyebrow"><?= h(t('lp.ex.eyebrow')) ?></span>
      <h2><?= h(t('lp.ex.h2')) ?></h2>
    </div>
    <div class="excards">
      <?php foreach ($ex as $r):
          $page = preg_replace('~^https?://(www\.)?~i', '', rtrim((string)$r['url'], '/'));
          $href = seo_url('/example.php', ['s' => (string)$r['gallery_slug']]);
          $pic = 'example.php?s=' . rawurlencode((string)$r['gallery_slug']); ?>
        <a class="excard" href="<?= h($href) ?>">
          <span class="exthumbs">
            <img src="<?= h($pic) ?>&amp;img=before" alt="<?= h(t('ex.before_alt', $page)) ?>" loading="lazy">
            <img src="<?= h($pic) ?>&amp;img=after" alt="<?= h(t('ex.after_alt', $page)) ?>" loading="lazy">
          </span>
          <b><?= h($page) ?></b>
          <?php if (trim((string)$r['gallery_label']) !== ''): ?><span class="muted small"><?= h((string)$r['gallery_label']) ?></span><?php endif; ?>
        </a>
      <?php endforeach; ?>
    </div>
    <p class="moreex"><a href="<?= h(seo_url('/examples.php')) ?>"><?= h(t('lp.ex.all')) ?> &rarr;</a></p>
  </div>
</section>
<?php endif; ?>

<section class="section alt" id="pricing">
  <div class="wrap">
    <div class="sectionhead">
      <span class="eyebrow"><?= h(t('lp.price.eyebrow')) ?></span>
      <h2><?= h(t('lp.price.h2')) ?></h2>
      <p><?= h(t('lp.price.p', $pPreview, $pFull)) ?></p>
    </div>
    <div class="pricing three">
      <div class="plan">
        <h3><?= h(t('home.plan1.t')) ?></h3>
        <div class="price"><?= h(t('home.plan1.price')) ?></div>
        <ul><?php for ($i = 1; $i <= 4; $i++): ?><li><?= h(t("home.plan1.li{$i}")) ?></li><?php endfor; ?></ul>
      </div>
      <div class="plan">
        <h3><?= h(t('home.plan2.t')) ?></h3>
        <div class="price"><?= h($pPreview) ?> <small><?= h(t('home.plan2.once')) ?></small></div>
        <ul><?php for ($i = 1; $i <= 3; $i++): ?><li><?= h(t("home.plan2.li{$i}")) ?></li><?php endfor; ?></ul>
      </div>
      <div class="plan best">
        <span class="badge"><?= h(t('home.plan3.badge')) ?></span>
        <h3><?= h(t('home.plan3.t')) ?></h3>
        <div class="price"><?= h($pFull) ?> <small><?= h(t('home.plan2.once')) ?></small></div>
        <ul><?php for ($i = 1; $i <= 5; $i++): ?><li><?= h(t("home.plan3.li{$i}")) ?></li><?php endfor; ?></ul>
      </div>
    </div>
  </div>
</section>

<section class="section" id="faq">
  <div class="wrap">
    <div class="sectionhead">
      <span class="eyebrow"><?= h(t('home.faq.eyebrow')) ?></span>
      <h2><?= h(t('lp.faq.h2')) ?></h2>
    </div>
    <div class="faq">
      <?php foreach ($faq as [$q, $a]): ?>
        <details><summary><?= h($q) ?></summary><p><?= h($a) ?></p></details>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<section class="cta">
  <div class="wrap">
    <h2><?= h(t('lp.cta.h2')) ?></h2>
    <p><?= h(t('lp.cta.p')) ?></p>
    <a class="btn big" href="#top" onclick="window.scrollTo({top:0,behavior:'smooth'});document.querySelector('.scan input').focus();return false;"><?= h(t('home.cta.btn')) ?></a>
  </div>
</section>
<script>
  // The permission checkbox sits outside the form for layout; mirror it into the form.
  const check = document.getElementById('owncheck'), field = document.getElementById('ownfield');
  check.addEventListener('change', () => { field.value = check.checked ? '1' : ''; });
  document.querySelector('.scan').addEventListener('submit', (e) => {
    if (!check.checked) { e.preventDefault(); check.focus(); check.closest('label').style.color = '#ffb4a6'; }
  });
</script>
<?php page_bottom();
