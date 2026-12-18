<?php
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/authpage.php';
ensure_schema();

$sent = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = (string)($_POST['email'] ?? '');
    if (filter_var($email, FILTER_VALIDATE_EMAIL) && !login_blocked($email)) {
        send_reset($email); // sends at most one email every five minutes per account
    }
    $sent = true;
}
auth_card_top(t('auth.forgot.title'), t('auth.forgot.title'), $sent ? '' : t('auth.forgot.p'));
if ($sent): ?>
  <?= auth_ok(t('auth.forgot.sent')) ?>
<?php else: ?>
  <form method="post" action="forgot.php" class="authform">
    <label><?= h(t('auth.email')) ?><input type="email" name="email" required autocomplete="email" autofocus></label>
    <button type="submit" class="btn"><?= h(t('auth.forgot.btn')) ?></button>
  </form>
<?php endif;
auth_card_bottom('<a href="login.php">' . h(t('auth.login.link')) . '</a>');
