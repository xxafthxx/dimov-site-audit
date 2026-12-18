<?php
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/audit.php';
require __DIR__ . '/lib/review.php';

$audit = audit_by_token((string)($_REQUEST['t'] ?? ''));
if (!$audit) {
    http_response_code(404);
    page_top(t('res.notfound'));
    echo '<section class="wait"><h1>' . h(t('res.notfound')) . '</h1><p><a class="btn" href="./">' . h(t('res.scan_btn')) . '</a></p></section>';
    page_bottom();
    exit;
}
ensure_schema();
// The report is shown in the language it was made in, unless the visitor picks another.
if (!isset($_GET['lang'])) {
    lang((string)($audit['lang'] ?? '') ?: null);
}
$t = $audit['token'];
$self = '/result.php?t=' . $t;

// ---- Recovery: nothing should stay stuck ---------------------------------------
// A scan that has not finished after 10 minutes was interrupted; tell the visitor instead of spinning forever.
// A scan counts as stuck after 10 minutes of running, or after 2 hours waiting in line.
if (($audit['status'] === 'running' && strtotime((string)($audit['started_at'] ?? '') ?: (string)$audit['created_at']) < time() - 600)
    || ($audit['status'] === 'new' && strtotime((string)$audit['created_at']) < time() - 7200)) {
    db()->prepare("UPDATE audits SET status = 'failed', error = '@stuck' WHERE id = ? AND status IN ('new','running')")->execute([$audit['id']]);
    redirect($self);
}
// A redesign stalled for 25 minutes (the process was killed and no cron job picked it up) goes back in the queue.
if ($audit['redesign_status'] === 'working' && strtotime((string)($audit['redesign_started'] ?? 'now')) < time() - 1500) {
    db()->prepare("UPDATE audits SET redesign_status = 'queued' WHERE id = ? AND redesign_status = 'working'")->execute([$audit['id']]);
    redirect($self);
}

// ---- Save to the signed-in account ---------------------------------------------
$me = current_user();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save' && $me && csrf_ok()) {
    claim_audit((int)$me['id'], $audit['token']);
    redirect($self . '&saved=1');
}

/** The choice under the instructions box: improve the design they saw, or start a new one with the instructions. */
function revise_modes(bool $hasDesign, bool $dark = false): string
{
    if (!$hasDesign) {
        return '';
    }
    $o = '<fieldset class="revmode' . ($dark ? ' dark' : '') . '"><legend>' . h(t('rev.legend')) . '</legend>';
    foreach (['keep', 'fresh'] as $m) {
        $o .= '<label><input type="radio" name="mode" value="' . $m . '"' . ($m === 'keep' ? ' checked' : '') . '>'
            . '<span><b>' . h(t('rev.' . $m)) . '</b><small>' . h(t('rev.' . $m . '_d')) . '</small></span></label>';
    }
    return $o . '</fieldset>';
}

// ---- Customer's free retry ----------------------------------------------------
$plan = audit_plan($audit);
$retriesLeft = $plan === 'full' ? max(0, (int)(cfg('free_retries') ?? 1) - (int)($audit['redesign_retries'] ?? 0)) : 0;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'retry') {
    $note = clean_note($_POST['note'] ?? '');
    $fresh = ($_POST['mode'] ?? 'keep') === 'fresh' ? 1 : 0;
    db()->prepare("UPDATE audits SET redesign_status = 'queued', redesign_stage = NULL, redesign_started = NULL, redesign_attempts = 0,
                   redesign_retries = redesign_retries + 1, redesign_note = ?, redesign_fresh = ?
                   WHERE id = ? AND paid = 1 AND (plan IS NULL OR plan = 'full') AND redesign_status IN ('done','failed') AND redesign_retries < ?")
        ->execute([$note !== '' ? $note : null, $fresh, $audit['id'], (int)(cfg('free_retries') ?? 1)]);
    redirect($self);
}

// ---- Pay with credits ----------------------------------------------------------
// The price is worked out from the page's size; with too few credits the visitor goes to top up and comes back here.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'spend' && $me && csrf_ok()) {
    $ref = valid_style_ref($me, $audit, $_POST['match'] ?? 0);
    $price = audit_credit_price($audit, $ref > 0);
    if (user_credits((int)$me['id']) < $price) {
        redirect('/credits.php?need=' . $price . '&back=' . rawurlencode($self));
    }
    redirect($self . (spend_credit($me, $audit, $ref, !empty($_POST['gallery'])) ? '&paid=full' : '&nocredit=1#unlock'));
}

