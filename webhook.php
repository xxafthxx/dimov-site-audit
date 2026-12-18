<?php
// Stripe webhook endpoint. Subscribe it to: checkout.session.completed
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/stripe.php';

$body = (string)file_get_contents('php://input');
$event = stripe_verify_event($body, $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '');
if (!$event) {
    http_response_code(400);
    exit('bad signature');
}
ensure_schema();

if (($event['type'] ?? '') === 'checkout.session.completed') {
    $s = $event['data']['object'];
    $plan = (string)($s['metadata']['plan'] ?? '');
    if ($plan === 'topup' || isset(pack_defs()[$plan])) {
        credit_pack($s, $plan);
        echo 'ok';
        exit;
    }
    // Accept only sessions this app created, for a known plan, at its full price in the right currency.
    // Without this, any other paid Checkout on the same Stripe account carrying an audit token would unlock a report.
    // The price is checked before discounts: the subtotal comes from the amount our server set when it created the
    // session, and a discount can only come from a promotion code made in the Stripe dashboard. A 100% code is paid
    // in full by the code, which Stripe reports as "no_payment_required".
    $ours = ($s['metadata']['app'] ?? '') === 'siteaudit'
        && in_array($plan, ['preview', 'full', 'upgrade'], true)
        && (int)($s['amount_subtotal'] ?? $s['amount_total'] ?? 0) >= plan_price($plan)
        && strtolower((string)($s['currency'] ?? '')) === strtolower((string)cfg('currency'))
        && in_array($s['payment_status'] ?? '', ['paid', 'no_payment_required'], true)
        && !empty($s['client_reference_id']);
    if (!$ours) {
        error_log('siteaudit webhook: ignored session ' . ($s['id'] ?? '?') . ' (not ours, unpaid, or wrong plan/amount/currency).');
        echo 'ignored';
        exit;
    }
    $email = $s['customer_details']['email'] ?? null;
    $token = $s['client_reference_id'];
    $find = db()->prepare('SELECT id FROM audits WHERE token = ?');
    $find->execute([$token]);
    $auditId = $find->fetchColumn() ?: null;
    // Record the payment once. The session id is unique, so a repeated delivery stops here.
    try {
        db()->prepare('INSERT INTO payments (audit_id, plan, amount_cents, currency, stripe_session, email, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$auditId, $plan, (int)$s['amount_total'], strtolower((string)$s['currency']), $s['id'], $email, date('Y-m-d H:i:s')]);
    } catch (PDOException $e) {
        if ((string)$e->getCode() === '23000') { // duplicate stripe_session: this payment was already recorded
            echo 'already recorded';
            exit;
        }
        throw $e;
    }
    // Each update only matches the state it expects, so a repeated delivery changes nothing.
    if ($plan === 'preview') {
        $st = db()->prepare("UPDATE audits SET paid = 1, plan = 'preview', email = ?, stripe_session = ?, redesign_status = 'queued'
                             WHERE token = ? AND paid = 0");
        $st->execute([$email, $s['id'], $token]);
    } elseif ($plan === 'full') {
        $st = db()->prepare("UPDATE audits SET paid = 1, plan = 'full', email = ?, stripe_session = ?, redesign_status = 'queued'
                             WHERE token = ? AND paid = 0");
        $st->execute([$email, $s['id'], $token]);
    } else {
        // Upgrade: the plan changes. If the customer wrote instructions when upgrading and the redesign
        // is finished, a new version with those instructions starts right away (it uses the free retry).
        $cur = db()->prepare("SELECT id, pending_note, pending_fresh, redesign_status, redesign_retries FROM audits WHERE token = ? AND paid = 1 AND plan = 'preview'");
        $cur->execute([$token]);
        $row = $cur->fetch();
        $note = trim((string)($row['pending_note'] ?? ''));
        // A new version starts when they wrote instructions, or asked for a completely new design.
        $fresh = (int)($row['pending_fresh'] ?? 0) === 1;
        $rerun = $row && ($note !== '' || $fresh) && in_array($row['redesign_status'], ['done', 'failed'], true);
        $st = db()->prepare("UPDATE audits SET plan = 'full', email = COALESCE(email, ?), pending_note = NULL, pending_fresh = 0, redesign_fresh = ?,
                             redesign_note = ?, redesign_status = ?, redesign_retries = ?, redesign_attempts = ?, redesign_stage = ?
                             WHERE token = ? AND paid = 1 AND plan = 'preview'");
        $st->execute([
            $email,
            $fresh ? 1 : 0,
            $note !== '' ? $note : null,
            $rerun ? 'queued' : ($row['redesign_status'] ?? 'none'),
            (int)($row['redesign_retries'] ?? 0) + ($rerun ? 1 : 0),
            0,
            null,
            $token,
        ]);
    }
    if ($st->rowCount() === 0) {
        error_log("siteaudit webhook: session {$s['id']} ({$plan}) matched no audit in the expected state; check it by hand.");
    }
}
echo 'ok';

/**
 * A pack was paid for: record the payment once and add its credits to the account.
 * Checked like plan payments: our app, paid in full, the right currency, a real account.
 */
function credit_pack(array $s, string $pack): void
{
    $paid = (int)($s['amount_total'] ?? 0);
    if ($pack === 'topup') {
        // Any amount: the credits follow from what was actually charged.
        $cents = 100; // the form enforces the real minimum; here only nonsense amounts are refused
        $credits = credits_for_cents($paid);
    } else {
        // An old fixed pack bought before credits were priced by page size: its pages at the conversion rate.
        [$pages, $cents] = pack_defs()[$pack];
        $credits = $pages * max(1, (int)(cfg('credit_legacy_rate') ?: 30));
    }
    $uid = (int)($s['metadata']['user_id'] ?? 0);
    $ok = ($s['metadata']['app'] ?? '') === 'siteaudit'
        && (int)($s['amount_total'] ?? 0) >= $cents
        && strtolower((string)($s['currency'] ?? '')) === strtolower((string)cfg('currency'))
        && ($s['payment_status'] ?? '') === 'paid'
        && ($s['client_reference_id'] ?? '') === 'u' . $uid;
    $st = db()->prepare('SELECT id FROM users WHERE id = ?');
    $st->execute([$uid]);
    if (!$ok || !$st->fetchColumn()) {
        error_log('siteaudit webhook: ignored pack session ' . ($s['id'] ?? '?') . ' (not ours, unpaid, wrong amount/currency or no account).');
        return;
    }
    $email = $s['customer_details']['email'] ?? null;
    $pdo = db();
    $pdo->beginTransaction();
    try {
        // The session id is unique in both tables, so a repeated delivery stops here.
        $pdo->prepare('INSERT INTO payments (audit_id, plan, amount_cents, currency, stripe_session, email, created_at) VALUES (NULL, ?, ?, ?, ?, ?, ?)')
            ->execute([$pack, (int)$s['amount_total'], strtolower((string)$s['currency']), $s['id'], $email, date('Y-m-d H:i:s')]);
        add_credits($uid, $credits, $pack === 'topup' ? 'topup' : $pack, null, (string)$s['id']);
        $pdo->commit();
    } catch (PDOException $e) {
        $pdo->rollBack();
        if ((string)$e->getCode() === '23000') {
            return; // already recorded
        }
        throw $e;
    }
}
