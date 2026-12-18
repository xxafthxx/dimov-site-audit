<?php
// Admin panel. Open to signed-in accounts whose email is in config.php 'admin_emails'; a 404 for everyone else.
require __DIR__ . '/lib/bootstrap.php';
ensure_schema();
$me = require_admin();
lang('en');

$p = (string)($_GET['p'] ?? 'dash');
$self = '/admin.php';

// ---- Actions (all POST, all CSRF-checked) -------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        http_response_code(400);
        exit('Form expired. Go back and reload the page.');
    }
    $action = (string)($_POST['action'] ?? '');
    $back = (string)($_POST['back'] ?? '');
    $back = safe_next($back, $self);
    $audit = isset($_POST['t']) ? audit_by_token((string)$_POST['t']) : null;
    $uid = (int)($_POST['uid'] ?? 0);

    switch ($action) {
        case 'gallery_run':
            // "Take pictures now": one page per request, so the browser can show progress and no request runs too long.
            require_once __DIR__ . '/lib/delivery.php';
            ignore_user_abort(true);
            set_time_limit(240);
            db()->exec("UPDATE audits SET gallery_state = 'queued' WHERE gallery_state = 'working' AND gallery_at < (NOW() - INTERVAL 15 MINUTE)");
            $pub = fn() => (int)db()->query("SELECT COUNT(*) FROM audits WHERE gallery_state = 'public'")->fetchColumn();
            $before = $pub();
            $did = gallery_jobs(true);
            $shown = max(0, $pub() - $before);
            $left = (int)db()->query("SELECT COUNT(*) FROM audits WHERE gallery_state = 'queued' AND gallery = 1 AND redesign_status = 'done'")->fetchColumn();
            $failed = (int)db()->query("SELECT COUNT(*) FROM audits WHERE gallery_state = 'failed'")->fetchColumn();
            header('Content-Type: application/json');
            header('Cache-Control: no-store');
            echo json_encode(['did' => $did, 'shown' => $shown, 'left' => $left, 'failed' => $failed]);
            exit;
        case 'cancel_all':
            db()->exec("UPDATE audits SET redesign_status = 'none', redesign_started = NULL WHERE redesign_status IN ('queued','working')");
            flash('Cancelled everything queued or running.');
            break;
        case 'stats_reset':
            // Start the dashboard's numbers from now. Nothing is deleted except the AI usage tally (only used here);
            // scans, payments, accounts and gallery examples stay, they just stop counting towards the figures.
            meta_set('stats_since', db_time());
            db()->exec('DELETE FROM ai_usage');
            $msg = 'The dashboard now counts from ' . date('j M Y, H:i') . '.';
            if (!empty($_POST['zero_credits'])) {
                $n = db()->exec('UPDATE users SET credits = 0 WHERE credits <> 0');
                $msg .= ' Credit balances cleared on ' . (int)$n . ' account' . ($n == 1 ? '' : 's') . '.';
            }
            flash($msg);
            break;
        case 'delete_unpaid':
            $st = db()->prepare('DELETE FROM audits WHERE paid = 0 AND created_at < ?');
            $st->execute([db_time(-86400)]);
            flash('Deleted ' . $st->rowCount() . ' unpaid scans older than a day.');
            break;
        case 'requeue':
            if ($audit) {
                $note = clean_note($_POST['note'] ?? '');
                db()->prepare("UPDATE audits SET paid = 1, plan = COALESCE(plan, 'full'), redesign_status = 'queued', redesign_stage = NULL,
                               redesign_log = NULL, redesign_started = NULL, redesign_attempts = 0, redesign_note = ? WHERE id = ?")
                    ->execute([$note !== '' ? $note : null, $audit['id']]);
                flash('Queued a new redesign (free). Cron will pick it up within a few minutes.');
            }
            break;
        case 'comp_full':
            if ($audit) {
                db()->prepare("UPDATE audits SET paid = 1, plan = 'full', redesign_status = CASE WHEN redesign_status IN ('none','failed') THEN 'queued' ELSE redesign_status END,
                               redesign_attempts = CASE WHEN redesign_status IN ('none','failed') THEN 0 ELSE redesign_attempts END WHERE id = ?")
                    ->execute([$audit['id']]);
                flash('Gave the complete package for free.');
            }
            break;
        case 'cancel':
            if ($audit) {
                db()->prepare("UPDATE audits SET redesign_status = 'none', redesign_started = NULL WHERE id = ? AND redesign_status IN ('queued','working')")->execute([$audit['id']]);
                flash('Cancelled. An AI request already running still finishes and is billed, but its result is thrown away.');
            }
            break;
        case 'delete_redesign':
            if ($audit) {
                db()->prepare("UPDATE audits SET redesign_status = 'none', redesign_html = NULL, redesign_log = NULL, redesign_stage = NULL,
                               shot_desktop = NULL, shot_mobile = NULL, redesign_started = NULL WHERE id = ?")->execute([$audit['id']]);
                db()->prepare('DELETE FROM redesign_versions WHERE audit_id = ?')->execute([$audit['id']]);
                flash('Redesign deleted, with its earlier versions. The audit and report remain.');
            }
            break;
        case 'delete_audit':
            if ($audit) {
                db()->prepare('DELETE FROM audits WHERE id = ?')->execute([$audit['id']]);
                flash('Audit deleted.');
                $back = '/admin.php?p=audits';
            }
            break;
        case 'disable':
        case 'enable':
            if ($uid && $uid !== (int)$me['id']) {
                db()->prepare('UPDATE users SET disabled = ? WHERE id = ?')->execute([$action === 'disable' ? 1 : 0, $uid]);
                if ($action === 'disable') {
                    db()->prepare('DELETE FROM user_sessions WHERE user_id = ?')->execute([$uid]);
                }
                flash($action === 'disable' ? 'Account disabled and signed out.' : 'Account enabled.');
            }
            break;
        case 'signout':
            if ($uid) {
                db()->prepare('DELETE FROM user_sessions WHERE user_id = ?')->execute([$uid]);
                flash('Signed out on every browser.');
            }
            break;
        case 'gallery_publish':
            if ($audit) {
                $label = trim(mb_substr((string)($_POST['label'] ?? ''), 0, 160));
                if (empty($audit['gallery']) && empty($_POST['override'])) {
                    flash('The owner has not agreed to be shown. Ask them first, then tick "They agreed by email".');
                    break;
                }
                db()->prepare("UPDATE audits SET gallery = 1, gallery_label = ?, gallery_state = 'queued', gallery_at = NOW(), gallery_tries = 0, gallery_error = NULL WHERE id = ? AND redesign_status = 'done'")
                    ->execute([$label !== '' ? $label : null, $audit['id']]);
                flash('Queued for the gallery. Taking the pictures now.');
                $back = '/admin.php?p=gallery&run=1';
            }
            break;
        case 'site_publish':
        case 'site_retake':
        case 'site_hide':
            require_once __DIR__ . '/lib/site.php';
            require_once __DIR__ . '/lib/sitepack.php';
            $st = db()->prepare('SELECT * FROM site_scans WHERE id = ?');
            $st->execute([(int)($_POST['sid'] ?? 0)]);
            $site = $st->fetch();
            if ($site && $action === 'site_retake') {
                db()->prepare("UPDATE audits SET gallery_state = 'queued', gallery_at = NOW(), gallery_tries = 0, gallery_error = NULL
                               WHERE site_id = ? AND gallery = 1 AND gallery_state IN ('public', 'failed')")->execute([$site['id']]);
                flash('New pictures queued for every page of the site. Taking them now.');
                $back = '/admin.php?p=gallery&run=1';
            } elseif ($site && $action === 'site_hide') {
                site_gallery_hide((int)$site['id']);
                flash('The whole site and its pages are out of the gallery.');
            } elseif ($site) {
                $agreed = (int)scalar("SELECT COUNT(*) FROM audits WHERE site_id = ? AND gallery = 1 AND redesign_status = 'done'", [$site['id']]);
                if (!$agreed && empty($_POST['override'])) {
                    flash('The owner has not agreed to show any page of this site. Ask them first, then tick "They agreed by email".');
                    break;
                }
                $n = site_gallery_publish($site, trim(mb_substr((string)($_POST['label'] ?? ''), 0, 160)), !empty($_POST['override']));
                flash('The site page is live. ' . $n . ' page' . ($n === 1 ? '' : 's') . ' queued for pictures. Taking them now.');
                $back = '/admin.php?p=gallery&run=1';
            }
            break;
        case 'gallery_label':
            if ($audit) {
                $label = trim(mb_substr((string)($_POST['label'] ?? ''), 0, 160));
                db()->prepare('UPDATE audits SET gallery_label = ? WHERE id = ?')->execute([$label !== '' ? $label : null, $audit['id']]);
                flash('Label saved.');
            }
            break;
        case 'gallery_hide':
            if ($audit) {
                db()->prepare("UPDATE audits SET gallery_state = 'hidden' WHERE id = ?")->execute([$audit['id']]);
                flash('Taken out of the gallery.');
            }
            break;
        case 'give_email':
            $email = strtolower(trim((string)($_POST['email'] ?? '')));
            $n = max(1, min(100000, (int)($_POST['n'] ?? 0)));
            $ml = in_array($_POST['mlang'] ?? '', ['en', 'bg'], true) ? (string)$_POST['mlang'] : 'en';
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
                flash('That email address does not look right.');
                break;
            }
            [$kind, , $sent] = give_credits_to_email($email, $n, $ml, !empty($_POST['notify']));
            lang('en');
            if ($kind === 'added') {
                flash("Added {$n} credits to {$email}'s account" . (!empty($_POST['notify']) ? ($sent ? ' and emailed them.' : ', but the email could not be sent.') : '.'));
            } else {
                flash("{$email} has no account yet. " . ($sent ? "Emailed them a link: the {$n} credits are added when they sign up or sign in with that email."
                    : 'The gift is saved, but the email could not be sent. Cancel it and try again later.'));
            }
            $back = '/admin.php?p=users';
            break;
        case 'cancel_gift':
            db()->prepare('UPDATE credit_gifts SET cancelled_at = ? WHERE id = ? AND claimed_at IS NULL')->execute([db_time(), (int)($_POST['gid'] ?? 0)]);
            flash('Gift cancelled. Its link no longer works.');
            $back = '/admin.php?p=users';
            break;
        case 'grant_credits':
            $n = max(-100000, min(100000, (int)($_POST['n'] ?? 0)));
            if ($uid && $n !== 0) {
                add_credits($uid, $n, 'admin');
                flash(($n > 0 ? 'Added ' : 'Removed ') . abs($n) . ' credit' . (abs($n) === 1 ? '' : 's') . '.');
            }
            break;
        case 'build_status':
            $bid = (int)($_POST['bid'] ?? 0);
            $status = in_array($_POST['status'] ?? '', ['new', 'contacted', 'won', 'lost'], true) ? (string)$_POST['status'] : 'new';
            db()->prepare('UPDATE build_requests SET status = ? WHERE id = ?')->execute([$status, $bid]);
            flash('Build request marked ' . $status . '.');
            break;
        case 'delete_user':
            if ($uid && $uid !== (int)$me['id']) {
                delete_user($uid);
                flash('Account deleted. Its reports remain, no longer tied to anyone.');
                $back = '/admin.php?p=users';
            }
            break;
    }
    redirect($back);
}

// ---- Helpers ---------------------------------------------------------------------------

/** One-off message shown after an action, carried in a short-lived cookie. */
function flash(?string $set = null): ?string
{
    if ($set !== null) {
        setcookie('sa_flash', $set, ['expires' => time() + 60, 'path' => cookie_path(), 'httponly' => true, 'samesite' => 'Lax']);
        return null;
    }
    $m = $_COOKIE['sa_flash'] ?? null;
    if ($m !== null) {
        setcookie('sa_flash', '', ['expires' => time() - 60, 'path' => cookie_path()]);
    }
    return is_string($m) ? $m : null;
}

function btn(string $action, string $label, array $hidden = [], string $confirm = '', string $class = ''): string
{
    $out = '<form method="post" action="admin.php" class="inline"' . ($confirm !== '' ? ' onsubmit="return confirm(' . h(json_encode($confirm)) . ')"' : '') . '>'
        . csrf_field() . '<input type="hidden" name="action" value="' . h($action) . '">'
        . '<input type="hidden" name="back" value="' . h((string)($_SERVER['REQUEST_URI'] ?? '')) . '">';
    foreach ($hidden as $k => $v) {
        $out .= '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">';
    }
    return $out . '<button type="submit" class="btn small ' . h($class) . '">' . h($label) . '</button></form>';
}

function eur(int $cents): string
{
    return '€' . number_format($cents / 100, 2);
}

function ago(?string $dt): string
{
    if (!$dt) {
        return '—';
    }
    $s = time() - strtotime($dt);
    if ($s < 60) {
        return 'just now';
    }
    if ($s < 3600) {
        return floor($s / 60) . ' min ago';
    }
    if ($s < 86400) {
        return floor($s / 3600) . ' h ago';
    }
    return date('j M Y', strtotime($dt));
}

function scalar(string $sql, array $args = [])
{
    $st = db()->prepare($sql);
    $st->execute($args);
    return $st->fetchColumn();
}

/** AI cost in US dollars for usage rows, at the per-million-token prices in config.php. */
function ai_cost(array $rows): float
{
    $prices = (array)(cfg('ai_prices') ?? []);
    $default = $prices['default'] ?? [2.0, 10.0];
    $usd = 0.0;
    foreach ($rows as $r) {
        [$in, $out] = $prices[$r['model']] ?? $default;
        $usd += $r['input_tokens'] / 1e6 * $in + $r['output_tokens'] / 1e6 * $out;
    }
    return $usd;
}

function cron_notice(): string
{
    $last = (int)(meta_get('cron_last') ?? 0);
    if ($last && $last > time() - 600) {
        return '<span class="ok">&#10003; Cron ran ' . ago(date('Y-m-d H:i:s', $last)) . '</span>';
    }
    return '<div class="draft"><b>' . ($last ? 'Cron has not run since ' . ago(date('Y-m-d H:i:s', $last)) . '.' : 'Cron has never run.')
        . '</b> Without it, redesigns run inside a web request and are usually cut off. In cPanel &rarr; Cron Jobs, run this every minute or every 5 minutes '
        . '(it uses the PHP version this site runs on, ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '):<br><code>/opt/cpanel/ea-php' . PHP_MAJOR_VERSION . PHP_MINOR_VERSION
        . '/root/usr/bin/php ' . h(__DIR__) . '/worker.php &gt;/dev/null 2&gt;&amp;1</code></div>';
}

/** Table of audits, used by the audits page and a customer's page. */
function audits_table(array $rows): string
{
    if (!$rows) {
        return '<p class="muted">Nothing here.</p>';
    }
    $out = '<div class="tablewrap"><table class="grid"><thead><tr><th>Site</th><th>Scanned</th><th>Design</th><th>Tech</th><th>Bought</th><th>Paid</th><th>Redesign</th><th>Account / buyer</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $design = json_decode((string)($r['design'] ?? ''), true);
        $plan = audit_plan($r);
        $scan = $r['status'] === 'done' ? '' : ' <span class="tag ' . ($r['status'] === 'failed' ? 'bad' : 'mid') . '">scan ' . h($r['status']) . '</span>';
        $rs = (string)$r['redesign_status'];
        $out .= '<tr><td><a href="admin.php?p=audit&amp;t=' . h($r['token']) . '"><b>' . h(parse_url((string)$r['url'], PHP_URL_HOST) ?: $r['url']) . '</b></a>' . $scan . '</td>'
            . '<td>' . h(ago($r['created_at'])) . '</td>'
            . '<td>' . ($design ? (int)$design['score'] : '—') . '</td>'
            . '<td>' . ($r['overall'] !== null ? (int)$r['overall'] : '—') . '</td>'
            . '<td>' . ($plan === 'none' ? '<span class="muted">—</span>' : '<span class="tag ' . ($plan === 'full' ? 'good' : 'mid') . '">' . h($plan) . '</span>') . '</td>'
            . '<td>' . ((int)($r['revenue'] ?? 0) > 0 ? eur((int)$r['revenue']) : '—') . '</td>'
            . '<td>' . ($rs === 'none' ? '—' : '<span class="tag ' . ($rs === 'done' ? 'good' : ($rs === 'failed' ? 'bad' : 'mid')) . '">' . h($rs) . '</span>') . '</td>'
            . '<td>' . (!empty($r['uemail']) ? '<a href="admin.php?p=user&amp;id=' . (int)$r['user_id'] . '">' . h($r['uemail']) . '</a>' : h((string)($r['email'] ?? ''))) . '</td></tr>';
    }
    return $out . '</tbody></table></div>';
}