// ---- Gallery consent, given or withdrawn after buying -----------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'gallery' && audit_plan($audit) !== 'none') {
    $on = !empty($_POST['on']);
    // Withdrawing consent also takes a published example down.
    db()->prepare("UPDATE audits SET gallery = ?, gallery_state = CASE WHEN ? = 0 AND gallery_state IN ('public','queued') THEN 'hidden' ELSE gallery_state END WHERE id = ?")
        ->execute([$on ? 1 : 0, $on ? 1 : 0, $audit['id']]);
    redirect($self . '#share');
}

// ---- "Build this for me" ------------------------------------------------------------
$buildErr = null;
// Quote requests: from a bought redesign, or from a free report (anyone with a scored page).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'build' && (audit_plan($audit) !== 'none' || $audit['overall'] !== null)) {
    // A hidden field people never fill in: spam bots do, and get a quiet "thank you".
    if (trim((string)($_POST['website'] ?? '')) !== '') {
        redirect($self . '&built=1#build');
    }
    $bName = trim(mb_substr((string)($_POST['name'] ?? ''), 0, 120));
    $bEmail = trim((string)($_POST['email'] ?? ''));
    $bPhone = trim(mb_substr((string)preg_replace('/[^0-9+()\s-]/', '', (string)($_POST['phone'] ?? '')), 0, 40));
    $bMsg = clean_note($_POST['message'] ?? '');
    $recent = db()->prepare('SELECT COUNT(*) FROM build_requests WHERE audit_id = ? AND created_at > ?');
    $recent->execute([$audit['id'], db_time(-86400)]);
    if ($bName === '' || !filter_var($bEmail, FILTER_VALIDATE_EMAIL)) {
        $buildErr = t('build.err');
    } elseif ((int)$recent->fetchColumn() >= 3) {
        redirect($self . '&built=1#build');
    } else {
        // Saved first: the admin panel (Build requests) always has it, even when the email below does not arrive.
        db()->prepare('INSERT INTO build_requests (audit_id, name, email, phone, message, created_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$audit['id'], $bName, $bEmail, $bPhone !== '' ? $bPhone : null, $bMsg !== '' ? $bMsg : null, db_time()]);
        $bId = (int)db()->lastInsertId();
        $body = "Build request for {$audit['url']}\n\nName: {$bName}\nEmail: {$bEmail}\nPhone: {$bPhone}\n\n{$bMsg}\n\nReport: "
            . cfg('base_url') . $self . "\nAdmin: " . cfg('base_url') . '/admin.php?p=builds';
        $sent = @mail((string)cfg('upsell_email'), '=?UTF-8?B?' . base64_encode('Build request: ' . parse_url($audit['url'], PHP_URL_HOST)) . '?=', $body,
            'From: ' . cfg('site_name') . ' <' . cfg('mail_from') . ">\r\nReply-To: {$bEmail}\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8");
        db()->prepare('UPDATE build_requests SET mailed = ? WHERE id = ?')->execute([$sent ? 1 : 0, $bId]);
        if (!$sent) {
            error_log('Build request ' . $bId . ': the email to upsell_email could not be handed to the mail server.');
        }
        redirect($self . '&built=1#build');
    }
}

$host = (string)parse_url($audit['url'], PHP_URL_HOST);
$credits = $me ? user_credits((int)$me['id']) : 0;
$scanned = $audit['overall'] !== null;   // pages ordered as part of a whole site have no scores, only the redesign
$creditPrice = audit_credit_price($audit);
$creditPriceMatch = audit_credit_price($audit, true);
$sameSite = $me ? same_site_redesigns((int)$me['id'], $audit) : [];
$pagePath = rtrim((string)(parse_url($audit['url'], PHP_URL_PATH) ?? ''), '/');
$pPreview = money(plan_price('preview'));
$pFull = money(plan_price('full'));
$pUpgrade = money(plan_price('upgrade'));
$grade100 = fn(int $s, int $good, int $mid): string => $s >= $good ? 'good' : ($s >= $mid ? 'mid' : 'bad');
header('X-Robots-Tag: noindex');
header('Referrer-Policy: no-referrer');
page_top(t('res.title', $host));

