<?php
// The whole redesigned site in one viewer: every page in a list, a desktop / tablet / phone frame,
// and working menu links between the pages. The owner opens it from site.php; anyone with the
// private link (?k=…) can view it, for example a client, but only the owner can download the pack.
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/site.php';
require __DIR__ . '/lib/sitepack.php';
ensure_schema();
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header('Cache-Control: private, no-store');

$id = (int)($_REQUEST['id'] ?? 0);
$k = (string)($_REQUEST['k'] ?? '');
$g = (string)($_GET['g'] ?? '');
$me = current_user();
$owner = false;
$scan = null;
// A whole site in the public gallery: anyone can click through the pages its owner agreed to show.
if ($g !== '') {
    $scan = site_by_gallery($g);
    if (!$scan) {
        http_response_code(404);
        exit('Not found');
    }
    $id = (int)$scan['id'];
} elseif ($k !== '') {
    $scan = site_by_share($id, $k);
}
if (!$scan) {
    $me = require_login();
    $scan = site_scan($id, (int)$me['id']);
    if (!$scan || !in_array($scan['status'], ['ordered', 'finished'], true)) {
        http_response_code(404);
        exit('Not found');
    }
}
$owner = $g === '' && $me && (int)$scan['user_id'] === (int)$me['id'];
// A new private link: the old one stops working.
if ($owner && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'renew' && csrf_ok()) {
    $k = site_share_key($scan, true);
    redirect('/sitepreview.php?id=' . $id . '&k=' . $k . '&renewed=1');
}
$k = $owner ? site_share_key($scan) : $k;
// The owner's (or their private link's) view includes the live-preview tier's pages, protected; the gallery only complete ones.
$pages = site_pack_pages($id, $g !== '', $g === '');
$anyLocked = in_array(true, array_column($pages, 'locked'), true);
$anyFull = in_array(false, array_column($pages, 'locked'), true);
$q = $g !== '' ? 'g=' . rawurlencode($g) : 'id=' . $id . '&k=' . $k;
$host = site_host((string)$scan['url']);
$base = (string)cfg('base_url');
$shareUrl = $base . '/sitepreview.php?id=' . $id . '&k=' . $k;
$start = (string)($_GET['p'] ?? '');
if (!in_array($start, array_column($pages, 'key'), true)) {
    $start = $pages[0]['key'] ?? '';
}
$startPage = $pages[array_search($start, array_column($pages, 'key'))] ?? null;
$startV = $startPage ? site_page_version($startPage, (int)($_GET['v'] ?? 0)) : null;
$src = fn(string $key, int $v = 0): string => 'sitepage.php?' . $q . '&p=' . rawurlencode($key) . ($v ? '&v=' . $v : '');
$icon = [
    'desktop' => '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="2.5" y="4" width="19" height="13" rx="2"/><path d="M8 21h8M12 17v4"/></svg>',
    'tablet' => '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4.5" y="2.5" width="15" height="19" rx="2.5"/><path d="M11 18.5h2"/></svg>',
    'phone' => '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="7" y="2.5" width="10" height="19" rx="2.5"/><path d="M11 18.5h2"/></svg>',
];
?><!doctype html>
<html lang="<?= h(lang()) ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= h(t('sv.title', $host)) ?> | <?= h(cfg('site_name')) ?></title>
<link rel="stylesheet" href="<?= h(cfg('base_url')) ?>/fonts/fonts.css?v=1">
<link rel="stylesheet" href="<?= h($base) ?>/style.css?v=34"></head>
<body class="sv">
<?php if (!$pages): ?>
  <main class="sv-empty"><h1><?= h(t('sv.none')) ?></h1><p><a class="btn" href="<?= h($base) ?>/site.php?id=<?= $id ?>"><?= h(t('sv.back')) ?></a></p></main>
