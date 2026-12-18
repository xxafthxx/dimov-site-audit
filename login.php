<?php
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/authpage.php';
ensure_schema();

$next = safe_next((string)($_REQUEST['next'] ?? ''));
$save = (string)($_REQUEST['save'] ?? '');
if (current_user()) {
    redirect($next);
}
$err = null;
$email = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = (string)($_POST['email'] ?? '');
    [$user, $err] = attempt_login($email, (string)($_POST['password'] ?? ''));
    if ($user) {
        login_user($user);
        if ($save !== '' && claim_audit((int)$user['id'], $save)) {
            redirect('/result.php?t=' . $save . '&saved=1');
        }
        redirect($next);
    }
}
$host = $save !== '' ? audit_host_for($save) : null;
auth_card_top(t('auth.login.title'), t('auth.login.h'), t('auth.login.p'));
?>
  <?= auth_error($err) ?>
  <?php if (str_starts_with((string)($_REQUEST['next'] ?? ''), '/gift.php')): ?><p class="formnote"><?= h(t('gift.signup_note')) ?></p><?php endif; ?>
  <?php if ($host): ?><p class="formnote"><?= h(t('auth.save_note', $host)) ?></p><?php endif; ?>
  <form method="post" action="login.php" class="authform">
    <input type="hidden" name="next" value="<?= h($_REQUEST['next'] ?? '') ?>"><input type="hidden" name="save" value="<?= h($save) ?>">
    <label><?= h(t('auth.email')) ?><input type="email" name="email" value="<?= h($email) ?>" required autocomplete="email" autofocus></label>
    <label><?= h(t('auth.password')) ?><input type="password" name="password" required autocomplete="current-password"></label>
    <button type="submit" class="btn"><?= h(t('auth.login.btn')) ?></button>
    <a class="small" href="forgot.php"><?= h(t('auth.forgot.link')) ?></a>
  </form>
<?php auth_card_bottom(h(t('auth.no_account')) . ' <a href="register.php' . ($save !== '' ? '?save=' . h($save) : '') . '">' . h(t('auth.register.link')) . '</a>');
