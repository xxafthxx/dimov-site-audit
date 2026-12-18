<?php
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/authpage.php';
ensure_schema();
header('Referrer-Policy: no-referrer');

$id = (int)($_REQUEST['u'] ?? 0);
$key = (string)($_REQUEST['k'] ?? '');
$user = reset_user($id, $key);
$err = null;
if ($user && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $pw = (string)($_POST['password'] ?? '');
    if (strlen($pw) < 8 || strlen($pw) > 200) {
        $err = 'auth.err.short';
    } else {
        set_password((int)$user['id'], $pw);
        // The link was opened from the account's mailbox, so the email is confirmed.
        db()->prepare('UPDATE users SET email_verified = 1 WHERE id = ?')->execute([$user['id']]);
        login_user($user);
        redirect('/account.php');
    }
}
auth_card_top(t('auth.reset.title'), t('auth.reset.title'));
if (!$user): ?>
  <p class="formerr"><?= h(t('auth.reset.bad')) ?></p>
  <p><a class="btn" href="forgot.php"><?= h(t('auth.forgot.btn')) ?></a></p>
<?php else: ?>
  <?= auth_error($err) ?>
  <form method="post" action="reset.php" class="authform">
    <input type="hidden" name="u" value="<?= (int)$id ?>"><input type="hidden" name="k" value="<?= h($key) ?>">
    <label><?= h(t('auth.password_new')) ?><input type="password" name="password" required minlength="8" autocomplete="new-password" autofocus>
      <small><?= h(t('auth.password_hint')) ?></small></label>
    <button type="submit" class="btn"><?= h(t('auth.reset.btn')) ?></button>
  </form>
<?php endif;
auth_card_bottom();