<?php else: ?>
<header class="sv-top">
  <?php if ($owner): ?>
    <a class="sv-back" href="<?= h($base) ?>/site.php?id=<?= $id ?>" title="<?= h(t('sv.back')) ?>" aria-label="<?= h(t('sv.back')) ?>">
      <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 5l-7 7 7 7"/></svg></a>
  <?php elseif ($g !== ''): ?>
    <a class="sv-back" href="<?= h($base) ?>/example.php?site=<?= h(rawurlencode($g)) ?>" title="<?= h(t('ex.all')) ?>" aria-label="<?= h(t('ex.all')) ?>">
      <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 5l-7 7 7 7"/></svg></a>
  <?php else: ?>
    <a class="sv-back brandmark" href="<?= h($base) ?>/" aria-label="<?= h(cfg('site_name')) ?>">
      <svg viewBox="0 0 26 26" aria-hidden="true"><circle cx="13" cy="13" r="10" fill="none" stroke="currentColor" stroke-opacity=".3" stroke-width="4"/><path d="M13 3a10 10 0 0 1 9.5 13" fill="none" stroke="#ff5a1f" stroke-width="4" stroke-linecap="round"/></svg></a>
  <?php endif; ?>
  <button type="button" class="sv-ib sv-sidebtn" id="sv-sidebtn" title="<?= h(t('sv.toggle_pages')) ?>" aria-label="<?= h(t('sv.toggle_pages')) ?>" aria-expanded="true">
    <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2.5"/><path d="M9 4v16"/></svg></button>
  <div class="sv-site"><b><?= h($host) ?></b><span><?= h(t('sv.sub', count($pages))) ?></span></div>

  <div class="sv-nav">
    <button type="button" class="sv-ib" id="sv-prev" title="<?= h(t('sv.prev')) ?>" aria-label="<?= h(t('sv.prev')) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 5l-7 7 7 7"/></svg></button>
    <label class="sv-pick"><span class="sr"><?= h(t('sv.page')) ?></span>
      <select id="sv-pick">
        <?php foreach ($pages as $p): ?><option value="<?= h($p['key']) ?>"<?= $p['key'] === $start ? ' selected' : '' ?>><?= h(($p['path'] === '/' ? t('sv.home') : $p['path']) . ($p['locked'] ? ' · ' . t('sv.locked') : '')) ?></option><?php endforeach; ?>
      </select></label>
    <button type="button" class="sv-ib" id="sv-next" title="<?= h(t('sv.next')) ?>" aria-label="<?= h(t('sv.next')) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 5l7 7-7 7"/></svg></button>
    <label class="sv-pick sv-ver" id="sv-verwrap"<?= ($startPage && count($startPage['versions']) > 1) ? '' : ' hidden' ?>><span class="sr"><?= h(t('sv.version')) ?></span>
      <select id="sv-ver"></select></label>
  </div>

  <div class="sv-dev" role="group" aria-label="<?= h(t('sv.device')) ?>">
    <?php foreach (['desktop', 'tablet', 'phone'] as $d): ?>
      <button type="button" data-dev="<?= $d ?>" title="<?= h(t('sv.' . $d)) ?>" aria-label="<?= h(t('sv.' . $d)) ?>" aria-pressed="<?= $d === 'desktop' ? 'true' : 'false' ?>"><?= $icon[$d] ?></button>
    <?php endforeach; ?>
  </div>

  <div class="sv-act">
    <a class="sv-btn ghost" id="sv-open" href="<?= h($src($start, $startV ? $startV['v'] : 0)) ?>" target="_blank" rel="noopener" title="<?= h(t('sv.open')) ?>"<?= !empty($startV['locked']) ? ' hidden' : '' ?>>
      <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"/></svg><span><?= h(t('sv.open_s')) ?></span></a>
    <?php if ($owner): ?>
      <button type="button" class="sv-btn ghost" id="sv-share-btn"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="18" cy="5" r="2.5"/><circle cx="6" cy="12" r="2.5"/><circle cx="18" cy="19" r="2.5"/><path d="M8.2 10.8l7.6-4.4M8.2 13.2l7.6 4.4"/></svg><span><?= h(t('sv.share')) ?></span></button>
      <?php if ($anyFull): ?><a class="sv-btn" href="<?= h($base) ?>/site.php?id=<?= $id ?>&amp;zip=1"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m0 0-5-5m5 5 5-5M4 19h16"/></svg><span><?= h(t('sv.pack')) ?></span></a><?php endif; ?>
    <?php else: ?>
      <a class="sv-btn sv-cta" href="<?= h($base) ?>/?src=<?= $g !== '' ? 'gallery-site' : 'sitepreview' ?>"><span><?= h(t('sv.cta')) ?></span></a>
    <?php endif; ?>
  </div>