const AUDIT_COLS = 'a.id, a.token, a.url, a.created_at, a.status, a.overall, a.design, a.paid, a.plan, a.redesign_status, a.email, a.user_id, u.email AS uemail,
    (SELECT SUM(amount_cents) FROM payments p WHERE p.audit_id = a.id) AS revenue';

// ---- Layout --------------------------------------------------------------------------------

function admin_top(string $title, string $tab): void
{
    // Read (and clear) the message from the last action before the page starts: clearing it sets a cookie.
    $flashMsg = flash();
    page_top('Admin: ' . $title, true);
    $test = str_starts_with((string)cfg('stripe_secret'), 'sk_test');
    echo '<div class="admin wrap"><div class="adminhead"><nav class="atabs">';
    $newBuilds = (int)scalar("SELECT COUNT(*) FROM build_requests WHERE status = 'new'");
    $tabs = ['dash' => 'Dashboard', 'audits' => 'Audits', 'users' => 'Customers', 'gallery' => 'Gallery', 'seo' => 'Search & AI discovery',
        'builds' => 'Build requests' . ($newBuilds ? " ({$newBuilds})" : '')];
    foreach ($tabs as $k => $label) {
        echo '<a href="admin.php?p=' . $k . '"' . ($tab === $k ? ' class="on"' : '') . '>' . $label . '</a>';
    }
    echo '</nav>' . ($test ? '<span class="tag mid">Stripe test mode</span>' : '<span class="tag good">Stripe live</span>') . '</div>';
    if ($m = $flashMsg) {
        echo '<p class="formok">' . h($m) . '</p>';
    }
}

function admin_bottom(): void
{
    echo '</div>';
    page_bottom();
}

// ---- Pages -----------------------------------------------------------------------------------

