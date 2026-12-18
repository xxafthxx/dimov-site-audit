<?php
require __DIR__ . '/lib/bootstrap.php';
ensure_schema();
$errors = ['url' => 'err.url', 'own' => 'err.own', 'rate' => 'err.rate', 'busy' => 'err.busy'];
$err = isset($errors[$_GET['e'] ?? '']) ? t($errors[$_GET['e']]) : '';
$pPreview = money(plan_price('preview'));
$pFull = money(plan_price('full'));
$pUpgrade = money(plan_price('upgrade'));
// Hero example: real scores for izbiratel.bg (Lighthouse and our own checks, 13 Nov 2026).
$example = [[t('score.speed'), 65, 'mid'], [t('score.seo'), 92, 'good'], [t('score.a11y'), 93, 'good'], [t('score.setup'), 78, 'mid']];
$img = h(cfg('base_url')) . '/img/example';
try {
    $nExamples = (int)db()->query("SELECT COUNT(*) FROM audits WHERE gallery_state = 'public' AND gallery = 1")->fetchColumn();
} catch (Throwable $e) {
    $nExamples = 0; // before the first visit that updates the database
}
$typPage = estimate_credits(['chars' => 5000, 'imgs' => 12, 'nav' => 7, 'cyr' => false]);
$areas = [];
for ($i = 1; $i <= 8; $i++) {
    $areas[] = [t("home.area{$i}.t"), t("home.area{$i}.p")];
}
seo_alternates_for('/');
seo_track_view('home');
$faqArgs = [4 => [(string)cfg('upsell_email')], 6 => [$pPreview, $pUpgrade]];
$faqOrder = [1, 2, 6, 7, 3, 4, 5];
$faqPairs = array_map(fn($i) => [t("home.q{$i}"), t("home.a{$i}x", ...($faqArgs[$i] ?? []))], $faqOrder);
$head = seo_head([
    'title' => t('seo.home.title'),
    'desc' => t('seo.home.desc'),
    'canonical' => seo_url('/'),
    'image' => rtrim((string)cfg('base_url'), '/') . '/img/og-home-' . lang() . '.jpg',
    'image_w' => 1200, 'image_h' => 630, 'image_alt' => t('seo.home.title'),
    'jsonld' => [
        seo_org(),
        seo_app() + ['image' => rtrim((string)cfg('base_url'), '/') . '/img/og-home-' . lang() . '.jpg'],
        ['@type' => 'WebSite', 'name' => (string)cfg('site_name'), 'url' => seo_url('/'), 'inLanguage' => lang(),
         'publisher' => ['@id' => rtrim((string)cfg('base_url'), '/') . '/#org']],
        seo_faq($faqPairs),
    ],
]);
page_top(t('seo.home.title'), true, $head);
?>
<section class="hero" id="top">
  <div class="wrap heroin">
    <div>
      <span class="eyebrow"><?= h(t('home.eyebrow')) ?></span>
      <h1><?= t('home.h1_html') ?></h1>
      <p class="lead"><?= h(t('home.lead', $pPreview)) ?></p>
      <form class="scan" method="post" action="scan.php">
        <input type="text" name="url" placeholder="<?= h(t('home.placeholder')) ?>" required autocomplete="url" aria-label="Website address">
        <button type="submit"><?= h(t('home.button')) ?> &rarr;</button>
        <input type="hidden" name="own" value="" id="ownfield">
        <?php $tags = visit_tags(); ?>
        <input type="hidden" name="src" value="<?= h($tags['source']) ?>">
        <input type="hidden" name="cmp" value="<?= h($tags['campaign']) ?>">
        <input type="hidden" name="cnt" value="<?= h($tags['content']) ?>">
      </form>
      <p class="anyp"><?= h(t('home.anypage')) ?></p>
      <label class="own"><input type="checkbox" id="owncheck"> <span><?= h(t('home.own')) ?></span></label>
      <?php if ($err): ?><p class="error"><?= h($err) ?></p><?php endif; ?>
      <div class="assure"><span><?= h(t('home.a1')) ?></span><span><?= h(t('home.a2')) ?></span><span><?= h(t('home.a3')) ?></span></div>
    </div>
    <div class="heroart" aria-hidden="true">
      <figure class="hbrowser">
        <div class="bar3"><i></i><i></i><i></i><span><?= h(t('home.hero.redesign')) ?></span></div>
        <img src="<?= $img ?>/izbiratel-after.webp" width="1600" height="1000" alt="" fetchpriority="high">
      </figure>
      <figure class="hphone"><img src="<?= $img ?>/izbiratel-after-phone-sm.webp" width="390" height="844" alt=""></figure>
      <div class="hcard">
        <div class="mockhead">
          <div class="ring mid sm" style="--v:85"><span>85</span></div>
          <div><b>izbiratel.bg</b><small><?= h(t('home.hero.card_sub', 19)) ?></small></div>
        </div>
        <?php foreach ($example as [$label, $score, $grade]): ?>
          <div class="cat">
            <div class="cathead"><span><?= h($label) ?></span><span class="<?= $grade ?>"><?= $score ?></span></div>
            <div class="bar"><i class="<?= $grade ?>" style="width:<?= $score ?>%"></i></div>
          </div>
        <?php endforeach; ?>
      </div>
      <span class="hchip"><?= h(t('home.hero.chip')) ?></span>
    </div>
  </div>
