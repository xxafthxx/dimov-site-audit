<?php
// Whole-site redesigns: enter a site, see every page found with its price in credits,
// pick the pages and pay from the credit balance. Each page becomes its own report.
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/site.php';
ensure_schema();
$me = current_user();
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

// ---- Start a scan ----------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'scan') {
    if (!$me) {
        redirect('/login.php?next=' . rawurlencode('/site.php'));
    }
    $url = trim((string)($_POST['url'] ?? ''));
    if ($url !== '' && !preg_match('~^https?://~i', $url)) {
        $url = 'https://' . $url;
    }
    if (!csrf_ok() || empty($_POST['own'])) {
        redirect('/site.php?e=own');
    }
    if ($url === '' || strlen($url) > 500 || safe_host_ip($url) === null) {
        redirect('/site.php?e=url');
    }
    $st = db()->prepare('SELECT COUNT(*) FROM site_scans WHERE user_id = ? AND created_at > ?');
    $st->execute([$me['id'], db_time(-86400)]);
    if ((int)$st->fetchColumn() >= (int)(cfg('site_scans_per_day') ?: 10)) {
        redirect('/site.php?e=rate');
    }
    db()->prepare("INSERT INTO site_scans (user_id, url, status, created_at) VALUES (?, ?, 'new', ?)")->execute([$me['id'], $url, db_time()]);
    redirect('/site.php?id=' . (int)db()->lastInsertId());
}

$scan = null;
if (isset($_REQUEST['id'])) {
    $me = require_login();
    $scan = site_scan((int)$_REQUEST['id'], (int)$me['id']);
    if (!$scan) {
        http_response_code(404);
        page_top(t('res.notfound'));
        echo '<section class="wait"><h1>' . h(t('res.notfound')) . '</h1><p><a class="btn" href="site.php">' . h(t('site.new')) . '</a></p></section>';
        page_bottom();
        exit;
    }
}
$pages = $scan ? (json_decode((string)($scan['pages'] ?? ''), true) ?: []) : [];
$self = $scan ? '/site.php?id=' . (int)$scan['id'] : '/site.php';

// ---- Place the order -------------------------------------------------------------------
if ($scan && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'order') {
    if (!csrf_ok() || empty($_POST['agree'])) {
        redirect($self . '&e=agree');
    }
    $chosen = array_values(array_filter(array_map('strval', (array)($_POST['p'] ?? []))));
    $oneLook = !empty($_POST['onelook']);
    [$total] = site_order_quote($pages, $chosen, $oneLook);
    if ($total === 0) {
        redirect($self . '&e=none');
    }
    if (user_credits((int)$me['id']) < $total) {
        redirect('/credits.php?need=' . $total . '&back=' . rawurlencode($self));
    }
    $n = place_site_order($me, $scan, $chosen, $oneLook, !empty($_POST['gallery']));
    redirect($self . ($n ? '&ordered=' . $n : '&e=credits'));
}

// ---- Consent to show the whole site as a public example ------------------------------------
if ($scan && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'gallery' && csrf_ok()) {
    $on = !empty($_POST['on']);
    db()->prepare("UPDATE audits SET gallery = ? WHERE site_id = ? AND user_id = ? AND paid = 1")->execute([$on ? 1 : 0, $scan['id'], $me['id']]);
    if (!$on) {
        require_once __DIR__ . '/lib/sitepack.php';
        site_gallery_hide((int)$scan['id']); // withdrawing takes it down at once
    }
    redirect($self . '#examplegallery');
}

// ---- Everything as one pack (ZIP) with working links between the pages ------------------
if ($scan && isset($_GET['zip'])) {
    require __DIR__ . '/lib/delivery.php';
    require __DIR__ . '/lib/sitepack.php';
    if (send_site_pack($scan)) {
        exit;
    }
}

$balance = $me ? user_credits((int)$me['id']) : 0;
page_top(t('site.title'), true);
?>
<section class="packshead">
  <div class="wrap">
    <span class="eyebrow"><?= h(t('site.eyebrow')) ?></span>
    <h1><?= h($scan ? site_host((string)$scan['url']) : t('site.h1')) ?></h1>
    <p class="lead"><?= h($scan ? t(in_array($scan['status'], ['ordered', 'finished'], true) ? 'site.lead_ordered' : 'site.lead_scan') : t('site.lead')) ?></p>
    <?php if ($me): ?><p class="balance"><?= h(t('cr.balance', $balance, credits_money($balance))) ?> &middot; <a href="credits.php"><?= h(t('cr.topup')) ?></a></p><?php endif; ?>
  </div>
