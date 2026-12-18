<?php
// Top up any amount of credits. A redesign costs credits by the size of the page, shown before
// anything is spent; whole sites are priced page by page on site.php.
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/stripe.php';
ensure_schema();
$me = current_user();
[$min, $max] = topup_limits();
// Where to come back to after paying: only our own site.php or result.php pages.
$back = (string)($_REQUEST['back'] ?? '');
if (!preg_match('~^/(site\.php\?id=\d+|result\.php\?t=[a-f0-9]{32})$~', $back)) {
    $back = '';
}
$need = max(0, (int)($_GET['need'] ?? 0));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$me) {
        redirect('/login.php?next=' . rawurlencode('/credits.php'));
    }
    $amount = trim(str_replace([',', ' ', '€'], ['.', '', ''], (string)($_POST['amount'] ?? '')));
    $cents = is_numeric($amount) ? (int)round((float)$amount * 100) : 0;
    if (!csrf_ok() || empty($_POST['agree'])) {
        redirect('/credits.php?e=agree' . ($back !== '' ? '&back=' . rawurlencode($back) : ''));
    }
    if ($cents < $min || $cents > $max) {
        redirect('/credits.php?e=amount' . ($back !== '' ? '&back=' . rawurlencode($back) : ''));
    }
    try {
        header('Location: ' . stripe_topup_checkout_url($me, $cents, $back), true, 303);
        exit;
    } catch (Throwable $e) {
        error_log($e->getMessage());
        page_top(t('pay.unavailable.h'));
        echo '<section class="wait"><h1>' . h(t('pay.unavailable.h')) . '</h1><p>' . h(t('pay.unavailable.p')) . '</p></section>';
        page_bottom();
        exit;
    }
}

$balance = $me ? user_credits((int)$me['id']) : 0;
// A typical page, to show what an amount buys.
$typical = estimate_credits(['chars' => 5000, 'imgs' => 12, 'nav' => 7, 'cyr' => false]);
$presets = topup_presets();
// Suggest enough for what the visitor came to buy, rounded up to a whole euro.
$suggest = $need > $balance ? max($min, (int)ceil(($need - $balance) * credit_price_cents() / 100) * 100) : 0;
$default = $suggest ?: ($presets[1] ?? $presets[0]);
$next = '/credits.php' . ($back !== '' ? '?back=' . rawurlencode($back) : '');
page_top(t('cr.title'), true);
?>
<section class="packshead">
  <div class="wrap">
    <span class="eyebrow"><?= h(t('cr.eyebrow')) ?></span>
    <h1><?= h(t('cr.h1')) ?></h1>
    <p class="lead"><?= h(t('cr.lead', credits_money(1), $typical, credits_money($typical))) ?></p>
    <?php if ($me): ?>
      <p class="balance"><?= h(t('cr.balance', $balance, credits_money($balance))) ?></p>
    <?php endif; ?>
  </div>
</section>

<section class="section">
  <div class="wrap topupwrap">
    <?php if (($_GET['e'] ?? '') === 'agree'): ?><p class="error"><?= h(t('packs.err_agree')) ?></p><?php endif; ?>
    <?php if (($_GET['e'] ?? '') === 'amount'): ?><p class="error"><?= h(t('cr.err_amount', money($min), money($max))) ?></p><?php endif; ?>
    <?php if ($suggest): ?><p class="formnote"><?= h(t('cr.need', $need, $balance)) ?></p><?php endif; ?>

    <form class="topup" method="post" action="credits.php" data-cpc="<?= credit_price_cents() ?>" data-typ="<?= $typical ?>">
      <?php if ($me): ?><?= csrf_field() ?><?php endif; ?>
      <input type="hidden" name="back" value="<?= h($back) ?>">
      <h2><?= h(t('cr.amount')) ?></h2>
      <div class="presets">
        <?php foreach ($presets as $c): ?>
          <button type="button" class="preset" data-v="<?= h(number_format($c / 100, 2, '.', '')) ?>"><?= h(money($c)) ?></button>
        <?php endforeach; ?>
      </div>
      <label class="amountbox"><span><?= h(t('cr.custom')) ?></span>
        <span class="cur"><input type="text" inputmode="decimal" name="amount" id="amount" value="<?= h(number_format($default / 100, 2, '.', '')) ?>"
          pattern="[0-9]+([.,][0-9]{1,2})?" required></span>
        <small><?= h(t('cr.limits', money($min), money($max))) ?></small></label>
      <p class="yield" id="yield"></p>
      <?php if ($me): ?>
        <label class="consent"><input type="checkbox" name="agree" value="1" required>
          <span><?= t('packs.consent_html', h(cfg('base_url') . '/terms.php')) ?></span></label>
        <button type="submit" class="btn big"><?= h(t('cr.btn')) ?> &rarr;</button>
      <?php else: ?>
        <a class="btn big" href="register.php?next=<?= h(rawurlencode($next)) ?>"><?= h(t('packs.signup')) ?></a>
        <small class="muted"><?= t('packs.have_html', h('login.php?next=' . rawurlencode($next))) ?></small>
      <?php endif; ?>
    </form>

    <div class="packhow">
      <h2><?= h(t('cr.how.h')) ?></h2>
      <ol>
        <li><?= h(t('cr.how1')) ?></li>
        <li><?= h(t('cr.how2')) ?></li>
        <li><?= h(t('cr.how3')) ?></li>
        <li><?= h(t('cr.how4')) ?></li>
      </ol>
      <p><a class="btn ghost" href="site.php"><?= h(t('cr.site_btn')) ?> &rarr;</a></p>
      <p class="muted"><?= h(t('packs.agency', (string)cfg('upsell_email'))) ?></p>
    </div>
  </div>
</section>
<script>
(() => {
  const f = document.querySelector('.topup'), a = document.getElementById('amount'), y = document.getElementById('yield');
  const cpc = +f.dataset.cpc, typ = +f.dataset.typ, tpl = <?= json_encode(t('cr.yield'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
  const show = () => {
    const c = Math.floor(Math.round(parseFloat(a.value.replace(',', '.')) * 100 || 0) / cpc);
    y.textContent = tpl.replace('%1$s', c).replace('%2$s', Math.floor(c / typ));
    f.querySelectorAll('.preset').forEach(b => b.classList.toggle('on', parseFloat(b.dataset.v) === parseFloat(a.value.replace(',', '.'))));
  };
  f.querySelectorAll('.preset').forEach(b => b.addEventListener('click', () => { a.value = b.dataset.v; show(); }));
  a.addEventListener('input', show); show();
})();
</script>
<?php page_bottom();