</section>

<section class="section" id="how">
  <div class="wrap">
    <div class="sectionhead">
      <span class="eyebrow"><?= h(t('home.how.eyebrow')) ?></span>
      <h2><?= h(t('home.how.h2')) ?></h2>
      <p><?= h(t('home.how.p')) ?></p>
    </div>
    <div class="steps">
      <?php for ($i = 1; $i <= 3; $i++): ?>
        <div class="step"><span class="n"><?= $i ?></span><h3><?= h(t("home.s{$i}.t")) ?></h3><p><?= h(t("home.s{$i}.p")) ?></p></div>
      <?php endfor; ?>
    </div>
  </div>
</section>

<section class="section alt">
  <div class="wrap">
    <div class="sectionhead">
      <span class="eyebrow"><?= h(t('home.areas.eyebrow')) ?></span>
      <h2><?= h(t('home.areas.h2')) ?></h2>
      <p><?= h(t('home.areas.p')) ?></p>
    </div>
    <div class="areas">
      <?php foreach ($areas as [$name, $text]): ?>
        <div class="area"><b><?= h($name) ?></b><span><?= h($text) ?></span></div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<section class="section">
  <div class="wrap">
    <div class="sectionhead">
      <span class="eyebrow"><?= h(t('home.re.eyebrow')) ?></span>
      <h2><?= h(t('home.re.h2')) ?></h2>
      <p><?= h(t('home.re.p')) ?></p>
    </div>
    <div class="baslide scroll" data-compare data-scroll>
      <div class="bascroll" tabindex="0" aria-label="<?= h(t('home.re.scroll_aria')) ?>">
        <div class="bastage">
          <picture><source media="(max-width:640px)" srcset="<?= $img ?>/izbiratel-before-phone.webp"><img src="<?= $img ?>/izbiratel-before.webp" width="1600" height="1000" alt="<?= h(t('home.re.before_alt')) ?>" loading="lazy"></picture>
          <picture class="after"><source media="(max-width:640px)" srcset="<?= $img ?>/izbiratel-after-phone.webp"><img src="<?= $img ?>/izbiratel-after.webp" width="1600" height="1000" alt="<?= h(t('home.re.after_alt')) ?>" loading="lazy"></picture>
          <span class="balabel l"><?= h(t('home.re.after')) ?></span>
          <span class="balabel r"><?= h(t('home.re.before')) ?></span>
          <span class="bahandle" aria-hidden="true"></span>
          <input type="range" min="0" max="100" value="45" aria-label="<?= h(t('home.re.slider')) ?>">
          <span class="bahint" aria-hidden="true"><?= h(t('home.re.scroll_hint')) ?></span>
          <span class="baprogress" aria-hidden="true"><i></i></span>
        </div>
        <div class="baspacer"></div>
      </div>
    </div>
    <div class="banotes">
      <p class="bacase"><?= h(t('home.re.case')) ?></p>
      <div><b><?= h(t('home.re.before')) ?></b><span><?= h(t('home.re.before_p')) ?></span></div>
      <div><b><?= h(t('home.re.after')) ?></b><span><?= h(t('home.re.after_p')) ?></span></div>
    </div>
    <p class="moreex"><?php if ($nExamples > 0): ?><a href="<?= h(seo_url('/examples.php')) ?>"><?= h(t('home.re.more', $nExamples)) ?> &rarr;</a> &nbsp;·&nbsp; <?php endif; ?><a href="<?= h(seo_landing_url()) ?>"><?= h(t('home.re.how_link')) ?> &rarr;</a></p>
  </div>
