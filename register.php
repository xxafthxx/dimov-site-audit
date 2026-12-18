<?php
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/authpage.php';
ensure_schema();

$save = (string)($_REQUEST['save'] ?? '');
$next = safe_next((string)($_REQUEST['next'] ?? ''), '/account.php?welcome=1');
if (current_user()) {
    redirect($next);
}
$err = null;
$email = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = (string)($_POST['email'] ?? '');
    [$user, $err] = register_user($email, (string)($_POST['password'] ?? ''));
    if ($user) {
        login_user($user);
        if ($save !== '' && claim_audit((int)$user['id'], $save)) {
            redirect('/result.php?t=' . $save . '&saved=1');
        }
        redirect($next);
    }
}
$host = $save !== '' ? audit_host_for($save) : null;
$base = (string)cfg('base_url');
auth_card_top(t('auth.register.title'), t('auth.register.h'), t('auth.register.p'));
?>
  <?= auth_error($err) ?>
  <?php if (str_starts_with((string)($_REQUEST['next'] ?? ''), '/gift.php')): ?><p class="formnote"><?= h(t('gift.signup_note')) ?></p><?php endif; ?>
  <?php if ($host): ?><p class="formnote"><?= h(t('auth.save_note', $host)) ?></p><?php endif; ?>
  <form method="post" action="register.php" class="authform">
    <input type="hidden" name="save" value="<?= h($save) ?>"><input type="hidden" name="next" value="<?= h($_REQUEST['next'] ?? '') ?>">
    <label><?= h(t('auth.email')) ?><input type="email" name="email" value="<?= h($email) ?>" required autocomplete="email" autofocus></label>
    <label><?= h(t('auth.password')) ?><input type="password" name="password" required minlength="8" autocomplete="new-password">
      <small><?= h(t('auth.password_hint')) ?></small></label>
    <button type="submit" class="btn"><?= h(t('auth.register.btn')) ?></button>
    <p class="small muted"><?= t('auth.register.terms_html', h($base . '/terms.php'), h($base . '/privacy.php')) ?></p>
  </form>
<?php auth_card_bottom(h(t('auth.have_account')) . ' <a href="login.php' . ($save !== '' ? '?save=' . h($save) : (isset($_REQUEST['next']) ? '?next=' . h(rawurlencode((string)$_REQUEST['next'])) : '')) . '">' . h(t('auth.login.link')) . '</a>');