if ($audit['status'] === 'new' || $audit['status'] === 'running'): ?>
  <section class="wait">
    <div class="spinner"></div>
    <h1><?= h(t('res.reviewing', $host)) ?></h1>
    <p><?= h(t('res.wait')) ?></p>
    <span class="stage" id="stage"><?= h(t('res.st1')) ?></span>
    <p class="queue" id="queue" hidden></p>
  </section>
  <script>
    <?php if ($audit['status'] === 'new'): ?>
    // Busy moments: the scan waits in line; show the place and ask again every few seconds.
    const qText = <?= json_encode(t('res.queue'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
    fetch('run.php?t=<?= h($t) ?>').then(r => r.json()).then(j => {
      if (j.queued) {
        const q = document.getElementById('queue');
        q.textContent = qText.replace('%d', j.queued);
        q.hidden = false;
        document.getElementById('stage').style.display = 'none';
        setTimeout(() => location.reload(), 6000);
      } else {
        location.reload();
      }
    }).catch(() => setTimeout(() => location.reload(), 6000));
    <?php endif; ?>
    setTimeout(() => location.reload(), 20000);
    const stages = <?= json_encode([t('res.st1'), t('res.st2'), t('res.st3'), t('res.st4'), t('res.st5'), t('res.st6')], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
    let i = 0;
    setInterval(() => { i = Math.min(i + 1, stages.length - 1); document.getElementById('stage').textContent = stages[i]; }, 9000);
  </script>
<?php elseif ($audit['status'] === 'failed'): ?>
  <section class="wait">
    <h1><?= h(t('res.failed', $host)) ?></h1>
    <p><?= h($audit['error'] === '@stuck' ? t('res.stuck') : ($audit['error'] ?: t('res.failed_default'))) ?></p>
    <p><a class="btn" href="./"><?= h(t('res.try')) ?></a></p>
  </section>
<?php else:
    $scores = json_decode((string)$audit['scores'], true) ?: [];
    $issues = json_decode((string)$audit['issues'], true) ?: [];
    $design = json_decode((string)($audit['design'] ?? ''), true) ?: null;
    $paid = $plan === 'full';          // the complete package: real page, download, retry
    $reviewOpen = $plan !== 'none';    // any purchase unlocks the whole design review; technical results are always free
    $bought = $plan !== 'none';        // a redesign was bought (either tier)
    $justPaid = (string)($_GET['paid'] ?? '');
    $tech = (int)$audit['overall'];
    $rs = $audit['redesign_status'];
    ?>
  <div class="reporthead">
    <span class="eyebrow"><?= h(t('res.eyebrow')) ?> &middot; <?= h(date(t('date'), strtotime((string)$audit['created_at']))) ?></span>
    <h1><?= h($host) ?><?php if ($pagePath !== ''): ?><span class="pathpart"><?= h($pagePath) ?></span><?php endif; ?></h1>
    <p class="verdict"><?= !$scanned ? h(t('res.site_page')) : ($design && $design['verdict'] !== '' ? h($design['verdict']) : h(t('res.problems_found', count($issues)))) ?></p>
    <?php if (!empty($audit['site_id'])): ?><p class="muted small"><a href="site.php?id=<?= (int)$audit['site_id'] ?>">&larr; <?= h(t('res.site_back')) ?></a></p><?php endif; ?>
  </div>

  <?php if ($scanned): ?>
  <section class="summary">
    <?php if ($design): ?>
      <div class="scorecard">
        <div class="ring <?= $grade100((int)$design['score'], 75, 50) ?>" style="--v:<?= (int)$design['score'] ?>"><span><?= (int)$design['score'] ?></span></div>
        <div><b><?= h(t('res.design_score')) ?></b><span class="note"><?= h(t('res.design_note')) ?></span></div>
      </div>
    <?php endif; ?>
    <div class="scorecard">
      <div class="ring <?= $grade100($tech, 90, 50) ?>" style="--v:<?= $tech ?>"><span><?= $tech ?></span></div>
      <div><b><?= h(t('res.tech_score')) ?></b><span class="note"><?= h(t('res.tech_note', count($issues))) ?></span></div>
    </div>
  </section>
  <?php endif; ?>

  <?php
    $owner = (int)($audit['user_id'] ?? 0);
    $base = (string)cfg('base_url');
  ?>
  <?php if ($me && $owner === (int)$me['id']): ?>
    <div class="savebar saved"><span>&#10003; <?= h(isset($_GET['saved']) ? t('res.save.ok') : t('res.save.done')) ?></span><a href="account.php"><?= h(t('res.save.view')) ?></a></div>
  <?php elseif ($me && !$owner): ?>
    <form class="savebar" method="post" action="result.php">
      <?= csrf_field() ?><input type="hidden" name="t" value="<?= h($t) ?>"><input type="hidden" name="action" value="save">
      <span><?= h(t('res.save.prompt')) ?></span>
      <button type="submit" class="btn small"><?= h(t('res.save.btn')) ?></button>
    </form>
  <?php elseif (!$me && !$owner): ?>
    <div class="savebar"><span><?= t('res.save.anon_html', h($base . '/register.php?save=' . $t), h($base . '/login.php?save=' . $t)) ?></span></div>
  <?php endif; ?>

  <?php if (($justPaid === 'upgrade' && !$paid) || (in_array($justPaid, ['preview', 'full'], true) && !$bought)): ?>
    <section class="notice"><span class="spinner small"></span> <?= h(t('res.confirming')) ?></section>
    <script>setTimeout(() => location.reload(), 4000);</script>
  <?php elseif ($justPaid === 'upgrade' && $paid): ?>
    <section class="notice ok"><?= h(t('res.upgraded')) ?></section>
  <?php endif; ?>

  <?php if ($bought): ?>
    <section class="redesign">
      <span class="eyebrow"><?= h(t('rd.eyebrow')) ?></span>
      <?php if ($rs === 'done'): ?>
        <h2><?= h(t('rd.ready.h')) ?></h2>
        <p><?= h(t('rd.ready.p')) ?></p>
        <div class="actions">
          <a class="btn big" href="preview.php?t=<?= h($t) ?>" target="_blank" rel="noopener"><?= h(t('rd.open')) ?> &rarr;</a>
          <?php if ($paid): ?>
            <a class="btn big ghost" href="download.php?t=<?= h($t) ?>"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12m0 0-5-5m5 5 5-5M4 19h16"/></svg> <?= h(t('rd.download')) ?></a>
          <?php endif; ?>
        </div>
        <p class="muted small"><?= h($paid ? t('rd.download.note') : t('rd.preview.note')) ?></p>
        <?php if (!empty($audit['redesign_note'])): ?>
          <p class="madewith"><b><?= h(t('rd.made_with')) ?></b> <?= nl2br(h((string)$audit['redesign_note'])) ?></p>
        <?php endif; ?>
        <?php if ($paid): ?>
          <p class="muted small"><a href="download.php?t=<?= h($t) ?>&amp;file=tokens"><?= h(t('rd.tokens')) ?></a> &middot; <?= h(t('rd.tokens.note')) ?></p>
        <?php endif; ?>
        <?php if (!empty($audit['style_ref'])): ?><p class="muted small"><?= h(t('rd.matched')) ?></p><?php endif; ?>
      <?php elseif ($rs === 'failed'): ?>
        <h2><?= h(t('rd.fail.h')) ?></h2>
        <p><?= h(t('rd.fail.p', (string)cfg('upsell_email'))) ?></p>
      <?php else: ?>
        <h2><?= h(t('rd.wait.h')) ?></h2>
        <p class="muted"><?= h(t('rd.wait.p')) ?></p>
        <?php
          $steps = ['reading', 'planning', 'photos', 'building'];
          $cur = $rs === 'queued' ? -1 : (int)array_search((string)($audit['redesign_stage'] ?? 'reading'), $steps, true);
        ?>
        <ol class="progress">
          <?php foreach ($steps as $i => $step): ?>
            <li class="<?= $i < $cur ? 'done' : ($i === $cur ? 'now' : '') ?>"><?= h(t('stage.' . $step)) ?></li>
          <?php endforeach; ?>
        </ol>
        <?php if ($rs === 'working' && !empty($audit['redesign_started'])): ?>
          <p class="muted small"><?= h(t('rd.wait.since', max(0, (int)floor((time() - strtotime((string)$audit['redesign_started'])) / 60)))) ?></p>
        <?php endif; ?>
        <script>
          <?php if ($rs === 'queued'): ?>fetch('worker.php?t=<?= h($t) ?>').finally(() => location.reload());<?php endif; ?>
          setTimeout(() => location.reload(), 20000);
        </script>
      <?php endif; ?>
      <?php if (in_array($rs, ['done', 'failed'], true) && $retriesLeft > 0): ?>
        <form class="retry" method="post" action="result.php" onsubmit="return confirm(<?= h(json_encode(t('rd.retry.confirm'), JSON_UNESCAPED_UNICODE)) ?>)">
          <input type="hidden" name="t" value="<?= h($t) ?>"><input type="hidden" name="action" value="retry">
          <h3><?= h(t('rd.retry.title')) ?></h3>
          <p><?= h(t('rd.retry.note')) ?></p>
          <label class="notebox"><span><?= h(t('rd.retry.label')) ?></span>
            <textarea name="note" rows="4" maxlength="1000" placeholder="<?= h(t('rd.retry.placeholder')) ?>"></textarea>
            <small><?= h(t('rd.retry.hint')) ?></small></label>
          <?= revise_modes(!empty($audit['redesign_html'])) ?>
          <button type="submit"><?= h(t('rd.retry.btn')) ?></button>
        </form>
      <?php endif; ?>
    </section>
  <?php endif; ?>

  <?php
    if ($paid && $rs === 'done' && $me && (int)($audit['user_id'] ?? 0) === (int)$me['id']) {
        require_once __DIR__ . '/lib/site.php';
        require_once __DIR__ . '/lib/sitepack.php';
        $myGroup = site_groups((int)$me['id'])[site_host((string)$audit['url'])] ?? null;
    }
    if (!empty($myGroup)): ?>
    <section class="siteready compact">
      <div>
        <span class="eyebrow"><?= h(t('acc.group.eyebrow')) ?></span>
        <h2><?= h(t('acc.group.h', $myGroup['n'], site_host((string)$audit['url']))) ?></h2>
        <p><?= h(t(empty($myGroup['full']) ? 'acc.group.p2' : 'acc.group.p')) ?></p>
      </div>
      <div class="acts">
        <form method="post" action="account.php"><?= csrf_field() ?><input type="hidden" name="action" value="siteview"><input type="hidden" name="host" value="<?= h(site_host((string)$audit['url'])) ?>">
          <button type="submit" class="btn big"><?= h(t('site.ready.preview')) ?> &rarr;</button></form>
        <?php if (class_exists('ZipArchive') && !empty($myGroup['full'])): ?>
          <form method="post" action="account.php"><?= csrf_field() ?><input type="hidden" name="action" value="sitezip"><input type="hidden" name="host" value="<?= h(site_host((string)$audit['url'])) ?>">
            <button type="submit" class="btn big ghost"><?= h(t('acc.group.zip')) ?></button></form>
        <?php endif; ?>
      </div>
    </section>
  <?php endif; ?>

  <?php if (($bought && $rs === 'done') || (!$bought && $scanned)): ob_start(); ?>
    <section class="build" id="build">
      <div>
        <span class="eyebrow"><?= h(t($bought ? 'build.eyebrow' : 'build.eyebrow_free')) ?></span>
        <h2><?= h(t($bought ? 'build.h' : 'build.h_free')) ?></h2>
        <p><?= h($bought ? upsell_text() : t('build.p_free', (string)(cfg('upsell_price') ?: money(30000)))) ?></p>
      </div>
      <?php if (isset($_GET['built'])): ?>
        <p class="formok"><?= h(t('build.ok')) ?></p>
      <?php else: ?>
        <form method="post" action="result.php#build" class="buildform">
          <input type="hidden" name="t" value="<?= h($t) ?>"><input type="hidden" name="action" value="build">
          <?php if ($buildErr): ?><p class="error"><?= h($buildErr) ?></p><?php endif; ?>
          <label><?= h(t('build.name')) ?><input type="text" name="name" required maxlength="120" autocomplete="name"></label>
          <label><?= h(t('build.email')) ?><input type="email" name="email" required value="<?= h((string)($audit['email'] ?? ($me['email'] ?? ''))) ?>" autocomplete="email"></label>
          <label><?= h(t('build.phone')) ?><input type="tel" name="phone" maxlength="40" autocomplete="tel"></label>
          <label class="wide"><?= h(t('build.message')) ?><textarea name="message" rows="3" maxlength="1000" placeholder="<?= h(t('build.placeholder')) ?>"></textarea></label>
          <label class="hp" aria-hidden="true">Website<input type="text" name="website" tabindex="-1" autocomplete="off"></label>
          <button type="submit" class="btn"><?= h(t('build.btn')) ?></button>
        </form>
      <?php endif; ?>
    </section>
  <?php
      // On a free report the offer to build the site comes last, after the analysis and the redesign offer.
      $buildHtml = (string)ob_get_clean();
      if ($bought) {
          echo $buildHtml;
          $buildHtml = '';
      }
    endif; ?>

  <?php if ($bought && $rs === 'done'):
      $code = share_code($audit);
      $shareUrl = $base . '/s.php?c=' . $code;
      $ds = design_score($audit); ?>

    <section class="share" id="share">
      <h2><?= h(t('share.h')) ?></h2>
      <?php if ($scanned): ?>
      <p class="muted"><?= h(t('share.p')) ?></p>
      <div class="sharerow">
        <input type="text" readonly value="<?= h($shareUrl) ?>" aria-label="<?= h(t('share.h')) ?>" onclick="this.select()">
        <a class="btn small" href="https://www.facebook.com/sharer/sharer.php?u=<?= h(rawurlencode($shareUrl)) ?>" target="_blank" rel="noopener">Facebook</a>
        <a class="btn small" href="https://www.linkedin.com/sharing/share-offsite/?url=<?= h(rawurlencode($shareUrl)) ?>" target="_blank" rel="noopener">LinkedIn</a>
      </div>
      <?php if ($ds !== null && $ds >= 75): ?>
        <h3 class="sub"><?= h(t('share.badge.h', $ds)) ?></h3>
        <p class="muted small"><?= h(t('share.badge.p')) ?></p>
        <p><img src="badge.php?c=<?= h($code) ?>" width="220" height="56" alt="<?= h(t('badge.alt', $ds)) ?>"></p>
        <textarea class="code" readonly rows="3" onclick="this.select()"><?= h('<a href="' . $shareUrl . '"><img src="' . $base . '/badge.php?c=' . $code . '" width="220" height="56" alt="' . t('badge.alt', $ds) . '"></a>') ?></textarea>
      <?php endif; ?>
      <?php endif; ?>
      <form method="post" action="result.php#share" class="galleryopt">
        <input type="hidden" name="t" value="<?= h($t) ?>"><input type="hidden" name="action" value="gallery">
        <?php if (($audit['gallery_state'] ?? '') === 'public' && !empty($audit['gallery'])): ?>
          <span>&#10003; <?= t('gallery.live_html', h($base . '/example.php?s=' . $audit['gallery_slug'])) ?></span>
          <button type="submit" class="linkbtn"><?= h(t('gallery.withdraw')) ?></button>
        <?php elseif (!empty($audit['gallery'])): ?>
          <span>&#10003; <?= h(t('gallery.given')) ?></span>
          <button type="submit" class="linkbtn"><?= h(t('gallery.withdraw')) ?></button>
        <?php else: ?>
          <input type="hidden" name="on" value="1">
          <span><?= h(t('gallery.ask')) ?></span>
          <button type="submit" class="btn small ghost"><?= h(t('gallery.allow')) ?></button>
        <?php endif; ?>
      </form>
    </section>
  <?php endif; ?>

  <?php
  // Free reports and live-preview reports: the analysis on the left, the offer in a sticky column on the right
  // (wide screens; on phones the columns stack and the bar at the bottom links to the offer).
  $twoCol = $scanned && in_array($plan, ['none', 'preview'], true);
  $sideHtml = '';
  ?>
  <?php if ($plan === 'preview'): ob_start(); ?>
    <section class="pay upgrade" id="upgrade">
      <span class="eyebrow light"><?= h(t('up.eyebrow')) ?></span>
      <h2><?= h(t('up.h')) ?></h2>
      <p><?= h(t('up.p', $pUpgrade)) ?></p>
      <ul>
        <li><?= h(t('up.li1')) ?></li><li><?= h(t('up.li2')) ?></li>
        <?php if ($design): ?><li><?= h(t('up.li6')) ?></li><?php endif; ?>
        <li><?= h(t('up.li5')) ?></li>
      </ul>
      <form method="post" action="checkout.php">
        <input type="hidden" name="t" value="<?= h($t) ?>"><input type="hidden" name="plan" value="upgrade">
        <label class="notebox dark"><span><?= h(t('note.label_buy')) ?></span>
          <textarea name="note" rows="3" maxlength="1000" placeholder="<?= h(t('rd.retry.placeholder')) ?>"></textarea>
          <small><?= h(t('note.hint_buy')) ?></small></label>
        <?= revise_modes(!empty($audit['redesign_html']), true) ?>
        <label class="consent"><input type="checkbox" name="agree" value="1" required>
          <span><?= t('pay.consent_html', h(cfg('base_url') . '/terms.php')) ?></span></label>
        <button type="submit" class="btn big"><?= h(t('up.btn', $pUpgrade)) ?> &rarr;</button>
      </form>
      <small><?= h(t('pay.small')) ?></small>
    </section>
  <?php
      $sideHtml = (string)ob_get_clean();
      if (!$twoCol) {
          echo $sideHtml;
          $sideHtml = '';
      }
    endif; ?>

  <?php if ($twoCol): ?><div class="rgrid"><div class="rmain"><?php endif; ?>
  <?php if ($design): ?>
  <section class="design">
    <h2><?= h(t('dr.h')) ?></h2>
    <p class="muted"><?= h(t('dr.note')) ?></p>
    <?php foreach ($design['categories'] as $c):
        $cg = $c['score'] >= 7 ? 'good' : ($c['score'] >= 5 ? 'mid' : 'bad'); ?>
      <div class="cat">
        <div class="cathead"><span><?= h(rubric_label($c)) ?></span><span class="<?= $cg ?>"><?= (int)$c['score'] ?>/10</span></div>
        <div class="bar"><i class="<?= $cg ?>" style="width:<?= (int)$c['score'] * 10 ?>%"></i></div>
        <p class="<?= $reviewOpen ? '' : 'locked' ?>"><?= $reviewOpen ? h($c['finding']) : h(t('dr.locked_finding')) ?></p>
      </div>
    <?php endforeach; ?>

    <?php if ($design['strengths']): ?>
      <h3 class="sub"><?= h(t('dr.works')) ?></h3>
      <ul class="plain"><?php foreach ($design['strengths'] as $st): ?><li><?= h($st) ?></li><?php endforeach; ?></ul>
    <?php endif; ?>

    <?php if ($design['priorities']): ?>
      <h3 class="sub"><?= h(t('dr.fixfirst')) ?></h3>
      <?php foreach ($design['priorities'] as $i => $pr):
          // Free: the first tip. Redesign (€3): the first three. Complete package: all five.
          $shown = ['none' => 1, 'preview' => 3, 'full' => 5][$plan] ?? 1;
          $locked = $i >= $shown;
          $fullOnly = $i >= 3; ?>
        <div class="issue<?= $locked ? ' locked' : '' ?>" data-lock="<?= h($fullOnly ? t('lock.tag_full') : t('lock.tag', $pPreview)) ?>">
          <h3><?= ($i + 1) . '. ' . ($locked ? h(t('dr.locked_title', $i + 1)) : h($pr['title'])) ?></h3>
          <p><?= $locked ? h(t($fullOnly ? 'dr.locked_p_full' : 'dr.locked_p')) : h($pr['why']) . ' <b>' . h(t('dr.fix')) . '</b> ' . h($pr['fix']) ?></p>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <?php if ($scanned): ?>
  <section class="block">
    <h2><?= h(t('tech.h')) ?></h2>
    <div class="scores">
      <?php foreach ($scores as $label => $s): ?>
        <div class="score"><b class="<?= $grade100((int)$s, 90, 50) ?>"><?= (int)$s ?></b><span><?= h(score_label((string)$label)) ?></span></div>
      <?php endforeach; ?>
    </div>
  </section>

  <section class="block">
    <h2><?= h(t('tech.problems')) ?></h2>
    <div class="issues">
      <?php foreach ($issues as $i => $issue):
          [$title, $detail] = issue_text($issue); ?>
        <div class="issue">
          <h3><?= h($title) ?></h3>
          <p><?= h($detail) ?></p>
        </div>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>

  <?php if ($twoCol): ?></div><aside class="rside"><div class="rsticky" id="rsticky"><?= $sideHtml ?><?php endif; ?>
  <?php if ($plan === 'none'): ?>
    <section class="pay" id="unlock">
      <?php if ($twoCol && !empty($audit['shots'])): ?>
        <?php // Their page as it is now, with a hint of what comes next (side column only). ?>
        <div class="offerpic">
          <img src="thumb.php?t=<?= h($t) ?>" alt="" width="720" height="432" loading="lazy">
          <span class="op-now"><?= h(t('offer.now')) ?><?php if ($design): ?> · <b class="<?= $grade100((int)$design['score'], 75, 50) ?>"><?= (int)$design['score'] ?>/100</b><?php endif; ?></span>
          <span class="op-next">&#10022; <?= h(t('offer.next')) ?></span>
        </div>
      <?php endif; ?>
      <h2><?= h(t('pay.h')) ?></h2>
      <p><?= h(t('pay.p', $host)) ?></p>
      <?php if (isset($_GET['nocredit'])): ?><p class="error"><?= h(t('credit.none')) ?></p><?php endif; ?>
      <?php
      // Credits first only when they already cover this page (or the page belongs to a whole-site order).
      // For a one-off page the two plans below are the clear choice; the note under them mentions credits.
      $canCredit = $me && ($credits >= $creditPrice || !empty($audit['site_id']));
      ?>
      <?php if ($canCredit): ?>
        <form method="post" action="result.php" class="creditbox">
          <?= csrf_field() ?><input type="hidden" name="t" value="<?= h($t) ?>"><input type="hidden" name="action" value="spend">
          <div>
            <h3><?= h(t('credit.h')) ?></h3>
            <p><?= h(t('credit.price', $creditPrice, credits_money($creditPrice))) ?>
              <?php if ($sameSite): ?><span class="muted"><?= h(t('credit.price_match', $creditPriceMatch)) ?></span><?php endif; ?></p>
            <p class="muted small"><?= h(t('credit.balance', $credits)) ?></p>
          </div>
          <?php if ($sameSite): ?>
            <label class="match"><span><?= h(t('match.label')) ?></span>
              <select name="match">
                <option value="0"><?= h(t('match.none')) ?></option>
                <?php foreach ($sameSite as $rid => $rurl): ?><option value="<?= (int)$rid ?>"><?= h(preg_replace('~^https?://~', '', $rurl)) ?></option><?php endforeach; ?>
              </select></label>
          <?php endif; ?>
          <label class="consent light"><input type="checkbox" name="gallery" value="1"> <span><?= h(t('gallery.checkbox')) ?></span></label>
          <button type="submit" class="btn big"><?= h($credits >= $creditPrice ? t('credit.btn_n', $creditPrice) : t('credit.btn_top')) ?> &rarr;</button>
        </form>
        <p class="or"><span><?= h(t('credit.or')) ?></span></p>
      <?php endif; ?>
      <form method="post" action="checkout.php">
        <input type="hidden" name="t" value="<?= h($t) ?>">
        <div class="plans">
          <?php // In the narrow side column one plan shows at a time; these switch between them (hidden elsewhere). ?>
          <input type="radio" name="plantab" id="pt-full" class="pt" checked>
          <input type="radio" name="plantab" id="pt-prev" class="pt">
          <div class="ptabs" aria-hidden="true">
            <label for="pt-prev"><b><?= h(t('plan.preview.t')) ?></b><span><?= h($pPreview) ?></span></label>
            <label for="pt-full"><i><?= h(t('plan.badge')) ?></i><b><?= h(t('plan.full.t')) ?></b><span><?= h($pFull) ?></span></label>
          </div>
          <div class="plancard pc-prev">
            <h3><?= h(t('plan.preview.t')) ?></h3>
            <div class="price"><?= h($pPreview) ?> <small><?= h(t('offer.once')) ?></small></div>
            <p><?= h(t('plan.preview.d')) ?></p>
            <ul>
              <li><?= h(t('plan.preview.li1')) ?></li><li><?= h(t('plan.preview.li2')) ?></li>
              <?php if ($design): ?><li><?= h(t('plan.preview.li4')) ?></li><?php endif; ?>
              <li class="minus"><?= h(t('plan.preview.li3')) ?></li>
            </ul>
            <button type="submit" name="plan" value="preview" class="btn light"><?= h(t('plan.btn', $pPreview)) ?></button>
          </div>
          <div class="plancard best pc-full">
            <span class="badge"><?= h(t('plan.badge')) ?></span>
            <h3><?= h(t('plan.full.t')) ?></h3>
            <div class="price"><?= h($pFull) ?> <small><?= h(t('offer.once')) ?></small></div>
            <p><?= h(t('plan.full.d')) ?></p>
            <ul>
              <li><?= h(t('plan.full.li0')) ?></li>
              <?php if ($design): ?><li><?= h(t('plan.full.li6')) ?></li><?php endif; ?>
              <li><?= h(t('plan.full.li1')) ?></li><li><?= h(t('plan.full.li2')) ?></li><li><?= h(t('plan.full.li5')) ?></li>
            </ul>
            <button type="submit" name="plan" value="full" class="btn"><?= h(t('plan.btn', $pFull)) ?> &rarr;</button>
          </div>
        </div>
        <?php if ($sameSite && !$canCredit): ?>
          <label class="match"><span><?= h(t('match.label')) ?></span>
            <select name="match">
              <option value="0"><?= h(t('match.none')) ?></option>
              <?php foreach ($sameSite as $rid => $rurl): ?><option value="<?= (int)$rid ?>"><?= h(preg_replace('~^https?://~', '', $rurl)) ?></option><?php endforeach; ?>
            </select></label>
        <?php endif; ?>
        <label class="consent"><input type="checkbox" name="gallery" value="1"> <span><?= h(t('gallery.checkbox')) ?></span></label>
        <label class="consent"><input type="checkbox" name="agree" value="1" required>
          <span><?= t('pay.consent_html', h(cfg('base_url') . '/terms.php')) ?></span></label>
      </form>
      <small class="trust"><?= h(t('pay.small')) ?></small>
      <p class="packnote"><?= t('credits.note_html', h($base . '/credits.php'), $creditPrice, h(credits_money($creditPrice)), h($base . '/site.php')) ?></p>
    </section>
    <?php if ($twoCol): ?></div></aside></div><?php endif; ?>
    <div class="stickybar"><span><?= h(t('sticky.label')) ?></span><a class="btn" href="#unlock"><?= h(t('sticky.btn', $pPreview)) ?></a></div>
    <script>document.body.classList.add('haspay');</script>
  <?php elseif ($plan === 'preview'): ?>
    <?php if ($twoCol): ?></div></aside></div><?php endif; ?>
    <div class="stickybar"><span><?= h(t('up.h')) ?></span><a class="btn" href="#upgrade"><?= h(t('up.btn', $pUpgrade)) ?></a></div>
    <script>document.body.classList.add('haspay');</script>
  <?php endif; ?>
  <?php if ($twoCol ?? false): ?>
  <script>
  // The offer column sticks below the header; when it is taller than the screen, it scrolls with the page
  // until its bottom is in view and sticks there, so no part of it is ever out of reach.
  (function () {
    var s = document.getElementById('rsticky');
    if (!s) return;
    var fit = function () { var h = s.offsetHeight, vh = window.innerHeight; s.style.top = (h + 100 > vh ? vh - h - 16 : 84) + 'px'; };
    window.addEventListener('resize', fit); window.addEventListener('load', fit); fit();
  })();
  // If the small picture of their page cannot be loaded, the column simply starts with the heading.
  document.querySelectorAll('.offerpic img').forEach(function (i) {
    var gone = function () { i.parentNode.remove(); window.dispatchEvent(new Event('resize')); };
    if (i.complete && !i.naturalWidth) gone(); else i.addEventListener('error', gone);
  });
  </script>
  <?php endif; ?>
  <?= $buildHtml ?? '' ?>
<?php endif;
page_bottom();