</section>

<section class="section alt" id="who">
  <div class="wrap">
    <div class="sectionhead">
      <span class="eyebrow"><?= h(t('home.who.eyebrow')) ?></span>
      <h2><?= h(t('home.who.h2')) ?></h2>
      <p><?= h(t('home.who.p')) ?></p>
    </div>
    <div class="who">
      <?php foreach (['biz' => '<path d="M3 21h18M5 21V8l7-4 7 4v13M9 21v-6h6v6"/>', 'designer' => '<path d="M12 19l7-7 3 3-7 7-3-3z"/><path d="M18 13l-1.5-7.5L2 2l3.5 14.5L13 18l5-5z"/><path d="M2 2l7.586 7.586"/><circle cx="11" cy="11" r="2"/>', 'marketer' => '<path d="M3 3v18h18"/><path d="M7 15l4-4 3 3 6-6"/>', 'shop' => '<path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><path d="M3 6h18"/><path d="M16 10a4 4 0 0 1-8 0"/>', 'plan' => '<path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/>', 'org' => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>'] as $k => $svg): ?>
        <div class="whocard">
          <span class="whoic" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><?= $svg ?></svg></span>
          <h3><?= h(t("home.who.{$k}.t")) ?></h3>
          <p><?= h(t("home.who.{$k}.p")) ?></p>
          <span class="whouse"><?= h(t("home.who.{$k}.use")) ?></span>
        </div>
      <?php endforeach; ?>
    </div>
    <p class="whonot"><b><?= h(t('home.who.not_t')) ?></b> <?= h(t('home.who.not_p')) ?></p>
  </div>
</section>

<section class="section" id="pricing">
  <div class="wrap">
    <div class="sectionhead">
      <span class="eyebrow"><?= h(t('home.price.eyebrow')) ?></span>
      <h2><?= h(t('home.price.h2', $pPreview)) ?></h2>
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
    <a class="packstrip" href="site.php">
      <span><b><?= h(t('home.site.t')) ?></b> <?= h(t('home.site.p', credits_money($typPage))) ?></span>
      <span class="go"><?= h(t('home.site.btn')) ?> &rarr;</span>
    </a>
  </div>
</section>

<section class="section alt" id="faq">
  <div class="wrap">
    <div class="sectionhead">
      <span class="eyebrow"><?= h(t('home.faq.eyebrow')) ?></span>
      <h2><?= h(t('home.faq.h2')) ?></h2>
    </div>
    <div class="faq">
      <?php foreach ($faqPairs as [$q, $a]): ?>
        <details><summary><?= h($q) ?></summary><p><?= h($a) ?></p></details>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<section class="cta">
  <div class="wrap">
    <h2><?= h(t('home.cta.h2')) ?></h2>
    <p><?= h(t('home.cta.p')) ?></p>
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
<script src="compare.js?v=1" defer></script>
<?php page_bottom();
