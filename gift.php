<?php
// Claim link for credits given from the admin panel. Works only for the account with the gift's email.
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/authpage.php';
ensure_schema();

$key = (string)($_GET['k'] ?? '');
$user = current_user();
if (!$user) {
    // Most people receiving a gift have no account yet, so start at sign-up (it links to sign-in too).
    redirect('/register.php?next=' . rawurlencode('/gift.php?k=' . $key));
}
[$n, $err] = claim_gift($user, $key);
if (!$err) {
    redirect('/account.php?gift=' . $n);
}
if ($err === 'gift.err.done') {
    redirect('/account.php');
}
auth_card_top(t('gift.title'), t('gift.title'));
?>
  <p class="formerr"><?= h(t($err, (string)$user['email'])) ?></p>
  <p><a class="btn" href="account.php"><?= h(t('gift.to_account')) ?></a></p>
  <?php if ($err === 'gift.err.email'): ?>
    <form method="post" action="logout.php" class="inline"><?= csrf_field() ?><button type="submit" class="linkbtn small"><?= h(t('gift.switch')) ?></button></form>
  <?php endif; ?>
<?php auth_card_bottom('');