if ($p === 'audit') {
    $a = audit_by_token((string)($_GET['t'] ?? ''));
    if (!$a) {
        redirect('/admin.php?p=audits');
    }
    $t = (string)$a['token'];
    $host = (string)parse_url((string)$a['url'], PHP_URL_HOST);
    $plan = audit_plan($a);
    $rs = (string)$a['redesign_status'];
    $owner = null;
    if (!empty($a['user_id'])) {
        $st = db()->prepare('SELECT id, email FROM users WHERE id = ?');
        $st->execute([$a['user_id']]);
        $owner = $st->fetch() ?: null;
    }
    $st = db()->prepare('SELECT * FROM payments WHERE audit_id = ? ORDER BY id');
    $st->execute([$a['id']]);
    $payments = $st->fetchAll();
    $design = json_decode((string)($a['design'] ?? ''), true);

    admin_top($host, 'audits');
    ?>
    <p><a href="admin.php?p=audits">&larr; All audits</a></p>
    <h1 class="ah"><?= h($host) ?></h1>
    <div class="kv">
      <div><span>Address</span><b><a href="<?= h($a['url']) ?>" target="_blank" rel="noopener noreferrer"><?= h($a['url']) ?></a></b></div>
      <div><span>Scanned</span><b><?= h($a['created_at']) ?> (<?= h(ago($a['created_at'])) ?>)</b></div>
      <div><span>Scan</span><b><?= h($a['status']) ?><?= $a['error'] ? ' — ' . h($a['error']) : '' ?></b></div>
      <div><span>Scores</span><b>Design <?= $design ? (int)$design['score'] : '—' ?> · Technical <?= $a['overall'] !== null ? (int)$a['overall'] : '—' ?></b></div>
      <div><span>Language</span><b><?= h($a['lang'] ?? '—') ?></b></div>
      <div><span>Bought</span><b><?= h($plan) ?></b></div>
      <div><span>Buyer email</span><b><?= h($a['email'] ?? '—') ?></b></div>
      <div><span>Account</span><b><?= $owner ? '<a href="admin.php?p=user&amp;id=' . (int)$owner['id'] . '">' . h($owner['email']) . '</a>' : '—' ?></b></div>
      <div><span>Came from</span><b><?= h($a['source'] ?? '—') ?><?= !empty($a['campaign']) ? ' · campaign ' . h($a['campaign']) : '' ?><?= !empty($a['content']) ? ' · post ' . h($a['content']) : '' ?><?= !empty($a['credit_used']) ? ' · paid with ' . (int)($a['credit_cost'] ?? 0) . ' credits' : '' ?><?= !empty($a['site_id']) ? ' · whole-site order #' . (int)$a['site_id'] : '' ?><?= !empty($a['style_ref']) ? ' · matched the look of audit #' . (int)$a['style_ref'] : '' ?></b></div>
      <div><span>Real AI cost</span><b>$<?= number_format((float)($a['ai_usd'] ?? 0), 3) ?><?php if (!empty($a['credit_cost'])):
          $charged = (int)$a['credit_cost'] * credit_price_cents(); $cost = (int)round((float)$a['ai_usd'] * (float)(cfg('usd_to_eur') ?: 0.92) * 100); ?>
          · charged <?= eur($charged) ?> · margin <?= eur($charged - $cost) ?><?php endif; ?></b></div>
      <div><span>Customer instructions</span><b><?= !empty($a['redesign_note']) ? nl2br(h((string)$a['redesign_note'])) : '—' ?></b></div>
      <div><span>Redesign</span><b><?= h($rs) ?><?= in_array($rs, ['queued', 'working'], true) ? ' · step: ' . h($a['redesign_stage'] ?? '?') . ' · started ' . h(ago($a['redesign_started'] ?? null)) : '' ?> · attempts <?= (int)($a['redesign_attempts'] ?? 0) ?> · retries used <?= (int)($a['redesign_retries'] ?? 0) ?></b></div>
    </div>
    <p class="links">
      <a href="result.php?t=<?= h($t) ?>" target="_blank">Customer's report</a>
      <?php if ($plan !== 'none' && $rs === 'done'): ?> · <a href="preview.php?t=<?= h($t) ?>" target="_blank">Redesign as the customer sees it</a><?php endif; ?>
      <?php if ($rs === 'done'): ?> · <a href="download.php?t=<?= h($t) ?>">Download HTML</a><?php endif; ?>
    </p>
    <div class="actions">
      <?= btn('requeue', 'Generate the redesign again (free)', ['t' => $t]) ?>
      <details class="adminnote"><summary>Generate again with instructions…</summary>
        <form method="post" action="admin.php">
          <?= csrf_field() ?><input type="hidden" name="action" value="requeue"><input type="hidden" name="t" value="<?= h($t) ?>">
          <input type="hidden" name="back" value="<?= h((string)($_SERVER['REQUEST_URI'] ?? '')) ?>">
          <textarea name="note" rows="3" maxlength="1000" placeholder="What should change in the next version?"><?= h((string)($a['redesign_note'] ?? '')) ?></textarea>
          <button type="submit" class="btn small">Generate with these instructions (free)</button>
        </form>
      </details>
      <?php if ($plan !== 'full'): ?><?= btn('comp_full', 'Give complete package free', ['t' => $t], 'Give this audit the complete package without payment?') ?><?php endif; ?>
      <?php if (in_array($rs, ['queued', 'working'], true)): ?><?= btn('cancel', 'Cancel the redesign', ['t' => $t], 'Cancel this redesign?', 'danger') ?><?php endif; ?>
      <?php if ($a['redesign_html'] !== null || $a['redesign_log'] !== null): ?><?= btn('delete_redesign', 'Delete the redesign', ['t' => $t], 'Delete this redesign and its log? The audit stays.', 'danger') ?><?php endif; ?>
      <?= btn('delete_audit', 'Delete the whole audit', ['t' => $t], 'Delete this audit, its report and its redesign for good?', 'danger') ?>
    </div>
    <h2>Gallery</h2>
    <?php $gs = (string)($a['gallery_state'] ?? ''); ?>
    <p>Owner consent: <b><?= !empty($a['gallery']) ? 'yes' : 'no' ?></b> · State: <b><?= h($gs !== '' ? $gs : 'not published') ?></b>
      <?php if ($gs === 'public'): ?> · <a href="example.php?s=<?= h((string)$a['gallery_slug']) ?>" target="_blank">See the example</a><?php endif; ?></p>
    <?php if ($rs === 'done'): ?>
      <form method="post" action="admin.php" class="galleryform">
        <?= csrf_field() ?><input type="hidden" name="t" value="<?= h($t) ?>"><input type="hidden" name="back" value="<?= h((string)($_SERVER['REQUEST_URI'] ?? '')) ?>">
        <label>Label under the example (trade and city, for example "Air-conditioning company, Sofia")
          <input type="text" name="label" maxlength="160" value="<?= h((string)($a['gallery_label'] ?? '')) ?>"></label>
        <?php if (empty($a['gallery'])): ?><label class="check"><input type="checkbox" name="override" value="1"> They agreed by email (I have it in writing)</label><?php endif; ?>
        <button type="submit" name="action" value="<?= $gs === 'public' ? 'gallery_label' : 'gallery_publish' ?>" class="btn small"><?= $gs === 'public' ? 'Save label' : ($gs === 'failed' ? 'Try publishing again' : 'Publish to the gallery') ?></button>
        <?php if ($gs === 'public'): ?><button type="submit" name="action" value="gallery_publish" class="btn small ghost">Retake pictures</button><?php endif; ?>
        <?php if (in_array($gs, ['public', 'queued', 'failed'], true)): ?><button type="submit" name="action" value="gallery_hide" class="btn small danger">Take it down</button><?php endif; ?>
      </form>
    <?php else: ?><p class="muted">Available once the redesign is done.</p><?php endif; ?>
    <h2>Payments</h2>
    <?php if (!$payments): ?><p class="muted">None.</p><?php else: ?>
      <table class="grid"><thead><tr><th>When</th><th>Plan</th><th>Amount</th><th>Email</th><th>Stripe session</th></tr></thead><tbody>
      <?php foreach ($payments as $pm): ?>
        <tr><td><?= h($pm['created_at']) ?></td><td><?= h($pm['plan']) ?></td><td><?= eur((int)$pm['amount_cents']) ?></td><td><?= h($pm['email']) ?></td><td><code><?= h($pm['stripe_session']) ?></code></td></tr>
      <?php endforeach; ?>
      </tbody></table>
    <?php endif; ?>
    <h2>Log of the last redesign</h2>
    <?= cron_notice() ?>
    <pre class="log"><?= h($a['redesign_log'] ?: 'No log yet. It fills in line by line while a redesign runs.') ?></pre>
    <?php if (in_array($rs, ['queued', 'working'], true)): ?><script>setTimeout(() => location.reload(), 15000);</script><?php endif; ?>
    <?php
    admin_bottom();
    exit;
}

if ($p === 'audits') {
    $q = trim((string)($_GET['q'] ?? ''));
    $f = (string)($_GET['f'] ?? 'all');
    $page = max(1, (int)($_GET['page'] ?? 1));
    $filters = [
        'all' => ['All', '1=1'],
        'bought' => ['Bought', 'a.paid = 1'],
        'preview' => ['Redesign tier', "a.paid = 1 AND a.plan = 'preview'"],
        'full' => ['Complete package', "a.paid = 1 AND (a.plan = 'full' OR a.plan IS NULL)"],
        'unbought' => ['Not bought', "a.paid = 0 AND a.status = 'done'"],
        'running' => ['Running', "a.redesign_status IN ('queued','working') OR a.status IN ('new','running')"],
        'failed' => ['Failed', "a.status = 'failed' OR a.redesign_status = 'failed'"],
    ];
    $f = isset($filters[$f]) ? $f : 'all';
    $where = '(' . $filters[$f][1] . ')';
    $args = [];
    if ($q !== '') {
        $where .= ' AND (a.url LIKE ? OR a.email LIKE ? OR u.email LIKE ?)';
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $args = [$like, $like, $like];
    }
    $per = 50;
    $st = db()->prepare('SELECT ' . AUDIT_COLS . " FROM audits a LEFT JOIN users u ON u.id = a.user_id WHERE {$where} ORDER BY a.id DESC LIMIT " . ($per + 1) . ' OFFSET ' . (($page - 1) * $per));
    $st->execute($args);
    $rows = $st->fetchAll();
    $more = count($rows) > $per;
    $rows = array_slice($rows, 0, $per);
    $total = (int)scalar("SELECT COUNT(*) FROM audits a LEFT JOIN users u ON u.id = a.user_id WHERE {$where}", $args);

    admin_top('Audits', 'audits');
    ?>
    <div class="toolbar">
      <form method="get" action="admin.php" class="search">
        <input type="hidden" name="p" value="audits"><input type="hidden" name="f" value="<?= h($f) ?>">
        <input type="search" name="q" value="<?= h($q) ?>" placeholder="Search site or email">
        <button type="submit" class="btn small">Search</button>
      </form>
      <div class="bulk">
        <?= btn('cancel_all', 'Cancel all running', [], 'Cancel every queued and running redesign?', 'danger') ?>
        <?= btn('delete_unpaid', 'Delete unpaid scans older than a day', [], 'Delete every unpaid scan older than a day?', 'danger') ?>
      </div>
    </div>
    <nav class="chips">
      <?php foreach ($filters as $k => [$label]): ?>
        <a href="admin.php?p=audits&amp;f=<?= h($k) ?>&amp;q=<?= h(rawurlencode($q)) ?>"<?= $f === $k ? ' class="on"' : '' ?>><?= h($label) ?></a>
      <?php endforeach; ?>
    </nav>
    <p class="muted small"><?= $total ?> audit<?= $total === 1 ? '' : 's' ?></p>
    <?= audits_table($rows) ?>
    <div class="pager">
      <?php if ($page > 1): ?><a href="admin.php?p=audits&amp;f=<?= h($f) ?>&amp;q=<?= h(rawurlencode($q)) ?>&amp;page=<?= $page - 1 ?>">&larr; Newer</a><?php endif; ?>
      <?php if ($more): ?><a href="admin.php?p=audits&amp;f=<?= h($f) ?>&amp;q=<?= h(rawurlencode($q)) ?>&amp;page=<?= $page + 1 ?>">Older &rarr;</a><?php endif; ?>
    </div>
    <?php
    admin_bottom();
    exit;
}

