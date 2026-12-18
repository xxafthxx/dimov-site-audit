<?php
declare(strict_types=1);

/**
 * Creates a Stripe Checkout session with plain cURL (no SDK needed) and returns its URL.
 * $plan is 'preview', 'full' or 'upgrade' (see plan_price()).
 */
function stripe_checkout_url(array $audit, string $plan): string
{
    $host = (string)parse_url($audit['url'], PHP_URL_HOST);
    $fields = [
        'mode' => 'payment',
        'client_reference_id' => $audit['token'],
        'metadata[app]' => 'siteaudit',
        'metadata[plan]' => $plan,
        'success_url' => cfg('base_url') . '/result.php?t=' . $audit['token'] . '&paid=' . $plan,
        'cancel_url' => cfg('base_url') . '/result.php?t=' . $audit['token'] . '#unlock',
        'line_items[0][quantity]' => 1,
        'line_items[0][price_data][currency]' => cfg('currency'),
        'line_items[0][price_data][unit_amount]' => plan_price($plan),
        'line_items[0][price_data][product_data][name]' => t('stripe.' . $plan, $host),
        'locale' => lang() === 'bg' ? 'bg' : 'en',
    ];
    // Discount codes made in the Stripe dashboard (Products → Coupons → promotion code) can be entered at
    // checkout for single pages. Switch off with 'promo_codes' => false. Top-ups never take codes.
    if (cfg('promo_codes') !== false) {
        $fields['allow_promotion_codes'] = 'true';
    }
    if (!empty($audit['email'])) {
        $fields['customer_email'] = $audit['email'];
    }
    return stripe_create_session($fields);
}

/**
 * Checkout for a top-up of any amount (within topup_limits()). The webhook works out the credits
 * from the amount Stripe actually charged, so nothing in the session can be changed to get more.
 */
function stripe_topup_checkout_url(array $user, int $cents, string $back = ''): string
{
    $fields = [
        'mode' => 'payment',
        'client_reference_id' => 'u' . (int)$user['id'],
        'customer_email' => (string)$user['email'],
        'metadata[app]' => 'siteaudit',
        'metadata[plan]' => 'topup',
        'metadata[user_id]' => (string)(int)$user['id'],
        'success_url' => cfg('base_url') . ($back !== '' ? $back . (strpos($back, '?') === false ? '?' : '&') . 'topped=1' : '/account.php?bought=topup'),
        'cancel_url' => cfg('base_url') . '/credits.php',
        'line_items[0][quantity]' => 1,
        'line_items[0][price_data][currency]' => cfg('currency'),
        'line_items[0][price_data][unit_amount]' => $cents,
        'line_items[0][price_data][product_data][name]' => t('stripe.topup', credits_for_cents($cents)),
        'locale' => lang() === 'bg' ? 'bg' : 'en',
    ];
    return stripe_create_session($fields);
}

/** Creates a Checkout session with plain cURL and returns its URL. */
function stripe_create_session(array $fields): string
{
    $ch = curl_init('https://api.stripe.com/v1/checkout/sessions');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($fields),
        CURLOPT_USERPWD => cfg('stripe_secret') . ':',
        CURLOPT_TIMEOUT => 20,
    ]);
    $raw = curl_exec($ch);
    $data = $raw ? json_decode($raw, true) : null;
    if (empty($data['url'])) {
        throw new RuntimeException('Stripe error: ' . ($data['error']['message'] ?? 'no response'));
    }
    return $data['url'];
}

/** Verifies the Stripe-Signature header. Returns the decoded event, or null if invalid. */
function stripe_verify_event(string $body, string $sigHeader): ?array
{
    $t = null;
    $sigs = [];
    foreach (explode(',', $sigHeader) as $part) {
        $kv = explode('=', trim($part), 2);
        if (count($kv) !== 2) {
            continue;
        }
        if ($kv[0] === 't') {
            $t = $kv[1];
        } elseif ($kv[0] === 'v1') {
            $sigs[] = $kv[1];
        }
    }
    // A missing or placeholder secret would let anyone sign a fake payment: refuse everything instead.
    $secret = (string)cfg('stripe_webhook_secret');
    if ($t === null || !$sigs || abs(time() - (int)$t) > 300 || strlen($secret) < 20 || $secret === 'whsec_...') {
        return null;
    }
    $expected = hash_hmac('sha256', $t . '.' . $body, $secret);
    foreach ($sigs as $s) {
        if (hash_equals($expected, $s)) {
            return json_decode($body, true);
        }
    }
    return null;
}