</header>

<div class="sv-body">
  <aside class="sv-side" aria-label="<?= h(t('sv.pages')) ?>">
    <h2><?= h(t('sv.pages')) ?> <span><?= count($pages) ?></span></h2>
    <ol id="sv-list">
      <?php foreach ($pages as $i => $p): ?>
        <li><a href="?<?= h($q) ?>&amp;p=<?= h(rawurlencode($p['key'])) ?>" data-key="<?= h($p['key']) ?>" data-path="<?= h($p['path']) ?>"<?= $p['key'] === $start ? ' aria-current="page"' : '' ?>>
          <span class="n"><?= $i + 1 ?></span>
          <span class="t"><b><?= h($p['path'] === '/' ? t('sv.home') : $p['path']) ?><?php if ($p['locked']): ?> <em class="sv-lock"><?= h(t('sv.locked')) ?></em><?php endif; ?></b><?php if ($p['title'] !== ''): ?><small><?= h($p['title']) ?></small><?php endif; ?></span></a></li>
      <?php endforeach; ?>
    </ol>
    <p class="sv-tip"><?= h(t('sv.tip')) ?></p>
    <?php if ($anyLocked): ?><p class="sv-tip"><?= h(t('sv.locked_tip')) ?></p><?php endif; ?>
  </aside>

  <main class="sv-stage" id="sv-stage">
    <div class="sv-frame loading" id="sv-frame" data-dev="desktop">
      <div class="sv-chrome"><i></i><i></i><i></i>
        <span class="sv-url"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg><span id="sv-url"><?= h($host . ($start !== '' ? ($pages[array_search($start, array_column($pages, 'key'))]['path'] ?? '/') : '/')) ?></span></span>
        <span class="sv-size" id="sv-size" title="<?= h(t('sv.size_tip')) ?>"></span></div>
      <div class="sv-view" id="sv-view">
        <div class="sv-scaler" id="sv-scaler"><iframe id="sv-if" src="<?= h($src($start, $startV ? $startV['v'] : 0)) ?>" title="<?= h(t('sv.title', $host)) ?>" loading="eager"></iframe></div>
        <div class="sv-loading" aria-hidden="true"><span></span></div>
      </div>
      <div class="sv-grip" id="sv-grip" role="separator" aria-orientation="vertical" tabindex="0" title="<?= h(t('sv.grip')) ?>" aria-label="<?= h(t('sv.grip')) ?>"><span></span></div>
    </div>
    <div class="sv-shield" id="sv-shield"></div>
  </main>
</div>

<?php if ($owner): ?>
<dialog class="sv-dialog" id="sv-share">
  <form method="dialog" class="sv-x"><button aria-label="<?= h(t('sv.close')) ?>">&times;</button></form>
  <h2><?= h(t('sv.share_h')) ?></h2>
  <p class="muted"><?= h(t('sv.share_p')) ?></p>
  <div class="sv-copy"><input type="text" readonly value="<?= h($shareUrl) ?>" id="sv-link" aria-label="<?= h(t('sv.share_h')) ?>">
    <button type="button" class="btn small" id="sv-copy" data-done="<?= h(t('sv.copied')) ?>"><?= h(t('sv.copy')) ?></button></div>
  <form method="post" action="sitepreview.php" class="sv-renew" onsubmit="return confirm(<?= h(json_encode(t('sv.renew_confirm'), JSON_UNESCAPED_UNICODE)) ?>)">
    <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="renew">
    <button type="submit" class="linkbtn"><?= h(t('sv.renew')) ?></button> <span class="muted small"><?= h(t('sv.renew_p')) ?></span>
  </form>
</dialog>
<?php endif; ?>