if ($p === 'user') {
    $st = db()->prepare('SELECT * FROM users WHERE id = ?');
    $st->execute([(int)($_GET['id'] ?? 0)]);
    $u = $st->fetch();
    if (!$u) {
        redirect('/admin.php?p=users');
    }
    $st = db()->prepare('SELECT ' . AUDIT_COLS . ' FROM audits a LEFT JOIN users u ON u.id = a.user_id WHERE a.user_id = ? ORDER BY a.id DESC');
    $st->execute([$u['id']]);
    $rows = $st->fetchAll();
    $revenue = (int)scalar('SELECT COALESCE(SUM(p.amount_cents), 0) FROM payments p JOIN audits a ON a.id = p.audit_id WHERE a.user_id = ?', [$u['id']])
        + (int)scalar('SELECT COALESCE(SUM(p.amount_cents), 0) FROM payments p JOIN credit_log l ON l.stripe_session = p.stripe_session WHERE l.user_id = ?', [$u['id']]);
    $sessions = (int)scalar('SELECT COUNT(*) FROM user_sessions WHERE user_id = ? AND expires_at > ?', [$u['id'], db_time()]);
    $isMe = (int)$u['id'] === (int)$me['id'];

    admin_top((string)$u['email'], 'users');
    ?>
    <p><a href="admin.php?p=users">&larr; All customers</a></p>
    <h1 class="ah"><?= h($u['email']) ?> <?= $u['disabled'] ? '<span class="tag bad">disabled</span>' : '' ?> <?= is_admin($u) ? '<span class="tag good">admin</span>' : '' ?></h1>
    <div class="kv">
      <div><span>Registered</span><b><?= h($u['created_at']) ?></b></div>
      <div><span>Last sign-in</span><b><?= h(ago($u['last_login'])) ?></b></div>
      <div><span>Signed in on</span><b><?= $sessions ?> browser<?= $sessions === 1 ? '' : 's' ?></b></div>
      <div><span>Language</span><b><?= h($u['lang'] ?? '—') ?></b></div>
      <div><span>Reports</span><b><?= count($rows) ?></b></div>
      <div><span>Paid in total</span><b><?= eur($revenue) ?></b></div>
      <div><span>Credits left</span><b><?= (int)($u['credits'] ?? 0) ?> (<?= eur((int)($u['credits'] ?? 0) * credit_price_cents()) ?>)</b></div>
    </div>
    <form method="post" action="admin.php" class="inline">
      <?= csrf_field() ?><input type="hidden" name="action" value="grant_credits"><input type="hidden" name="uid" value="<?= (int)$u['id'] ?>">
      <input type="hidden" name="back" value="<?= h((string)($_SERVER['REQUEST_URI'] ?? '')) ?>">
      <input type="number" name="n" value="<?= estimate_credits(['chars' => 5000, 'imgs' => 12, 'nav' => 7, 'cyr' => false]) ?>" min="-100000" max="100000" style="width:100px"> <button type="submit" class="btn small">Add credits (negative removes)</button>
    </form>
    <?php if (!$isMe): ?>
      <div class="actions">
        <?= $u['disabled'] ? btn('enable', 'Enable account', ['uid' => (string)$u['id']]) : btn('disable', 'Disable account', ['uid' => (string)$u['id']], 'Disable this account and sign it out everywhere?', 'danger') ?>
        <?= btn('signout', 'Sign out everywhere', ['uid' => (string)$u['id']]) ?>
        <?= btn('delete_user', 'Delete account', ['uid' => (string)$u['id']], 'Delete this account? Its reports stay, no longer tied to anyone.', 'danger') ?>
      </div>
    <?php endif; ?>
    <h2>Reports</h2>
    <?= audits_table($rows) ?>
    <?php
    admin_bottom();
    exit;
}