</section>

<section class="section">
  <div class="wrap">
<?php $err = (string)($_GET['e'] ?? '');
if ($err !== ''): ?><p class="error"><?= h(t('site.err.' . (in_array($err, ['own', 'url', 'rate', 'agree', 'none', 'credits'], true) ? $err : 'url'))) ?></p><?php endif; ?>

<?php if (!$scan): ?>
    <?php if ($me): ?>
      <form class="siteform" method="post" action="site.php">
        <?= csrf_field() ?><input type="hidden" name="action" value="scan">
        <label><span><?= h(t('site.url')) ?></span><input type="text" name="url" placeholder="example.com" required inputmode="url" autocomplete="url"></label>
        <label class="consent"><input type="checkbox" name="own" value="1" required> <span><?= h(t('site.own')) ?></span></label>
        <button type="submit" class="btn big"><?= h(t('site.scan_btn')) ?> &rarr;</button>
        <small class="muted"><?= h(t('site.free', site_max_pages())) ?></small>
      </form>
      <?php
        $st = db()->prepare('SELECT id, url, status, created_at FROM site_scans WHERE user_id = ? ORDER BY id DESC LIMIT 10');
        $st->execute([$me['id']]);
        $old = $st->fetchAll();
        if ($old): ?>
        <h2 class="sub"><?= h(t('site.yours')) ?></h2>
        <ul class="plain sitelist">
          <?php foreach ($old as $o): ?>
            <li><a href="site.php?id=<?= (int)$o['id'] ?>"><?= h(site_host((string)$o['url'])) ?></a>
              <span class="muted"><?= h(t('site.state.' . (in_array($o['status'], ['new', 'running', 'done', 'ordered', 'finished', 'failed'], true) ? $o['status'] : 'done'))) ?>
                &middot; <?= h(date(t('date'), strtotime((string)$o['created_at']))) ?></span></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    <?php else: ?>
      <div class="siteform">
        <p><?= h(t('site.signin')) ?></p>
        <a class="btn big" href="register.php?next=<?= h(rawurlencode('/site.php')) ?>"><?= h(t('packs.signup')) ?></a>
        <small class="muted"><?= t('packs.have_html', h('login.php?next=' . rawurlencode('/site.php'))) ?></small>
      </div>
    <?php endif; ?>
    <div class="packhow">
      <h2><?= h(t('site.how.h')) ?></h2>
      <ol><li><?= h(t('site.how1')) ?></li><li><?= h(t('site.how2')) ?></li><li><?= h(t('site.how3')) ?></li><li><?= h(t('site.how4')) ?></li></ol>
    </div>