<script>
(() => {
  const pages = <?= json_encode(array_map(fn($p) => ['key' => $p['key'], 'path' => $p['path'], 'def' => $p['def'],
      'vs' => array_map(fn($v) => ['v' => $v['v'], 'locked' => $v['locked'], 'd' => date('d.m', strtotime($v['time']))], $p['versions'])], $pages), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_UNESCAPED_SLASHES) ?>;
  const host = <?= json_encode($host, JSON_HEX_TAG) ?>, base = <?= json_encode('sitepage.php?' . $q . '&p=', JSON_HEX_TAG | JSON_UNESCAPED_SLASHES) ?>;
  const $ = s => document.getElementById(s);
  const frame = $('sv-frame'), ifr = $('sv-if'), pick = $('sv-pick'), url = $('sv-url'), open = $('sv-open');
  const links = [...document.querySelectorAll('#sv-list a')];
  let cur = <?= json_encode($start, JSON_HEX_TAG) ?>, curV = <?= (int)($startV['v'] ?? 0) ?>;
  const verWrap = $('sv-verwrap'), ver = $('sv-ver');
  const T = <?= json_encode(['opt' => t('sv.ver_opt'), 'newest' => t('sv.ver_newest'), 'locked' => t('sv.locked')], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
  const src = (key, v) => base + encodeURIComponent(key) + (v ? '&v=' + v : '');
  // The versions of the current page in the version picker (only shown when there is more than one).
  const fillVer = (p, v) => {
    verWrap.hidden = p.vs.length < 2;
    ver.innerHTML = '';
    p.vs.forEach(x => {
      const o = document.createElement('option');
      o.value = x.v;
      o.textContent = (x.v === p.vs.length ? T.newest.replace('%d', x.v) : T.opt.replace('%1$d', x.v).replace('%2$s', x.d)) + (x.locked ? ' · ' + T.locked : '');
      ver.appendChild(o);
    });
    ver.value = v;
  };

  // Show a page (and version) as current: list, pickers, address bar, "open in new tab", and the address of this viewer.
  const mark = (key, v) => {
    const i = pages.findIndex(p => p.key === key);
    if (i < 0) return;
    const p = pages[i], x = p.vs.find(y => y.v === +v) || p.vs[p.def - 1];
    cur = key; curV = x.v;
    links.forEach(a => a.dataset.key === key ? a.setAttribute('aria-current', 'page') : a.removeAttribute('aria-current'));
    pick.value = key; url.textContent = host + p.path; open.href = src(key, x.v); open.hidden = !!x.locked;
    fillVer(p, x.v);
    $('sv-prev').disabled = i === 0; $('sv-next').disabled = i === pages.length - 1;
    const u = new URL(location.href); u.searchParams.set('p', key); u.searchParams.delete('renewed');
    x.v === p.def ? u.searchParams.delete('v') : u.searchParams.set('v', x.v); history.replaceState(null, '', u);
    const a = links[i]; if (a) a.scrollIntoView({block: 'nearest'});
  };
  const go = (key, v) => {
    const p = pages.find(q => q.key === key); if (!p) return;
    v = +v || p.def;
    if (key === cur && v === curV && ifr.dataset.loaded) return;
    frame.classList.add('loading'); ifr.src = src(key, v); mark(key, v);
  };
  ver.addEventListener('change', () => go(cur, +ver.value));
  mark(cur, curV);

  ifr.addEventListener('load', () => { frame.classList.remove('loading'); ifr.dataset.loaded = '1'; });
  // A link clicked inside the page: the page tells us which redesigned page it now shows.
  addEventListener('message', e => {
    if (e.source !== ifr.contentWindow || !e.data || e.data.sa !== 'page') return;
    frame.classList.remove('loading');
    mark(String(e.data.key), e.data.v);
  });
  links.forEach(a => a.addEventListener('click', e => { e.preventDefault(); go(a.dataset.key); }));
  pick.addEventListener('change', () => go(pick.value));
  const step = d => { const i = pages.findIndex(p => p.key === cur) + d; if (pages[i]) go(pages[i].key); };
  $('sv-prev').addEventListener('click', () => step(-1));
  $('sv-next').addEventListener('click', () => step(1));
  addEventListener('keydown', e => {
    if (e.target.closest && e.target.closest('input,select,textarea') || e.metaKey || e.ctrlKey) return;
    if (e.key === 'ArrowLeft' || e.key === '[') step(-1);
    if (e.key === 'ArrowRight' || e.key === ']') step(1);
  });

  // ---- Screen size ----------------------------------------------------------------------
  // The page is shown at a real screen width (1440px for desktop, or any width dragged with the
  // handle) and scaled down to fit, so the whole desktop layout is visible, not a squeezed one.
  const PRESET = {desktop: 1440, tablet: 820, phone: 390};
  const stage = $('sv-stage'), view = $('sv-view'), scaler = $('sv-scaler'), size = $('sv-size'), grip = $('sv-grip'), shield = $('sv-shield');
  const devs = [...document.querySelectorAll('.sv-dev button')];
  const store = (k, v) => { try { localStorage.setItem(k, v); } catch (e) {} };
  const read = k => { try { return localStorage.getItem(k); } catch (e) { return null; } };
  let W = +read('sv-w') || PRESET.desktop, scale = 1;
  const small = () => innerWidth < 860;
  const layout = () => {
    if (small()) { frame.style.width = ''; scaler.style.cssText = ''; frame.dataset.dev = 'phone'; return; }
    const cs = getComputedStyle(stage);
    const availW = stage.clientWidth - parseFloat(cs.paddingLeft) - parseFloat(cs.paddingRight) - 28;
    const availH = stage.clientHeight - parseFloat(cs.paddingTop) - parseFloat(cs.paddingBottom) - frame.querySelector('.sv-chrome').offsetHeight;
    scale = Math.min(1, availW / W);
    frame.style.width = Math.round(W * scale) + 'px';
    view.style.height = Math.round(availH) + 'px';
    scaler.style.width = W + 'px';
    scaler.style.height = Math.round(availH / scale) + 'px';
    scaler.style.transform = scale < 1 ? 'scale(' + scale + ')' : '';
    frame.dataset.dev = W <= 480 ? 'phone' : W <= 1024 ? 'tablet' : 'desktop';
    size.textContent = W + ' × ' + Math.round(availH / scale) + (scale < 1 ? ' · ' + Math.round(scale * 100) + '%' : '');
    devs.forEach(b => b.setAttribute('aria-pressed', String(PRESET[b.dataset.dev] === W)));
  };
  const setW = w => { W = Math.round(Math.max(320, Math.min(2560, w))); store('sv-w', W); layout(); };
  devs.forEach(b => b.addEventListener('click', () => setW(PRESET[b.dataset.dev])));
  new ResizeObserver(layout).observe(stage);

  // Drag the handle to any width; double-click it to go back to desktop.
  let drag = null;
  grip.addEventListener('pointerdown', e => {
    drag = {x: e.clientX, w: W, s: scale}; grip.setPointerCapture(e.pointerId); shield.hidden = false; document.body.classList.add('sv-dragging');
  });
  grip.addEventListener('pointermove', e => { if (drag) setW(drag.w + (e.clientX - drag.x) * 2 / drag.s); });
  const stop = () => { drag = null; shield.hidden = true; document.body.classList.remove('sv-dragging'); };
  grip.addEventListener('pointerup', stop); grip.addEventListener('pointercancel', stop);
  grip.addEventListener('dblclick', () => setW(PRESET.desktop));
  grip.addEventListener('keydown', e => {
    if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') { e.preventDefault(); e.stopPropagation(); setW(W + (e.key === 'ArrowRight' ? 1 : -1) * (e.shiftKey ? 100 : 20)); }
  });
  shield.hidden = true;

  // Hide or show the page list for more room; remembered on this browser.
  const sideBtn = $('sv-sidebtn');
  const setSide = open => { document.body.classList.toggle('sv-noside', !open); sideBtn.setAttribute('aria-expanded', String(open)); store('sv-side', open ? '1' : '0'); };
  sideBtn.addEventListener('click', () => setSide(document.body.classList.contains('sv-noside')));
  if (read('sv-side') === '0') setSide(false);
  layout();

  // Sharing the private link.
  const dlg = $('sv-share');
  if (dlg) {
    $('sv-share-btn').addEventListener('click', () => dlg.showModal());
    $('sv-copy').addEventListener('click', async () => {
      const b = $('sv-copy'), was = b.textContent;
      try { await navigator.clipboard.writeText($('sv-link').value); } catch (e) { $('sv-link').select(); document.execCommand('copy'); }
      b.textContent = b.dataset.done; setTimeout(() => b.textContent = was, 1800);
    });
    dlg.addEventListener('click', e => { if (e.target === dlg) dlg.close(); });
    <?php if (isset($_GET['renewed'])): ?>dlg.showModal();<?php endif; ?>
  }
  mark(cur);
})();
</script>
<?php endif; ?>
</body></html>