if ($p === 'seo') {
    // ---- Marketing: search engines and AI discovery ------------------------------------------------
    $statsFrom = (string)(meta_get('stats_since') ?? '');
    $since = db_time(-30 * 86400);
    if ($statsFrom !== '' && $statsFrom > $since) {
        $since = $statsFrom;
    }
    $sinceDay = substr($since, 0, 10);
    $pvStart = (string)(scalar('SELECT MIN(day) FROM pageviews') ?? '');

    // Views of public pages per source (arrivals only; clicks between our own pages are "internal").
    $views = [];
    $st = db()->prepare("SELECT source, SUM(n) AS n FROM pageviews WHERE day >= ? AND source <> 'internal' GROUP BY source");
    $st->execute([$sinceDay]);
    foreach ($st->fetchAll() as $r) {
        [$ch, $grp] = source_channel((string)$r['source']);
        $views[$grp][$ch] = ($views[$grp][$ch] ?? 0) + (int)$r['n'];
    }
    // Scans, finished scans, purchases and revenue per source.
    $funnel = [];
    $st = db()->prepare("SELECT COALESCE(a.source, 'direct') AS src, COUNT(*) AS scans, SUM(a.overall IS NOT NULL) AS done, SUM(a.paid) AS paid,
        COALESCE(SUM((SELECT SUM(p.amount_cents) FROM payments p WHERE p.audit_id = a.id)), 0) AS revenue
        FROM audits a WHERE a.created_at >= ? GROUP BY COALESCE(a.source, 'direct')");
    $st->execute([$since]);
    foreach ($st->fetchAll() as $r) {
        [$ch, $grp] = source_channel((string)$r['src']);
        $f = &$funnel[$grp][$ch];
        $f = ['scans' => ($f['scans'] ?? 0) + (int)$r['scans'], 'done' => ($f['done'] ?? 0) + (int)$r['done'],
              'paid' => ($f['paid'] ?? 0) + (int)$r['paid'], 'revenue' => ($f['revenue'] ?? 0) + (int)$r['revenue']];
        unset($f);
    }
    // Tagged links (utm_campaign / utm_content): arrivals, scans, purchases and revenue for each campaign and post.
    $posts = [];
    $st = db()->prepare('SELECT source, campaign, content, SUM(n) AS n FROM campaign_views WHERE day >= ? GROUP BY source, campaign, content');
    $st->execute([$sinceDay]);
    foreach ($st->fetchAll() as $r) {
        $posts[$r['campaign'] . '|' . $r['content'] . '|' . $r['source']] = ['campaign' => (string)$r['campaign'], 'content' => (string)$r['content'],
            'source' => (string)$r['source'], 'visits' => (int)$r['n'], 'scans' => 0, 'done' => 0, 'paid' => 0, 'revenue' => 0];
    }
    $st = db()->prepare("SELECT COALESCE(a.source, 'direct') AS src, COALESCE(a.campaign, '') AS campaign, COALESCE(a.content, '') AS content,
        COUNT(*) AS scans, SUM(a.overall IS NOT NULL) AS done, SUM(a.paid) AS paid,
        COALESCE(SUM((SELECT SUM(p.amount_cents) FROM payments p WHERE p.audit_id = a.id)), 0) AS revenue
        FROM audits a WHERE a.created_at >= ? AND (a.campaign IS NOT NULL OR a.content IS NOT NULL)
        GROUP BY COALESCE(a.source, 'direct'), COALESCE(a.campaign, ''), COALESCE(a.content, '')");
    $st->execute([$since]);
    foreach ($st->fetchAll() as $r) {
        $key = $r['campaign'] . '|' . $r['content'] . '|' . $r['src'];
        $posts[$key] ??= ['campaign' => (string)$r['campaign'], 'content' => (string)$r['content'], 'source' => (string)$r['src'], 'visits' => 0];
        $posts[$key] = ['scans' => (int)$r['scans'], 'done' => (int)$r['done'], 'paid' => (int)$r['paid'], 'revenue' => (int)$r['revenue']] + $posts[$key];
    }
    krsort($posts);                                    // newest campaign first (names like siteaudit-2026-w48 sort by week)
    $groups = ['Search', 'AI assistants', 'Social', 'Campaigns', 'Other sites', 'Direct'];
    $pages = db()->prepare("SELECT page, lang, SUM(n) AS n, SUM(IF(source = 'internal', 0, n)) AS arrivals FROM pageviews WHERE day >= ?
                            GROUP BY page, lang ORDER BY n DESC LIMIT 20");
    $pages->execute([$sinceDay]);
    $pages = $pages->fetchAll();
    $pings = db()->query('SELECT url, state, tries, result, created_at, sent_at FROM seo_pings ORDER BY id DESC LIMIT 15')->fetchAll();

    // Quick checks of the public crawler files (live requests to this site).
    $base = rtrim((string)cfg('base_url'), '/');
    $root = (string)preg_replace('~^(https?://[^/]+).*$~', '$1', $base);
    $checks = [];
    foreach ([
        ['robots.txt (site root)', $root . '/robots.txt', 'Sitemap:'],
        ['sitemap.xml', $base . '/sitemap.xml', '<urlset'],
        ['llms.txt', $base . '/llms.txt', '# '],
        ['IndexNow key file', $base . '/' . indexnow_key() . '.txt', indexnow_key()],
        ['AI redesign page (EN)', seo_landing_url('en'), '<h1'],
        ['AI redesign page (BG)', seo_landing_url('bg'), '<h1'],
    ] as [$label, $url, $needle]) {
        try {
            $r = fetch_page($url, 400000, 6);
            $ok = $r['code'] === 200 && str_contains((string)$r['body'], $needle);
            $checks[] = [$label, $url, $ok, 'HTTP ' . $r['code'] . ($r['code'] === 200 && !$ok ? ', unexpected content' : '')];
        } catch (Throwable $e) {
            $checks[] = [$label, $url, false, mb_substr($e->getMessage(), 0, 80)];
        }
    }
    admin_top('Search & AI discovery', 'seo');
    $rate = fn(int $a, int $b) => $b > 0 ? number_format($a / $b * 100, 1) . '%' : '—';
    ?>
    <h1 class="ah">Search &amp; AI discovery</h1>
    <p class="muted">Last 30 days<?= $statsFrom !== '' && $since === $statsFrom ? ' (counting since ' . h(date('j M Y', strtotime($statsFrom))) . ')' : '' ?>.
      Search impressions, rankings and the queries people searched for are not available here: they are only in Google Search Console and Bing Webmaster Tools.</p>

    <section class="panel">
      <h2>Crawler files and pages</h2>
      <table class="grid"><thead><tr><th>Check</th><th>Address</th><th>Result</th></tr></thead><tbody>
      <?php foreach ($checks as [$label, $url, $ok, $note]): ?>
        <tr><td><?= h($label) ?></td><td><a href="<?= h($url) ?>" target="_blank" rel="noopener"><?= h($url) ?></a></td>
          <td><span class="tag <?= $ok ? 'good' : 'bad' ?>"><?= $ok ? 'OK' : 'Problem' ?></span> <span class="muted small"><?= h($note) ?></span></td></tr>
      <?php endforeach; ?>
        <tr><td>Google Search Console</td><td colspan="2"><?= trim((string)cfg('google_site_verification')) !== '' ? '<span class="tag good">Tag set</span>' : '<span class="tag mid">Not set</span> <span class="muted small">Add google_site_verification to config.php, or verify the domain by DNS.</span>' ?></td></tr>
        <tr><td>Bing Webmaster Tools</td><td colspan="2"><?= trim((string)cfg('bing_site_verification')) !== '' ? '<span class="tag good">Tag set</span>' : '<span class="tag mid">Not set</span> <span class="muted small">Add bing_site_verification to config.php, or import the site from Search Console.</span>' ?></td></tr>
      </tbody></table>
    </section>

    <section class="panel">
      <h2>Channels: visits, scans and sales</h2>
      <p class="muted small">Visits are views of the public pages by people (crawlers are not counted) when they arrive from outside the site<?= $pvStart !== '' ? ', counted since ' . h(date('j M Y', strtotime($pvStart))) : '' ?>.
        AI assistants appear only when they pass on where the visitor came from (ChatGPT usually does); many visits from AI tools arrive as Direct.</p>
      <?php if (!$views && !$funnel): ?><p class="muted">No visits or scans in this period yet.</p><?php else: ?>
      <table class="grid"><thead><tr><th>Channel</th><th>Visits</th><th>Scans</th><th>Finished</th><th>Bought</th><th>Visit → scan</th><th>Scan → sale</th><th>Revenue</th></tr></thead><tbody>
      <?php foreach ($groups as $g):
          $names = array_unique(array_merge(array_keys($views[$g] ?? []), array_keys($funnel[$g] ?? [])));
          if (!$names) { continue; }
          $gv = array_sum($views[$g] ?? []);
          $gs = array_sum(array_column($funnel[$g] ?? [], 'scans'));
          $gp = array_sum(array_column($funnel[$g] ?? [], 'paid'));
          $gr = array_sum(array_column($funnel[$g] ?? [], 'revenue')); ?>
        <tr class="grouprow"><td><b><?= h($g) ?></b></td><td><b><?= $pvStart !== '' ? $gv : '—' ?></b></td><td><b><?= $gs ?></b></td><td></td><td><b><?= $gp ?></b></td>
          <td><?= $pvStart !== '' ? $rate($gs, $gv) : '—' ?></td><td><?= $rate($gp, $gs) ?></td><td><b><?= eur($gr) ?></b></td></tr>
        <?php sort($names); foreach ($names as $ch): $f = $funnel[$g][$ch] ?? ['scans' => 0, 'done' => 0, 'paid' => 0, 'revenue' => 0]; $v = $views[$g][$ch] ?? 0; ?>
          <tr><td style="padding-left:22px"><?= h($ch) ?></td><td><?= $pvStart !== '' ? $v : '—' ?></td><td><?= $f['scans'] ?></td><td><?= $f['done'] ?></td><td><?= $f['paid'] ?></td>
            <td><?= $pvStart !== '' ? $rate($f['scans'], $v) : '—' ?></td><td><?= $rate($f['paid'], $f['scans']) ?></td><td><?= eur($f['revenue']) ?></td></tr>
        <?php endforeach; ?>
      <?php endforeach; ?>
      </tbody></table>
      <?php endif; ?>
      <p class="muted small">Tag your own links with <code>?src=name</code> (for example <code>?src=linkedin-post</code>, <code>?src=outreach</code>, <code>?src=youtube</code>); they show under Campaigns.
        Credit top-ups are not tied to one scan, so they are not in this table.</p>
    </section>

    <section class="panel">
      <h2>Campaigns and posts</h2>
      <p class="muted small">One row for each tagged link, from its <code>utm_campaign</code> (campaign) and <code>utm_content</code> (post):
        for example <code>?utm_source=facebook&amp;utm_campaign=siteaudit-2026-W48&amp;utm_content=tip-request</code>.
        A visitor keeps these tags while moving around the site, so a scan started on any page still counts for the post that brought them. Counted since version 19.</p>
      <?php if (!$posts): ?><p class="muted">No visits or scans from tagged links in this period yet.</p><?php else: ?>
      <table class="grid"><thead><tr><th>Campaign</th><th>Post</th><th>Source</th><th>Visits</th><th>Scans</th><th>Finished</th><th>Bought</th><th>Visit → scan</th><th>Scan → sale</th><th>Revenue</th></tr></thead><tbody>
      <?php foreach ($posts as $p): [$ch] = source_channel($p['source']); ?>
        <tr><td><?= h($p['campaign'] !== '' ? $p['campaign'] : '—') ?></td><td><?= h($p['content'] !== '' ? $p['content'] : '—') ?></td><td><?= h($ch) ?></td>
          <td><?= $p['visits'] ?></td><td><?= $p['scans'] ?></td><td><?= $p['done'] ?></td><td><?= $p['paid'] ?></td>
          <td><?= $rate($p['scans'], $p['visits']) ?></td><td><?= $rate($p['paid'], $p['scans']) ?></td><td><?= eur($p['revenue']) ?></td></tr>
      <?php endforeach; ?>
      </tbody></table>
      <?php endif; ?>
    </section>

    <section class="panel">
      <h2>Most viewed public pages</h2>
      <?php if (!$pages): ?><p class="muted">Not tracked yet. Views are counted from the first visit after this update.</p><?php else: ?>
      <table class="grid"><thead><tr><th>Page</th><th>Language</th><th>Views</th><th>Arrivals from outside</th></tr></thead><tbody>
      <?php foreach ($pages as $r): ?>
        <tr><td><?= h($r['page']) ?></td><td><?= h(strtoupper((string)$r['lang'])) ?></td><td><?= (int)$r['n'] ?></td><td><?= (int)$r['arrivals'] ?></td></tr>
      <?php endforeach; ?>
      </tbody></table>
      <?php endif; ?>
    </section>

    <section class="panel">
      <h2>IndexNow notices</h2>
      <p class="muted small">When an example goes public, its addresses are sent to IndexNow (used by Bing, Yandex and others) on the next cron run.
        Google does not use IndexNow; it finds new pages through the sitemap.</p>
      <?php if (!$pings): ?><p class="muted">None sent yet.</p><?php else: ?>
      <table class="grid"><thead><tr><th>Address</th><th>State</th><th>Queued</th><th>Sent</th><th>Result</th></tr></thead><tbody>
      <?php foreach ($pings as $r): ?>
        <tr><td class="small"><?= h($r['url']) ?></td><td><span class="tag <?= $r['state'] === 'sent' ? 'good' : ($r['state'] === 'failed' ? 'bad' : 'mid') ?>"><?= h($r['state']) ?></span><?= (int)$r['tries'] ? ' ×' . (int)$r['tries'] : '' ?></td>
          <td><?= h(ago($r['created_at'])) ?></td><td><?= $r['sent_at'] ? h(ago($r['sent_at'])) : '—' ?></td><td class="small"><?= h((string)$r['result']) ?></td></tr>
      <?php endforeach; ?>
      </tbody></table>
      <?php endif; ?>
    </section>
    <?php
    admin_bottom();
    exit;
}

if ($p === 'gallery') {
    $rows = db()->query("SELECT a.token, a.url, a.gallery, a.gallery_state, a.gallery_label, a.gallery_slug, a.created_at, a.redesign_status, a.gallery_error, a.gallery_tries
                         FROM audits a WHERE (a.gallery = 1 OR a.gallery_state IS NOT NULL) AND a.paid = 1 ORDER BY a.id DESC LIMIT 200")->fetchAll();
    admin_top('Gallery', 'gallery');
    ?>
    <h1 class="ah">Gallery</h1>
    <p class="muted">Paid redesigns whose owners agreed to be shown. Open one to add a label and publish it: the pictures of the
      original and the redesign are taken right away, and the example goes on <a href="examples.php" target="_blank">the public gallery</a>.</p>
    <?php
    $waiting = (int)db()->query("SELECT COUNT(*) FROM audits WHERE gallery_state = 'queued' AND gallery = 1 AND redesign_status = 'done'")->fetchColumn();
    ?>
    <div class="panel gallery-run" id="grun">
      <div><b>Pictures waiting:</b> <span id="grun-left"><?= $waiting ?></span> <span id="grun-msg" class="muted small"><?= $waiting ? 'Cron takes them within a few minutes, or start now.' : 'Nothing waiting.' ?></span></div>
      <button type="button" class="btn small" id="grun-btn" data-csrf="<?= h(csrf_token()) ?>" data-auto="<?= !empty($_GET['run']) ? '1' : '' ?>">Take pictures now</button>
    </div>
    <script>
    (function () {
      var btn = document.getElementById('grun-btn'), left = document.getElementById('grun-left'), msg = document.getElementById('grun-msg');
      var busy = false, done = 0;
      function step() {
        var body = new URLSearchParams({action: 'gallery_run', csrf: btn.dataset.csrf});
        fetch('admin.php', {method: 'POST', body: body, credentials: 'same-origin'})
          .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
          .then(function (d) {
            left.textContent = d.left;
            done += d.shown || 0;
            if (d.did && d.left > 0) {
              msg.textContent = (done ? done + ' finished. ' : '') + (d.shown ? 'Working on the next page…' : 'That one failed, trying again…');
              step();
            } else {
              busy = false;
              btn.disabled = false;
              btn.textContent = 'Take pictures now';
              msg.textContent = (done ? done + ' page' + (done === 1 ? '' : 's') + ' finished.' : 'No new pictures.') + (d.failed ? ' ' + d.failed + ' failed (reason in the table).' : '') + ' Reloading…';
              setTimeout(function () { location.href = 'admin.php?p=gallery'; }, 1200);
            }
          })
          .catch(function (e) {
            busy = false;
            btn.disabled = false;
            btn.textContent = 'Try again';
            msg.textContent = 'Stopped: ' + e.message + '. Cron will carry on, or press the button again.';
          });
      }
      function start() {
        if (busy) return;
        busy = true; done = 0;
        btn.disabled = true;
        btn.textContent = 'Taking pictures…';
        msg.textContent = 'Working on the first page (about 30–60 seconds each)…';
        step();
      }
      btn.addEventListener('click', start);
      if (btn.dataset.auto && +left.textContent > 0) start();
    })();
    </script>
    <?php
    $sites = db()->query("SELECT s.id, s.url, s.gallery_state, s.gallery_label, s.gallery_slug, u.email,
                          SUM(a.redesign_status = 'done' AND a.paid = 1) AS done, SUM(a.gallery = 1 AND a.redesign_status = 'done') AS agreed,
                          SUM(a.gallery_state = 'public') AS public, SUM(a.gallery_state IN ('queued','working')) AS waiting,
                          SUM(a.gallery_state = 'failed') AS failed, MAX(a.gallery_error) AS err
                          FROM site_scans s JOIN audits a ON a.site_id = s.id LEFT JOIN users u ON u.id = s.user_id
                          WHERE s.status IN ('ordered','finished') GROUP BY s.id HAVING done >= 2 ORDER BY s.id DESC LIMIT 100")->fetchAll();
    if ($sites): ?>
      <h2>Whole sites</h2>
      <p class="muted small">Publishes the site as one example: a page with every page's before and after, and a link to click through the redesigned site.
        Only pages the owner agreed to show are included. Pictures are taken by cron, a few pages per run.</p>
      <div class="tablewrap"><table class="grid"><thead><tr><th>Site</th><th>Owner</th><th>Pages</th><th>Agreed</th><th>State</th><th>Publish</th></tr></thead><tbody>
      <?php foreach ($sites as $sr):
          $host = (string)preg_replace('/^www\./i', '', (string)parse_url((string)$sr['url'], PHP_URL_HOST));
          $live = $sr['gallery_state'] === 'public'; ?>
        <tr><td><b><?= h($host) ?></b><?= $live ? '<br><a href="example.php?site=' . h(rawurlencode((string)$sr['gallery_slug'])) . '" target="_blank">View</a>' : '' ?></td>
          <td><?= h((string)($sr['email'] ?? '—')) ?></td>
          <td><?= (int)$sr['done'] ?></td><td><?= (int)$sr['agreed'] ?> of <?= (int)$sr['done'] ?></td>
          <td><?= h($sr['gallery_state'] ?? 'not published') ?><?= $live ? ' · ' . (int)$sr['public'] . ' shown' . ((int)$sr['waiting'] ? ', ' . (int)$sr['waiting'] . ' waiting for pictures' : '') . ((int)$sr['failed'] ? ', <b class="errtxt">' . (int)$sr['failed'] . ' failed</b>' : '') : '' ?>
            <?php if (!empty($sr['err']) && ((int)$sr['failed'] || (int)$sr['waiting'])): ?><br><small class="errtxt"><?= h((string)$sr['err']) ?></small><?php endif; ?></td>
          <td><form method="post" action="admin.php" class="inline siteform-admin">
              <?= csrf_field() ?><input type="hidden" name="sid" value="<?= (int)$sr['id'] ?>"><input type="hidden" name="back" value="/admin.php?p=gallery">
              <input type="text" name="label" maxlength="160" placeholder="Label, e.g. Plumber in Sofia" value="<?= h((string)($sr['gallery_label'] ?? '')) ?>">
              <?php if ((int)$sr['agreed'] < (int)$sr['done']): ?><label class="check"><input type="checkbox" name="override" value="1"> Owner agreed by email for all pages</label><?php endif; ?>
              <button type="submit" name="action" value="site_publish" class="btn small"><?= $live ? ((int)$sr['failed'] ? 'Try failed pages again' : 'Update / add new pages') : 'Publish the whole site' ?></button>
              <?php if ($live): ?><button type="submit" name="action" value="site_retake" class="btn small ghost" onclick="return confirm('Take new pictures of every page? They disappear from the gallery for a few minutes while new ones are taken.')">Retake all pictures</button><?php endif; ?>
              <?php if ($live): ?><button type="submit" name="action" value="site_hide" class="btn small danger" onclick="return confirm('Take the whole site and its pages out of the gallery?')">Take it down</button><?php endif; ?>
            </form></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
      <h2>Single pages</h2>
    <?php endif; ?>
    <?php if (!$rows): ?><p class="muted">No consented redesigns yet.</p><?php else: ?>
      <div class="tablewrap"><table class="grid"><thead><tr><th>Page</th><th>Consent</th><th>State</th><th>Label</th><th>Redesign</th><th></th></tr></thead><tbody>
      <?php foreach ($rows as $r): ?>
        <tr><td><?= h(preg_replace('~^https?://~', '', (string)$r['url'])) ?></td><td><?= $r['gallery'] ? 'yes' : 'no' ?></td>
          <td><?= h($r['gallery_state'] ?? 'not published') ?><?= $r['gallery_state'] === 'queued' && (int)$r['gallery_tries'] > 0 ? ' (retry ' . ((int)$r['gallery_tries'] + 1) . ' of 3)' : '' ?>
            <?php if (!empty($r['gallery_error']) && in_array($r['gallery_state'], ['failed', 'queued'], true)): ?><br><small class="errtxt"><?= h((string)$r['gallery_error']) ?></small><?php endif; ?></td>
          <td class="clip" title="<?= h($r['gallery_label'] ?? '') ?>"><?= h($r['gallery_label'] ?? '') ?></td><td><?= h($r['redesign_status']) ?></td>
          <td><a href="admin.php?p=audit&amp;t=<?= h($r['token']) ?>">Open</a><?= $r['gallery_state'] === 'public' ? ' · <a href="example.php?s=' . h($r['gallery_slug']) . '" target="_blank">View</a>' : '' ?></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <?php endif; ?>
    <?php
    admin_bottom();
    exit;
}

if ($p === 'builds') {
    // Every request, as a spreadsheet file to keep (opens in Excel or Google Sheets).
    if (isset($_GET['csv'])) {
        $all = db()->query('SELECT b.*, a.url FROM build_requests b LEFT JOIN audits a ON a.id = b.audit_id ORDER BY b.id DESC')->fetchAll();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="build-requests-' . date('Y-m-d') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF"); // so Excel reads the Cyrillic correctly
        fputcsv($out, ['Date', 'Page', 'Name', 'Email', 'Phone', 'Message', 'Status', 'Email sent']);
        foreach ($all as $r) {
            // A leading = + - @ would make a spreadsheet treat the cell as a formula.
            $cell = fn($v) => preg_match('/^[=+\-@]/', (string)$v) ? "'" . $v : (string)$v;
            fputcsv($out, array_map($cell, [$r['created_at'], (string)$r['url'], $r['name'], $r['email'], (string)$r['phone'], (string)$r['message'],
                $r['status'], $r['mailed'] === null ? '' : ($r['mailed'] ? 'yes' : 'no')]));
        }
        fclose($out);
        exit;
    }
    $rows = db()->query('SELECT b.*, a.url, a.token FROM build_requests b LEFT JOIN audits a ON a.id = b.audit_id ORDER BY b.id DESC LIMIT 200')->fetchAll();
    admin_top('Build requests', 'builds');
    ?>
    <h1 class="ah">Build requests</h1>
    <p class="muted">Everyone who asked for a quote, from a free report or a finished redesign. Every request is saved here first;
      a copy is also emailed to <?= h((string)cfg('upsell_email')) ?> (the last column shows whether that email went out).</p>
    <p><a class="btn small ghost" href="admin.php?p=builds&amp;csv=1">Download all as a spreadsheet (CSV)</a></p>
    <?php if (!$rows): ?><p class="muted">None yet.</p><?php else: ?>
      <div class="tablewrap"><table class="grid"><thead><tr><th>When</th><th>Page</th><th>Name</th><th>Contact</th><th>Message</th><th>Status</th><th>Email</th></tr></thead><tbody>
      <?php foreach ($rows as $r): ?>
        <tr><td><?= h($r['created_at']) ?></td>
          <td><?= $r['token'] ? '<a href="admin.php?p=audit&amp;t=' . h($r['token']) . '">' . h(preg_replace('~^https?://~', '', (string)$r['url'])) . '</a>' : '—' ?></td>
          <td><?= h($r['name']) ?></td><td><a href="mailto:<?= h($r['email']) ?>"><?= h($r['email']) ?></a><?= $r['phone'] ? '<br>' . h($r['phone']) : '' ?></td>
          <td><?= nl2br(h((string)($r['message'] ?? ''))) ?></td>
          <td><form method="post" action="admin.php" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="build_status"><input type="hidden" name="bid" value="<?= (int)$r['id'] ?>">
            <input type="hidden" name="back" value="<?= h((string)($_SERVER['REQUEST_URI'] ?? '')) ?>">
            <select name="status" onchange="this.form.submit()"><?php foreach (['new', 'contacted', 'won', 'lost'] as $o): ?><option<?= $r['status'] === $o ? ' selected' : '' ?>><?= $o ?></option><?php endforeach; ?></select></form></td>
          <td><?= $r['mailed'] === null ? '<span class="muted">—</span>' : ($r['mailed'] ? '<span class="tag good">sent</span>' : '<span class="tag bad">not sent</span>') ?></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <?php endif; ?>
    <?php
    admin_bottom();
    exit;
}

if ($p === 'users') {
    $q = trim((string)($_GET['q'] ?? ''));
    $page = max(1, (int)($_GET['page'] ?? 1));
    $per = 50;
    $where = '1=1';
    $args = [];
    if ($q !== '') {
        $where = 'u.email LIKE ?';
        $args = ['%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%'];
    }
    $st = db()->prepare("SELECT u.id, u.email, u.created_at, u.last_login, u.disabled,
        (SELECT COUNT(*) FROM audits a WHERE a.user_id = u.id) AS n_audits,
        (SELECT COUNT(*) FROM audits a WHERE a.user_id = u.id AND a.paid = 1) AS n_bought,
        (SELECT COALESCE(SUM(p.amount_cents), 0) FROM payments p JOIN audits a ON a.id = p.audit_id WHERE a.user_id = u.id) AS revenue
        FROM users u WHERE {$where} ORDER BY u.id DESC LIMIT " . ($per + 1) . ' OFFSET ' . (($page - 1) * $per));
    $st->execute($args);
    $rows = $st->fetchAll();
    $more = count($rows) > $per;
    $rows = array_slice($rows, 0, $per);
    $total = (int)scalar("SELECT COUNT(*) FROM users u WHERE {$where}", $args);

    admin_top('Customers', 'users');
    ?>
    <div class="toolbar">
      <form method="get" action="admin.php" class="search">
        <input type="hidden" name="p" value="users">
        <input type="search" name="q" value="<?= h($q) ?>" placeholder="Search email">
        <button type="submit" class="btn small">Search</button>
      </form>
    </div>
    <section class="givebox">
      <h3 class="sub">Give credits to an email</h3>
      <form method="post" action="admin.php" class="giveform"><?= csrf_field() ?><input type="hidden" name="action" value="give_email">
        <input type="email" name="email" placeholder="name@example.com" required style="min-width:240px">
        <input type="number" name="n" value="<?= estimate_credits(['chars' => 5000, 'imgs' => 12, 'nav' => 7, 'cyr' => false]) ?>" min="1" max="100000" style="width:100px" required> credits
        <select name="mlang"><option value="bg">Email in Bulgarian</option><option value="en">Email in English</option></select>
        <label class="small"><input type="checkbox" name="notify" value="1" checked> Email them</label>
        <button type="submit" class="btn small">Give credits</button>
      </form>
      <p class="muted small">A typical page costs about <?= estimate_credits(['chars' => 5000, 'imgs' => 12, 'nav' => 7, 'cyr' => false]) ?> credits (<?= credits_money(estimate_credits(['chars' => 5000, 'imgs' => 12, 'nav' => 7, 'cyr' => false])) ?>).
        If the email has an account, the credits are added at once. If not, they get a link and the credits are added when they sign up or sign in with that same email (the link alone is not enough, so nobody else can take them).</p>
      <?php $gifts = db()->query('SELECT * FROM credit_gifts WHERE claimed_at IS NULL AND cancelled_at IS NULL ORDER BY id DESC LIMIT 50')->fetchAll();
      if ($gifts): ?>
        <div class="tablewrap"><table class="grid"><thead><tr><th>Waiting to be claimed</th><th>Credits</th><th>Sent</th><th></th></tr></thead><tbody>
        <?php foreach ($gifts as $g): ?>
          <tr><td><?= h($g['email']) ?></td><td><?= (int)$g['credits'] ?></td><td><?= h(ago($g['created_at'])) ?></td>
            <td><form method="post" action="admin.php" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="cancel_gift"><input type="hidden" name="gid" value="<?= (int)$g['id'] ?>">
              <button type="submit" class="linkbtn small">Cancel</button></form></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
      <?php endif; ?>
    </section>
    <p class="muted small"><?= $total ?> account<?= $total === 1 ? '' : 's' ?></p>
    <?php if (!$rows): ?><p class="muted">No accounts yet.</p><?php else: ?>
      <div class="tablewrap"><table class="grid"><thead><tr><th>Email</th><th>Registered</th><th>Last sign-in</th><th>Reports</th><th>Bought</th><th>Paid</th><th>Status</th></tr></thead><tbody>
      <?php foreach ($rows as $r): ?>
        <tr><td><a href="admin.php?p=user&amp;id=<?= (int)$r['id'] ?>"><b><?= h($r['email']) ?></b></a></td>
          <td><?= h(ago($r['created_at'])) ?></td><td><?= h(ago($r['last_login'])) ?></td>
          <td><?= (int)$r['n_audits'] ?></td><td><?= (int)$r['n_bought'] ?></td><td><?= (int)$r['revenue'] > 0 ? eur((int)$r['revenue']) : '—' ?></td>
          <td><?= $r['disabled'] ? '<span class="tag bad">disabled</span>' : '<span class="tag good">active</span>' ?></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <?php endif; ?>
    <div class="pager">
      <?php if ($page > 1): ?><a href="admin.php?p=users&amp;q=<?= h(rawurlencode($q)) ?>&amp;page=<?= $page - 1 ?>">&larr; Newer</a><?php endif; ?>
      <?php if ($more): ?><a href="admin.php?p=users&amp;q=<?= h(rawurlencode($q)) ?>&amp;page=<?= $page + 1 ?>">Older &rarr;</a><?php endif; ?>
    </div>
    <?php
    admin_bottom();
    exit;
}

// ---- Dashboard ------------------------------------------------------------------------------
// "Start counting from now" (below): nothing before that moment counts towards the figures.
$statsFrom = (string)(meta_get('stats_since') ?? '');
$clamp = fn(string $since): string => ($statsFrom !== '' && $statsFrom > $since) ? $statsFrom : $since;
$periods = array_map($clamp, ['Today' => date('Y-m-d 00:00:00'), 'Last 7 days' => db_time(-7 * 86400), 'Last 30 days' => db_time(-30 * 86400)]);
$stats = [];
foreach ($periods as $label => $since) {
    $scans = (int)scalar('SELECT COUNT(*) FROM audits WHERE created_at >= ?', [$since]);
    $bought = (int)scalar('SELECT COUNT(*) FROM audits WHERE created_at >= ? AND paid = 1', [$since]);
    $stats[$label] = [
        'scans' => $scans,
        'sales' => (int)scalar('SELECT COUNT(*) FROM payments WHERE created_at >= ?', [$since]),
        'revenue' => (int)scalar('SELECT COALESCE(SUM(amount_cents), 0) FROM payments WHERE created_at >= ?', [$since]),
        'conv' => $scans ? $bought / $scans * 100 : 0.0,
        'users' => (int)scalar('SELECT COUNT(*) FROM users WHERE created_at >= ?', [$since]),
    ];
}

// Costs over 30 days (estimates).
$since30 = $clamp(db_time(-30 * 86400));
$st = db()->prepare('SELECT model, SUM(input_tokens) AS input_tokens, SUM(output_tokens) AS output_tokens, SUM(calls) AS calls FROM ai_usage WHERE day >= ? GROUP BY model');
$st->execute([date('Y-m-d', time() - 30 * 86400)]);
$usage = $st->fetchAll();
$aiUsd = ai_cost($usage);
$aiEur = (int)round($aiUsd * (float)(cfg('usd_to_eur') ?: 0.92) * 100);
$nPay30 = $stats['Last 30 days']['sales'];
$rev30 = $stats['Last 30 days']['revenue'];
$feePct = (float)(cfg('stripe_fee_pct') ?? 1.5);
$feeFixed = (int)(cfg('stripe_fee_fixed_cents') ?? 25);
$fees30 = (int)round($rev30 * $feePct / 100 + $nPay30 * $feeFixed);

// Last 14 days, per day.
$days = [];
for ($i = 13; $i >= 0; $i--) {
    $days[date('Y-m-d', time() - $i * 86400)] = ['scans' => 0, 'sales' => 0, 'revenue' => 0];
}
$first = $clamp(array_key_first($days) . ' 00:00:00');
$st = db()->prepare('SELECT DATE(created_at) AS d, COUNT(*) AS n FROM audits WHERE created_at >= ? GROUP BY DATE(created_at)');
$st->execute([$first]);
foreach ($st->fetchAll() as $r) {
    if (isset($days[$r['d']])) {
        $days[$r['d']]['scans'] = (int)$r['n'];
    }
}
$st = db()->prepare('SELECT DATE(created_at) AS d, COUNT(*) AS n, SUM(amount_cents) AS c FROM payments WHERE created_at >= ? GROUP BY DATE(created_at)');
$st->execute([$first]);
foreach ($st->fetchAll() as $r) {
    if (isset($days[$r['d']])) {
        $days[$r['d']]['sales'] = (int)$r['n'];
        $days[$r['d']]['revenue'] = (int)$r['c'];
    }
}
$maxScans = max(1, max(array_column($days, 'scans')));

// Scans, sales and revenue per channel (the ?src= or referring site the visitor arrived with).
$st = db()->prepare("SELECT COALESCE(a.source, 'unknown') AS src, COUNT(*) AS scans, SUM(a.paid) AS bought,
    COALESCE(SUM((SELECT SUM(p.amount_cents) FROM payments p WHERE p.audit_id = a.id)), 0) AS revenue
    FROM audits a WHERE a.created_at >= ? GROUP BY COALESCE(a.source, 'unknown') ORDER BY scans DESC LIMIT 25");
$st->execute([$since30]);
$bySource = $st->fetchAll();
$packs30 = (int)scalar("SELECT COALESCE(SUM(amount_cents), 0) FROM payments WHERE audit_id IS NULL AND (plan LIKE 'pack%' OR plan = 'topup') AND created_at >= ?", [$since30]);
$packsN30 = (int)scalar("SELECT COUNT(*) FROM payments WHERE audit_id IS NULL AND (plan LIKE 'pack%' OR plan = 'topup') AND created_at >= ?", [$since30]);
// Credit redesigns: what was charged against what the AI really cost, per finished page.
$cr = db()->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(credit_cost), 0) AS credits, COALESCE(SUM(ai_usd), 0) AS usd, COALESCE(MAX(ai_usd), 0) AS maxusd,
                     COALESCE(SUM(site_id IS NOT NULL), 0) AS site FROM audits WHERE credit_used = 1 AND redesign_status = 'done' AND created_at >= ?");
$cr->execute([$since30]);
$credit30 = $cr->fetch();
$owed = (int)scalar('SELECT COALESCE(SUM(credits), 0) FROM users');

$queued = (int)scalar("SELECT COUNT(*) FROM audits WHERE redesign_status = 'queued'");
$working = (int)scalar("SELECT COUNT(*) FROM audits WHERE redesign_status = 'working'");
$st = db()->prepare('SELECT ' . AUDIT_COLS . " FROM audits a LEFT JOIN users u ON u.id = a.user_id WHERE a.redesign_status = 'failed' AND a.created_at >= ? ORDER BY a.id DESC LIMIT 10");
$st->execute([db_time(-7 * 86400)]);
$failed = $st->fetchAll();
$st = db()->prepare('SELECT ' . AUDIT_COLS . ' FROM audits a LEFT JOIN users u ON u.id = a.user_id ORDER BY a.id DESC LIMIT 8');
$st->execute();
$latest = $st->fetchAll();

$b = (array)(cfg('business') ?? []);
$checks = [
    ['Business details for terms and privacy', trim((string)($b['name'] ?? '')) !== '' && trim((string)($b['company_id'] ?? '')) !== '' && trim((string)($b['email'] ?? '')) !== ''],
    ['AI key', (string)cfg('ai_key') !== ''],
    ['Google PageSpeed key', (string)cfg('psi_key') !== ''],
    [cfg('screenshotone_key') ? 'Sharp pictures: ScreenshotOne'
        : (cfg('hd_screenshots') === false ? 'Sharp pictures (switched off: hd_screenshots is false)'
        : 'Sharp pictures: Microlink' . (trim((string)cfg('microlink_key')) !== '' ? ' (your key, 25 a day)' : ' (no key: 5 a day; add microlink_key for 25)')),
        cfg('screenshotone_key') || (cfg('hd_screenshots') !== false && trim((string)cfg('microlink_key')) !== '')],
    ['Unsplash key (stock photos)', (string)cfg('unsplash_key') !== ''],
    ['Stripe webhook secret', str_starts_with((string)cfg('stripe_webhook_secret'), 'whsec_') && strlen((string)cfg('stripe_webhook_secret')) >= 20 && cfg('stripe_webhook_secret') !== 'whsec_...'],
];
// Security checks.
$adminEmails = array_values(array_filter(array_map('trim', (array)(cfg('admin_emails') ?? []))));
$confirmed = 0;
foreach ($adminEmails as $ae) {
    $confirmed += (int)scalar('SELECT COUNT(*) FROM users WHERE email = ? AND email_verified = 1 AND disabled = 0', [strtolower($ae)]);
}
$checks[] = ['Site address uses https://', stripos((string)cfg('base_url'), 'https://') === 0];
$checks[] = ['Every admin email has a confirmed account (' . $confirmed . ' of ' . count($adminEmails) . ')', $adminEmails && $confirmed === count($adminEmails)];
// The value the server applied before our code switched errors off: php.ini, then this folder's .user.ini.
$checks[] = ['PHP errors hidden from visitors (server setting; upload .user.ini if this is red)', !in_array(strtolower(DISPLAY_ERRORS_AT_START), ['1', 'on', 'stdout', 'yes', 'true'], true)];
// Is .htaccess working? README.md and lib/ must not open from the web. Checked once a day.
$webCheck = json_decode((string)(meta_get('webcheck') ?? ''), true);
if (!is_array($webCheck) || ($webCheck['at'] ?? 0) < time() - 86400 || isset($_GET['recheck'])) {
    $codes = [];
    foreach (['README.md', 'lib/auth.php', 'config.example.php', 'schema.sql'] as $path) {
        $ch = curl_init(cfg('base_url') . '/' . $path);
        curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_FOLLOWLOCATION => false]);
        curl_exec($ch);
        $codes[$path] = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    }
    $webCheck = ['at' => time(), 'codes' => $codes];
    meta_set('webcheck', json_encode($webCheck));
}
$open = array_keys(array_filter($webCheck['codes'], fn($c) => $c === 200));
$unreached = in_array(0, $webCheck['codes'], true);
$checks[] = [$open ? 'Private files can be opened from the web: ' . implode(', ', $open) . ' (upload .htaccess)'
    : ($unreached ? 'Could not check private files (the server cannot reach its own address)' : 'Private files are blocked from the web'), !$open && !$unreached];

admin_top('Dashboard', 'dash');
?>
<div class="periods">
  <?php foreach ($stats as $label => $s): ?>
    <section class="period">
      <h3><?= h($label) ?></h3>
      <div class="tiles">
        <div><b><?= $s['scans'] ?></b><span>scans</span></div>
        <div><b><?= $s['sales'] ?></b><span>sales</span></div>
        <div><b><?= eur($s['revenue']) ?></b><span>revenue</span></div>
        <div><b><?= number_format($s['conv'], 1) ?>%</b><span>scans bought</span></div>
        <div><b><?= $s['users'] ?></b><span>new accounts</span></div>
      </div>
    </section>
  <?php endforeach; ?>
</div>

<section class="panel">
  <h2>Last 14 days</h2>
  <div class="chart" role="img" aria-label="Scans and sales per day for the last 14 days">
    <?php foreach ($days as $d => $v): ?>
      <div class="col" title="<?= h(date('D j M', strtotime($d))) ?>: <?= $v['scans'] ?> scans, <?= $v['sales'] ?> sales, <?= eur($v['revenue']) ?>">
        <span class="n"><?= $v['sales'] ?: '' ?></span>
        <div class="bars"><i class="s" style="height:<?= round($v['scans'] / $maxScans * 100) ?>%"></i><i class="p" style="height:<?= $v['scans'] ? round($v['sales'] / $maxScans * 100) : 0 ?>%"></i></div>
        <small><?= h(date('j', strtotime($d))) ?></small>
      </div>
    <?php endforeach; ?>
  </div>
  <p class="legend"><span class="s"></span> Scans <span class="p"></span> Sales (number above the bar)</p>
</section>

<div class="two">
  <section class="panel">
    <h2>Money, last 30 days</h2>
    <table class="money">
      <tr><td>Revenue</td><td><?= eur($rev30) ?></td></tr>
      <tr><td>Stripe fees (estimate, <?= h((string)$feePct) ?>% + <?= eur($feeFixed) ?> each)</td><td>&minus;<?= eur($fees30) ?></td></tr>
      <tr><td>AI usage (estimate, $<?= number_format($aiUsd, 2) ?>)</td><td>&minus;<?= eur($aiEur) ?></td></tr>
      <tr class="total"><td>Left over (estimate)</td><td><?= eur($rev30 - $fees30 - $aiEur) ?></td></tr>
    </table>
    <?php if ((int)$credit30['n'] > 0):
        $chargedC = (int)$credit30['credits'] * credit_price_cents();
        $realC = (int)round((float)$credit30['usd'] * (float)(cfg('usd_to_eur') ?: 0.92) * 100); ?>
      <h3 class="sub">Pages paid with credits</h3>
      <table class="money">
        <tr><td><?= (int)$credit30['n'] ?> finished pages (<?= (int)$credit30['site'] ?> from whole-site orders), charged</td><td><?= eur($chargedC) ?></td></tr>
        <tr><td>Their real AI cost (most expensive page $<?= number_format((float)$credit30['maxusd'], 2) ?>)</td><td>&minus;<?= eur($realC) ?></td></tr>
        <tr class="total"><td>Margin on credit pages</td><td><?= eur($chargedC - $realC) ?> (<?= $chargedC ? round(($chargedC - $realC) / $chargedC * 100) : 0 ?>%)</td></tr>
      </table>
    <?php endif; ?>
    <p class="muted small">Credits customers hold but have not spent: <b><?= $owed ?></b> (<?= eur($owed * credit_price_cents()) ?>). A typical page is priced at <b><?= estimate_credits(['chars' => 5000, 'imgs' => 12, 'nav' => 7, 'cyr' => false]) ?></b> credits; prices never go below the worst case the code allows, plus fees.</p>
    <p class="muted small">AI cost counts every AI call, including design reviews on free scans. Prices per million tokens come from <code>ai_prices</code> in config.php; check them against the Claude Console. Figures before this update are not included.</p>
  </section>
  <section class="panel">
    <h2>System</h2>
    <p><?= cron_notice() ?></p>
    <p>Redesigns: <b><?= $queued ?></b> queued, <b><?= $working ?></b> running</p>
    <ul class="checks">
      <?php foreach ($checks as [$label, $ok]): ?><li class="<?= $ok ? 'ok' : 'no' ?>"><?= $ok ? '&#10003;' : '&#10007;' ?> <?= h($label) ?></li><?php endforeach; ?>
    </ul>
  </section>
</div>

<section class="panel">
  <h2>Where scans came from, last 30 days</h2>
  <p class="muted small">Tag links with <code>?src=name</code> (for example <code>?src=linkedin</code>, <code>?src=outbound</code>). Visitors without a tag are counted by the site that linked to them, or as direct.
    Credit top-ups: <b><?= $packsN30 ?></b> for <b><?= eur($packs30) ?></b> (not tied to one scan, so not in this table).</p>
  <?php if (!$bySource): ?><p class="muted">No scans yet.</p><?php else: ?>
    <table class="grid"><thead><tr><th>Source</th><th>Scans</th><th>Bought</th><th>Rate</th><th>Revenue</th></tr></thead><tbody>
    <?php foreach ($bySource as $r): ?>
      <tr><td><?= h($r['src']) ?></td><td><?= (int)$r['scans'] ?></td><td><?= (int)$r['bought'] ?></td>
        <td><?= $r['scans'] ? number_format((int)$r['bought'] / (int)$r['scans'] * 100, 1) . '%' : '—' ?></td><td><?= eur((int)$r['revenue']) ?></td></tr>
    <?php endforeach; ?>
    </tbody></table>
  <?php endif; ?>
</section>

<?php if ($failed): ?>
  <section class="panel">
    <h2>Failed redesigns, last 7 days</h2>
    <?= audits_table($failed) ?>
  </section>
<?php endif; ?>

<section class="panel">
  <h2>Latest scans <a class="small" href="admin.php?p=audits">See all &rarr;</a></h2>
  <?= audits_table($latest) ?>
</section>
<section class="panel">
  <h2>Start counting from zero</h2>
  <p class="muted small">
    <?php if ($statsFrom !== ''): ?>The figures above count from <b><?= h(date('j M Y, H:i', strtotime($statsFrom))) ?></b>.<?php else: ?>The figures above include everything so far, test scans and test payments too.<?php endif; ?>
    Press this once testing is done: revenue, sales, scans, AI cost and profit start again from now. Nothing is deleted:
    scans, reports, accounts and gallery examples stay as they are.</p>
  <form method="post" class="inline" onsubmit="return confirm('Start every dashboard figure from zero now?');">
    <?= csrf_field() ?><input type="hidden" name="action" value="stats_reset">
    <label class="small"><input type="checkbox" name="zero_credits" value="1"> Also set every account's credit balance to 0 (test credits)</label>
    <button class="btn small danger">Start counting from now</button>
  </form>
</section>
<?php
admin_bottom();
