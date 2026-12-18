<?php
// Generates redesigns for paid audits.
//  - From cron (recommended):  php /home/USER/public_html/siteaudit/worker.php
//  - From the result page:     worker.php?t=TOKEN  (only that one audit, only if paid and queued)
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/redesign.php';
require __DIR__ . '/lib/delivery.php';
require_once __DIR__ . '/lib/sitepack.php';

ignore_user_abort(true);
set_time_limit(900);

ensure_schema();

// A page that matches another page's look waits until that page is finished (or has failed).
const STYLE_READY = "(a.style_ref IS NULL OR NOT EXISTS (SELECT 1 FROM audits r WHERE r.id = a.style_ref AND r.redesign_status IN ('queued','working')))";

function style_ready(int $id): bool
{
    $st = db()->prepare('SELECT COUNT(*) FROM audits a WHERE a.id = ? AND ' . STYLE_READY);
    $st->execute([$id]);
    return (bool)$st->fetchColumn();
}

if (PHP_SAPI === 'cli') {
    meta_set('cron_last', (string)time());
    // Retry anything that has been "working" for over 20 minutes (the process was killed).
    db()->exec("UPDATE audits SET redesign_status = 'queued'
                WHERE redesign_status = 'working' AND (redesign_started IS NULL OR redesign_started < (NOW() - INTERVAL 20 MINUTE))");
    // At most cfg('max_parallel') redesigns at once (3 by default), so a whole-site order does not
    // start dozens of processes when cron runs every minute.
    $running = (int)db()->query("SELECT COUNT(*) FROM audits WHERE redesign_status = 'working'")->fetchColumn();
    $free = max(0, min(2, max(1, (int)(cfg('max_parallel') ?: 3)) - $running));
    $jobs = $free ? db()->query("SELECT a.* FROM audits a WHERE a.paid = 1 AND a.redesign_status = 'queued' AND " . STYLE_READY . "
                                 ORDER BY a.id LIMIT {$free}")->fetchAll() : [];

    // Housekeeping once per run: stop retrying jobs that keep dying, and delete old data.
    foreach (db()->query("SELECT id FROM audits WHERE redesign_status = 'queued' AND redesign_attempts >= 3")->fetchAll(PDO::FETCH_COLUMN) as $deadId) {
        db()->prepare("UPDATE audits SET redesign_status = 'failed' WHERE id = ? AND redesign_status = 'queued'")->execute([$deadId]);
        refund_failed_credit((int)$deadId);
    }
    $days = max(7, (int)(cfg('retention_days') ?: 60));
    db()->exec("DELETE FROM audits WHERE paid = 0 AND created_at < (NOW() - INTERVAL {$days} DAY)");
    db()->exec("UPDATE audits SET ip = NULL WHERE ip IS NOT NULL AND created_at < (NOW() - INTERVAL 30 DAY)");
    db()->exec("UPDATE audits SET shots = NULL WHERE shots IS NOT NULL AND created_at < (NOW() - INTERVAL 30 DAY)");
    // Earlier versions of pages that no longer exist.
    db()->exec('DELETE v FROM redesign_versions v LEFT JOIN audits a ON a.id = v.audit_id WHERE a.id IS NULL');
    // Gallery pictures: several per run, so a whole site is published within minutes (at most about 75 seconds of each run).
    // A picture run that died is retried after 15 minutes.
    db()->exec("UPDATE audits SET gallery_state = 'queued' WHERE gallery_state = 'working' AND gallery_at < (NOW() - INTERVAL 15 MINUTE)");
    $galleryUntil = time() + 75;
    for ($g = 0; $g < 6 && time() < $galleryUntil && gallery_jobs(); $g++) {
    }
    // New public examples: one IndexNow notice for everything queued (Bing, Yandex and other IndexNow engines).
    try {
        $sent = indexnow_send();
        if ($sent !== '' && PHP_SAPI === 'cli') {
            echo $sent . "\n";
        }
        db()->exec("DELETE FROM seo_pings WHERE state IN ('sent','failed') AND created_at < (NOW() - INTERVAL 90 DAY)");
    } catch (Throwable $e) {
        error_log('IndexNow: ' . $e->getMessage());
    }
} else {
    $one = audit_by_token((string)($_GET['t'] ?? ''));
    $jobs = ($one && $one['paid'] && $one['redesign_status'] === 'queued' && style_ready((int)$one['id'])) ? [$one] : [];
}

foreach ($jobs as $job) {
    $claim = db()->prepare("UPDATE audits SET redesign_status = 'working', redesign_started = NOW(), redesign_attempts = redesign_attempts + 1
                            WHERE id = ? AND redesign_status = 'queued' AND redesign_attempts < 3");
    $claim->execute([$job['id']]);
    if ($claim->rowCount() === 0) {
        continue;
    }
    $link = cfg('base_url') . '/result.php?t=' . $job['token'];
    rlog_start((int)$job['id']);
    lang((string)($job['lang'] ?? '') ?: null);
    rlog('---- Redesign for ' . $job['url'] . ' (audit ' . $job['id'] . ', attempt ' . ((int)($job['redesign_attempts'] ?? 0) + 1) . ') ----');
    rlog(PHP_SAPI === 'cli'
        ? 'Running from cron (no time limit).'
        : 'Running from the browser. If this log stops without "done" or "FAILED", the hosting cut the request off: set up the cron job.');
    rstage('reading');
    try {
        // Read the page fresh; fall back to what the free scan stored if the site is down.
        try {
            $extract = extract_content(fetch_page($job['url']));
        } catch (Throwable $e) {
            $extract = json_decode((string)$job['extract'], true) ?: [];
            if (!isset($extract['text'])) {
                throw $e;
            }
        }
        probe_images($extract);
        $shots = json_decode((string)($job['shots'] ?? ''), true) ?: desktop_screenshots($extract['url']);
        $titles = array_map(fn($i) => issue_text($i)[0], json_decode((string)$job['issues'], true) ?: []);
        $review = json_decode((string)($job['design'] ?? ''), true) ?: null;

        $note = trim((string)($job['redesign_note'] ?? ''));
        // "Match the look": another finished redesign of the same site, by the same customer.
        $styleRef = '';
        if (!empty($job['style_ref'])) {
            $ref = db()->prepare("SELECT redesign_html FROM audits WHERE id = ? AND redesign_status = 'done' AND user_id <=> ?");
            $ref->execute([(int)$job['style_ref'], $job['user_id']]);
            $styleRef = (string)($ref->fetchColumn() ?: '');
        }
        // With instructions, the new version is built on the design the customer saw, unless they asked for a new one.
        $previous = ($note !== '' && empty($job['redesign_fresh'])) ? (string)($job['redesign_html'] ?? '') : '';
        $rejected = !empty($job['redesign_fresh']) ? (string)($job['redesign_html'] ?? '') : '';
        $html = generate_redesign($extract, $titles, $shots, $review, $note, $previous, $styleRef, $rejected);
        // Only save if the job is still ours: the owner may have cancelled or deleted it meanwhile.
        $save = db()->prepare("UPDATE audits SET redesign_html = ?, shot_desktop = NULL, shot_mobile = NULL WHERE id = ? AND redesign_status = 'working'");
        $save->execute([$html, $job['id']]);
        $stillOurs = $save->rowCount() > 0;
        // The design this one replaced stays available as an earlier version of the page.
        if ($stillOurs && trim((string)($job['redesign_html'] ?? '')) !== '' && (string)$job['redesign_html'] !== $html) {
            db()->prepare('INSERT INTO redesign_versions (audit_id, html, created_at) VALUES (?, ?, ?)')
                ->execute([$job['id'], $job['redesign_html'], $job['redesign_started'] ?: $job['created_at']]);
        }

        // Redesign-tier buyers see the live page in the protected viewer (preview.php); no pictures needed.
        $done = db()->prepare("UPDATE audits SET redesign_status = 'done' WHERE id = ? AND redesign_status = 'working'");
        $done->execute([$job['id']]);
        if (!$stillOurs || $done->rowCount() === 0) {
            rlog('Cancelled by the owner while running; result discarded.');
            db()->prepare('UPDATE audits SET redesign_log = ? WHERE id = ?')->execute([rlog(), $job['id']]);
            continue;
        }
        rlog('Done.');
        // Pages of the same site bought separately become one website in the viewer, with working links between them.
        try {
            site_attach($job);
        } catch (Throwable $e) {
            error_log('Site grouping failed for audit ' . $job['id'] . ': ' . $e->getMessage());
        }
        $msg = t('mail.ready', $link, upsell_text(), (string)cfg('upsell_email'));
    } catch (Throwable $e) {
        rlog('FAILED: ' . $e->getMessage());
        error_log('Redesign failed for audit ' . $job['id'] . ': ' . $e->getMessage());
        $fail = db()->prepare("UPDATE audits SET redesign_status = 'failed' WHERE id = ? AND redesign_status = 'working'");
        $fail->execute([$job['id']]);
        if ($fail->rowCount() === 0) {
            db()->prepare('UPDATE audits SET redesign_log = ? WHERE id = ?')->execute([rlog(), $job['id']]);
            continue;
        }
        $msg = t('mail.failed', $link, (string)cfg('upsell_email'));
        // Credits are given back for a page that never got a redesign.
        if (!empty($job['credit_used']) && empty($job['redesign_html'])) {
            refund_failed_credit((int)$job['id']);
            $msg = t('mail.failed_refund', $link, (string)cfg('upsell_email'));
        }
        @mail((string)cfg('upsell_email'), 'Redesign FAILED for ' . $job['url'], $link . "\n" . $e->getMessage(), 'From: ' . cfg('mail_from'));
    }
    db()->prepare('UPDATE audits SET redesign_log = ? WHERE id = ?')->execute([rlog(), $job['id']]);
    rlog_start(0);
    // Pages of a whole-site order get one email when the last page is finished, not one each.
    if (!empty($job['site_id'])) {
        site_order_progress((int)$job['site_id']);
        continue;
    }
    if (!empty($job['email'])) {
        $subject = '=?UTF-8?B?' . base64_encode(t('mail.subject')) . '?=';
        @mail($job['email'], $subject, $msg,
            'From: ' . cfg('site_name') . ' <' . cfg('mail_from') . ">\r\nReply-To: " . cfg('upsell_email')
            . "\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit");
    }
}
echo 'ok';

/**
 * Publishes gallery examples the owner approved in the admin panel: photographs the original
 * page and the clean redesign on desktop and phone, then makes the example public. One per run.
 */
/** When every page of a whole-site order is finished, marks the order finished and emails the customer once. */
function site_order_progress(int $siteId): void
{
    $left = db()->prepare("SELECT COUNT(*) FROM audits WHERE site_id = ? AND redesign_status IN ('queued','working')");
    $left->execute([$siteId]);
    if ((int)$left->fetchColumn() > 0) {
        return;
    }
    $mark = db()->prepare("UPDATE site_scans SET status = 'finished', updated_at = ? WHERE id = ? AND status = 'ordered'");
    $mark->execute([db_time(), $siteId]);
    if ($mark->rowCount() === 0) {
        return;
    }
    $st = db()->prepare('SELECT s.url, u.email, u.lang FROM site_scans s JOIN users u ON u.id = s.user_id WHERE s.id = ?');
    $st->execute([$siteId]);
    $o = $st->fetch();
    if (!$o) {
        return;
    }
    lang((string)($o['lang'] ?? '') ?: null);
    $n = db()->prepare("SELECT SUM(redesign_status = 'done'), COUNT(*) FROM audits WHERE site_id = ?");
    $n->execute([$siteId]);
    [$done, $all] = $n->fetch(PDO::FETCH_NUM);
    $body = t('mail.site_ready', (string)parse_url((string)$o['url'], PHP_URL_HOST), (int)$done, (int)$all,
        cfg('base_url') . '/site.php?id=' . $siteId, (string)cfg('upsell_email'));
    @mail((string)$o['email'], '=?UTF-8?B?' . base64_encode(t('mail.site_subject')) . '?=', $body,
        'From: ' . cfg('site_name') . ' <' . cfg('mail_from') . ">\r\nReply-To: " . cfg('upsell_email')
        . "\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit");
}
