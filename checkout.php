<?php
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/stripe.php';

$audit = audit_by_token((string)($_REQUEST['t'] ?? ''));
if (!$audit || $audit['status'] !== 'done') {
    redirect('/');
}
$back = '/result.php?t=' . $audit['token'];
$plan = (string)($_POST['plan'] ?? '');
$current = audit_plan($audit);
// Only offer what makes sense from the current state.
$allowed = $current === 'none' ? ['preview', 'full'] : ($current === 'preview' ? ['upgrade'] : []);
if (!in_array($plan, $allowed, true)) {
    redirect($back);
}
// The buyer must agree to the terms and to delivery starting straight away (see terms.php).
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_POST['agree'])) {
    redirect($back . '#unlock');
}
lang((string)($audit['lang'] ?? '') ?: null);
// Gallery consent and "match the look of another page" are remembered now and used once paid.
if ($plan !== 'upgrade') {
    $ref = valid_style_ref(current_user(), $audit, $_POST['match'] ?? 0);
    db()->prepare('UPDATE audits SET gallery = ?, style_ref = ? WHERE id = ? AND paid = 0')
        ->execute([empty($_POST['gallery']) ? 0 : 1, $ref ?: null, $audit['id']]);
}
// Instructions written in the upgrade panel are kept until the payment is confirmed.
if ($plan === 'upgrade') {
    $note = clean_note($_POST['note'] ?? '');
    $fresh = ($_POST['mode'] ?? 'keep') === 'fresh' ? 1 : 0;
    db()->prepare('UPDATE audits SET pending_note = ?, pending_fresh = ? WHERE id = ?')->execute([$note !== '' ? $note : null, $fresh, $audit['id']]);
}
try {
    header('Location: ' . stripe_checkout_url($audit, $plan), true, 303);
} catch (Throwable $e) {
    error_log($e->getMessage());
    page_top(t('pay.unavailable.h'));
    echo '<section class="wait"><h1>' . h(t('pay.unavailable.h')) . '</h1><p>' . h(t('pay.unavailable.p')) . '</p></section>';
    page_bottom();
}
