<?php
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/authpage.php';
ensure_schema();
$user = require_login();
header('Cache-Control: no-store');

$msg = isset($_GET['welcome']) ? t('acc.welcome') : (isset($_GET['gift']) ? t('gift.claimed', (int)$_GET['gift']) : null);
$err = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        $err = 'auth.err.csrf';
    } else {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'remove') {
            db()->prepare('UPDATE audits SET user_id = NULL WHERE token = ? AND user_id = ?')->execute([(string)($_POST['t'] ?? ''), $user['id']]);
            redirect('/account.php?removed=1');
        } elseif ($action === 'siteview' || $action === 'sitezip') {
            // Several pages of one site, bought one by one: group them, then preview or download them together.
            require_once __DIR__ . '/lib/site.php';
            require_once __DIR__ . '/lib/sitepack.php';
            $sid = site_group_make($user, (string)($_POST['host'] ?? ''));
            if ($sid) {
                redirect($action === 'sitezip' ? '/site.php?id=' . $sid . '&zip=1' : '/sitepreview.php?id=' . $sid);
            }
            redirect('/account.php');
        } elseif ($action === 'password') {
            $new = (string)($_POST['password'] ?? '');
            if (!password_verify((string)($_POST['current'] ?? ''), (string)$user['pass_hash'])) {
                $err = 'auth.err.current';
            } elseif (strlen($new) < 8 || strlen($new) > 200) {
                $err = 'auth.err.short';
            } else {
                set_password((int)$user['id'], $new);
                login_user($user); // keep this browser signed in
                redirect('/account.php?pw=1');
            }
        } elseif ($action === 'delete') {
            if (!password_verify((string)($_POST['current'] ?? ''), (string)$user['pass_hash'])) {
                $err = 'auth.err.current';
            } else {
                delete_user((int)$user['id']);
                set_auth_cookie('', time() - 3600);
                page_top(t('acc.deleted'));
                echo '<section class="authcard"><h1>' . h(t('acc.deleted')) . '</h1><p><a class="btn" href="./">' . h(t('res.scan_btn')) . '</a></p></section>';
                page_bottom();
                exit;
            }
        }
    }
}
if (isset($_GET['removed'])) {
    $msg = t('acc.removed');
}
if (isset($_GET['pw'])) {
    $msg = t('acc.pw_changed');
}
$credits = user_credits((int)$user['id']);
if (isset($_GET['bought']) && $credits > 0) {
    $msg = t('acc.topped', $credits);
}
$st = db()->prepare('SELECT l.delta, l.reason, l.created_at, a.url, a.token FROM credit_log l LEFT JOIN audits a ON a.id = l.audit_id
                     WHERE l.user_id = ? ORDER BY l.id DESC LIMIT 12');
$st->execute([$user['id']]);
$history = $st->fetchAll();

$st = db()->prepare('SELECT token, url, status, overall, design, paid, plan, redesign_status, created_at FROM audits WHERE user_id = ? ORDER BY id DESC');
$st->execute([$user['id']]);
$audits = $st->fetchAll();
$grade = fn(int $s, int $good, int $mid): string => $s >= $good ? 'good' : ($s >= $mid ? 'mid' : 'bad');

page_top(t('acc.title'));
?>
<div class="acchead">
  <div>
    <span class="eyebrow"><?= h(t('acc.title')) ?></span>
    <h1><?= h(t('acc.h')) ?></h1>
    <p class="muted"><?= h(t('acc.signed_in', (string)$user['email'])) ?></p>
  </div>
  <form method="post" action="logout.php"><?= csrf_field() ?><button type="submit" class="btn ghost"><?= h(t('acc.logout')) ?></button></form>
</div>
<?= $msg ? auth_ok($msg) : '' ?><?= auth_error($err) ?>
<?php if (isset($_GET['bought']) && $credits === 0): ?>
  <p class="formnote"><?= h(t('acc.pack_pending')) ?></p><script>setTimeout(() => location.reload(), 4000);</script>
<?php endif; ?>

<section class="credits">
  <div>
    <span class="eyebrow"><?= h(t('acc.credits')) ?></span>
    <p class="big"><b><?= $credits ?></b> <?= h(t('acc.credits_left')) ?> <span class="muted">(<?= h(credits_money($credits)) ?>)</span></p>
    <p class="muted small"><?= h(t('acc.credits_how')) ?></p>
  </div>
  <span class="accbtns"><a class="btn" href="credits.php"><?= h(t($credits ? 'acc.buy_more' : 'acc.buy_pack')) ?></a>
    <a class="btn ghost" href="site.php"><?= h(t('acc.whole_site')) ?></a></span>
  <?php if ($history): ?>
    <details class="credithist"><summary><?= h(t('acc.credit_history')) ?></summary>
      <table>
        <?php foreach ($history as $row): ?>
          <tr><td><?= h(date(t('date'), strtotime((string)$row['created_at']))) ?></td>
            <td><?= (int)$row['delta'] > 0 ? '+' . (int)$row['delta'] : (int)$row['delta'] ?></td>
            <td><?= $row['token'] ? '<a href="result.php?t=' . h($row['token']) . '">' . h(preg_replace('~^https?://~', '', (string)$row['url'])) . '</a>'
                : h(t('acc.reason.' . (in_array($row['reason'], ['pack10', 'pack5', 'admin', 'gift', 'topup', 'site', 'refund', 'convert', 'spend'], true) ? $row['reason'] : 'other'))) ?></td></tr>
        <?php endforeach; ?>
      </table>
    </details>
  <?php endif; ?>
</section>

<?php
require_once __DIR__ . '/lib/site.php';
require_once __DIR__ . '/lib/sitepack.php';
$groups = site_groups((int)$user['id']);
foreach ($groups as $gHost => $g): ?>
  <section class="siteready compact">
    <div>
      <span class="eyebrow"><?= h(t('acc.group.eyebrow')) ?></span>
      <h2><?= h(t('acc.group.h', $g['n'], $gHost)) ?></h2>
      <p><?= h(t(empty($g['full']) ? 'acc.group.p2' : 'acc.group.p')) ?></p>
    </div>
    <div class="acts">
      <form method="post" action="account.php"><?= csrf_field() ?><input type="hidden" name="action" value="siteview"><input type="hidden" name="host" value="<?= h($gHost) ?>">
        <button type="submit" class="btn big"><?= h(t('site.ready.preview')) ?> &rarr;</button></form>
      <?php if (class_exists('ZipArchive') && !empty($g['full'])): ?>
        <form method="post" action="account.php"><?= csrf_field() ?><input type="hidden" name="action" value="sitezip"><input type="hidden" name="host" value="<?= h($gHost) ?>">
          <button type="submit" class="btn big ghost"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12m0 0-5-5m5 5 5-5M4 19h16"/></svg> <?= h(t('acc.group.zip')) ?></button></form>
      <?php endif; ?>
    </div>
  </section>
<?php endforeach; ?>

<?php if (!$audits): ?>
  <section class="empty">
    <h2><?= h(t('acc.empty.h')) ?></h2>
    <p class="muted"><?= h(t('acc.empty.p')) ?></p>
    <a class="btn" href="./"><?= h(t('acc.empty.btn')) ?></a>
  </section>
<?php else: ?>
  <section class="reports">
    <?php foreach ($audits as $a):
        $t = (string)$a['token'];
        $host = (string)parse_url((string)$a['url'], PHP_URL_HOST);
        $plan = audit_plan($a);
        $design = json_decode((string)($a['design'] ?? ''), true);
        $ds = $design ? (int)$design['score'] : null; ?>
      <article class="report">
        <div class="rmain">
          <a class="rhost" href="result.php?t=<?= h($t) ?>"><?= h($host) ?><?php $pp = rtrim((string)(parse_url((string)$a['url'], PHP_URL_PATH) ?? ''), '/'); if ($pp !== ''): ?><span class="pathpart"><?= h($pp) ?></span><?php endif; ?></a>
          <span class="muted small"><?= h(date(t('date'), strtotime((string)$a['created_at']))) ?> &middot; <?= h(t('acc.plan.' . $plan)) ?></span>
          <?php if ($plan !== 'none'): ?>
            <span class="rstatus <?= h((string)$a['redesign_status']) ?>"><?= h(t($a['redesign_status'] === 'done' ? 'acc.rd.done' : ($a['redesign_status'] === 'failed' ? 'acc.rd.failed' : 'acc.rd.working'))) ?></span>
          <?php endif; ?>
        </div>
        <div class="rscores">
          <?php if ($ds !== null): ?><span class="pill <?= $grade($ds, 75, 50) ?>"><?= h(t('acc.design')) ?> <b><?= $ds ?></b></span><?php endif; ?>
          <?php if ($a['overall'] !== null): ?><span class="pill <?= $grade((int)$a['overall'], 90, 50) ?>"><?= h(t('acc.tech')) ?> <b><?= (int)$a['overall'] ?></b></span><?php endif; ?>
        </div>
        <div class="ractions">
          <a class="btn small" href="result.php?t=<?= h($t) ?>"><?= h(t('acc.open_report')) ?></a>
          <?php if ($plan !== 'none' && $a['redesign_status'] === 'done'): ?>
            <a class="btn small ghost" href="preview.php?t=<?= h($t) ?>" target="_blank" rel="noopener"><?= h(t('acc.open_redesign')) ?></a>
            <?php if ($plan === 'full'): ?><a class="btn small ghost" href="download.php?t=<?= h($t) ?>"><?= h(t('acc.download')) ?></a><a class="btn small ghost" href="download.php?t=<?= h($t) ?>&amp;file=tokens">tokens.css</a><?php endif; ?>
          <?php endif; ?>
          <form method="post" action="account.php" onsubmit="return confirm(<?= h(json_encode(t('acc.remove_confirm'), JSON_UNESCAPED_UNICODE)) ?>)">
            <?= csrf_field() ?><input type="hidden" name="action" value="remove"><input type="hidden" name="t" value="<?= h($t) ?>">
            <button type="submit" class="linkbtn"><?= h(t('acc.remove')) ?></button>
          </form>
        </div>
      </article>
    <?php endforeach; ?>
  </section>
<?php endif; ?>

<section class="settings">
  <h2><?= h(t('acc.settings')) ?></h2>
  <div class="setgrid">
    <form method="post" action="account.php" class="authform">
      <h3><?= h(t('acc.change_pw')) ?></h3>
      <?= csrf_field() ?><input type="hidden" name="action" value="password">
      <label><?= h(t('acc.current_pw')) ?><input type="password" name="current" required autocomplete="current-password"></label>
      <label><?= h(t('auth.password_new')) ?><input type="password" name="password" required minlength="8" autocomplete="new-password"><small><?= h(t('auth.password_hint')) ?></small></label>
      <button type="submit" class="btn"><?= h(t('acc.save')) ?></button>
    </form>
    <form method="post" action="account.php" class="authform danger" onsubmit="return confirm(<?= h(json_encode(t('acc.delete.confirm'), JSON_UNESCAPED_UNICODE)) ?>)">
      <h3><?= h(t('acc.delete.h')) ?></h3>
      <p class="muted small"><?= h(t('acc.delete.p', business_contact_email())) ?></p>
      <?= csrf_field() ?><input type="hidden" name="action" value="delete">
      <label><?= h(t('acc.current_pw')) ?><input type="password" name="current" required autocomplete="current-password"></label>
      <button type="submit" class="btn danger"><?= h(t('acc.delete.btn')) ?></button>
    </form>
  </div>
</section>
<?php page_bottom();