<?php elseif (in_array($scan['status'], ['new', 'running'], true)): ?>
    <section class="wait">
      <div class="spinner"></div>
      <h2 id="sitestage"><?= h(t('site.finding')) ?></h2>
      <p class="muted"><?= h(t('site.wait')) ?></p>
    </section>
    <script>
    (async () => {
      const el = document.getElementById('sitestage'), tpl = <?= json_encode(t('site.checking'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
      for (let i = 0; i < 80; i++) {
        let r = null;
        try { r = await (await fetch('run_site.php?id=<?= (int)$scan['id'] ?>', {credentials: 'same-origin'})).json(); } catch (e) {}
        if (r && r.status !== 'new' && r.status !== 'running') { location.reload(); return; }
        if (r && r.found) { el.textContent = tpl.replace('%1$s', r.checked).replace('%2$s', r.found); }
        await new Promise(res => setTimeout(res, r ? 600 : 4000));
      }
      location.reload();
    })();
    </script>

<?php elseif ($scan['status'] === 'failed'): ?>
    <section class="wait">
      <h2><?= h(t('site.failed')) ?></h2>
      <p><?= h((string)$scan['error']) ?></p>
      <p><a class="btn" href="site.php"><?= h(t('site.new')) ?></a></p>
    </section>

<?php elseif ($scan['status'] === 'done'):
    $ok = array_values(array_filter($pages, fn($p) => $p['s'] === 'ok'));
    $meta = json_decode((string)($scan['queue'] ?? ''), true) ?: [];
    $more = max(0, (int)($meta['total'] ?? 0) - count($pages));
    ?>
    <?php if (!$ok): ?>
      <section class="wait"><h2><?= h(t('site.nopages')) ?></h2><p><a class="btn" href="site.php"><?= h(t('site.new')) ?></a></p></section>
    <?php else: ?>
    <form class="siteorder" method="post" action="site.php?id=<?= (int)$scan['id'] ?>" data-balance="<?= $balance ?>" data-cpc="<?= credit_price_cents() ?>">
      <?= csrf_field() ?><input type="hidden" name="action" value="order"><input type="hidden" name="id" value="<?= (int)$scan['id'] ?>">
      <div class="sitehead">
        <p><?= h(t('site.found', count($ok))) ?><?php if ($more): ?> <span class="muted"><?= h(t('site.more', $more, site_max_pages())) ?></span><?php endif; ?></p>
        <span class="selall"><button type="button" class="btn small ghost" data-all="1"><?= h(t('site.all')) ?></button>
          <button type="button" class="btn small ghost" data-all="0"><?= h(t('site.none')) ?></button></span>
      </div>
      <table class="sitetable">
        <thead><tr><th></th><th><?= h(t('site.col.page')) ?></th><th class="num"><?= h(t('site.col.cost')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($ok as $i => $p):
            $path = (string)(parse_url($p['f'], PHP_URL_PATH) ?? '/'); ?>
          <tr>
            <td><input type="checkbox" name="p[]" value="<?= h($p['f']) ?>" data-c="<?= (int)$p['c'] ?>" data-cm="<?= (int)$p['cm'] ?>" <?= $i < 12 ? 'checked' : '' ?> aria-label="<?= h($path) ?>"></td>
            <td><b><?= h($path) ?></b><?php if (($p['t'] ?? '') !== ''): ?><span class="muted"><?= h($p['t']) ?></span><?php endif; ?></td>
            <td class="num"><span class="cost"><?= (int)$p['c'] ?></span></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <div class="sitebar"><span id="tbar"></span><a class="btn small" href="#sitetotal"><?= h(t('site.review')) ?> &darr;</a></div>
      <div class="sitetotal" id="sitetotal">
        <label class="consent"><input type="checkbox" name="onelook" value="1" checked> <span><b><?= h(t('site.onelook')) ?></b> <?= h(t('site.onelook_d')) ?></span></label>
        <label class="consent"><input type="checkbox" name="gallery" value="1"> <span><?= h(t('site.gallery')) ?></span></label>
        <p class="totalline"><?= t('site.total_html', '<b id="tpages">0</b>', '<b id="tcred">0</b>', '<span id="teur"></span>') ?></p>
        <p class="muted small" id="tshort" hidden><?= h(t('site.short')) ?></p>
        <label class="consent"><input type="checkbox" name="agree" value="1" required>
          <span><?= t('site.consent_html', h(cfg('base_url') . '/terms.php')) ?></span></label>
        <button type="submit" class="btn big" id="tbtn" data-pay="<?= h(t('site.btn')) ?>" data-top="<?= h(t('site.btn_top')) ?>"><?= h(t('site.btn')) ?></button>
        <p class="muted small"><?= h(t('site.note')) ?></p>
      </div>
    </form>
    <script>
    (() => {
      const f = document.querySelector('.siteorder'), boxes = [...f.querySelectorAll('input[name="p[]"]')], one = f.querySelector('[name=onelook]');
      const bal = +f.dataset.balance, cpc = +f.dataset.cpc, cur = <?= json_encode(credits_money(1), JSON_UNESCAPED_UNICODE) ?>;
      const fmt = c => cur.replace(/[0-9.,]+/, (c * cpc / 100).toFixed(2).replace('.', cur.includes(',') ? ',' : '.'));
      const sum = () => {
        let n = 0, t = 0;
        boxes.forEach(b => { const c = one.checked && n > 0 ? +b.dataset.cm : +b.dataset.c;
          b.closest('tr').querySelector('.cost').textContent = c; if (b.checked) { t += c; n++; } });
        document.getElementById('tpages').textContent = n; document.getElementById('tcred').textContent = t; document.getElementById('teur').textContent = fmt(t);
        document.getElementById('tbar').textContent = document.querySelector('.totalline').textContent;
        const short = t > bal, btn = document.getElementById('tbtn');
        document.getElementById('tshort').hidden = !short; btn.textContent = short ? btn.dataset.top : btn.dataset.pay; btn.disabled = n === 0;
      };
      f.addEventListener('change', sum);
      f.querySelectorAll('[data-all]').forEach(b => b.addEventListener('click', () => { boxes.forEach(x => x.checked = b.dataset.all === '1'); sum(); }));
      sum();
    })();
    </script>
    <?php endif; ?>

<?php else: /* ordered or finished */
    $st = db()->prepare('SELECT token, url, redesign_status, credit_cost, paid FROM audits WHERE site_id = ? AND user_id = ? ORDER BY id');
    $st->execute([$scan['id'], $me['id']]);
    $rows = $st->fetchAll();
    $doneN = count(array_filter($rows, fn($r) => $r['redesign_status'] === 'done'));
    $busy = count(array_filter($rows, fn($r) => in_array($r['redesign_status'], ['queued', 'working'], true)));
    ?>
    <?php if (isset($_GET['ordered'])): ?><p class="formnote"><?= h(t('site.ordered', (int)$_GET['ordered'])) ?></p><?php endif; ?>
    <?php if ($doneN): ?>
      <section class="siteready">
        <div>
          <span class="eyebrow"><?= h(t('site.ready.eyebrow')) ?></span>
          <h2><?= h($busy ? t('site.ready.h_part', $doneN, count($rows)) : t('site.ready.h')) ?></h2>
          <p><?= h(t('site.ready.p')) ?></p>
        </div>
        <div class="acts">
          <a class="btn big" href="sitepreview.php?id=<?= (int)$scan['id'] ?>"><?= h(t('site.ready.preview')) ?> &rarr;</a>
          <?php if (class_exists('ZipArchive')): ?>
            <a class="btn big ghost" href="site.php?id=<?= (int)$scan['id'] ?>&amp;zip=1"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12m0 0-5-5m5 5 5-5M4 19h16"/></svg> <?= h(t('site.ready.zip', $doneN)) ?></a>
          <?php endif; ?>
          <small><?= h(t('site.ready.note')) ?></small>
        </div>
      </section>
    <?php endif; ?>
    <div class="sitehead">
      <p><?= h(t('site.progress', $doneN, count($rows))) ?></p>
    </div>
    <table class="sitetable states">
      <thead><tr><th><?= h(t('site.col.page')) ?></th><th><?= h(t('site.col.state')) ?></th><th></th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r):
          $rs = $r['paid'] ? $r['redesign_status'] : 'refunded'; ?>
        <tr>
          <td><b><?= h((string)(parse_url($r['url'], PHP_URL_PATH) ?? '/')) ?></b></td>
          <td><span class="pill <?= h($rs) ?>"><?= h(t('site.rs.' . (in_array($rs, ['queued', 'working', 'done', 'failed', 'refunded'], true) ? $rs : 'queued'))) ?></span></td>
          <td class="num"><a href="result.php?t=<?= h($r['token']) ?>"><?= h(t($rs === 'done' ? 'site.open' : 'site.details')) ?></a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <p class="muted small"><?= h(t('site.refund_note')) ?></p>
    <?php if ($doneN):
        $agreed = (int)db()->query('SELECT COUNT(*) FROM audits WHERE gallery = 1 AND site_id = ' . (int)$scan['id'])->fetchColumn();
        $liveSite = ($scan['gallery_state'] ?? '') === 'public'; ?>
      <form method="post" action="site.php?id=<?= (int)$scan['id'] ?>" class="galleryopt" id="examplegallery">
        <?= csrf_field() ?><input type="hidden" name="action" value="gallery">
        <?php if ($liveSite): ?>
          <span>&#10003; <?= t('site.gallery_live_html', h('example.php?site=' . rawurlencode((string)$scan['gallery_slug']))) ?></span>
          <button type="submit" class="linkbtn"><?= h(t('gallery.withdraw')) ?></button>
        <?php elseif ($agreed): ?>
          <span>&#10003; <?= h(t('site.gallery_given')) ?></span>
          <button type="submit" class="linkbtn"><?= h(t('gallery.withdraw')) ?></button>
        <?php else: ?>
          <input type="hidden" name="on" value="1">
          <span><?= h(t('site.gallery_ask')) ?></span>
          <button type="submit" class="btn small ghost"><?= h(t('gallery.allow')) ?></button>
        <?php endif; ?>
      </form>
    <?php endif; ?>
    <?php if ($busy): ?>
      <script>setTimeout(() => location.reload(), 30000);</script>
    <?php endif; ?>
<?php endif; ?>
  </div>
</section>
<?php page_bottom();
