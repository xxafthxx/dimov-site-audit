<?php
// Copy this file to config.php and fill in the values. Never commit config.php.
return [
    'base_url' => 'https://example.com/siteaudit',   // no trailing slash; add /subfolder if not at the root
    'site_name' => 'Dimov Site Audit',
    'default_lang' => 'en',                          // 'en' or 'bg'

    'db' => [
        'host' => 'localhost',
        'name' => 'siteaudit',
        'user' => 'siteaudit',
        'pass' => 'CHANGE_ME',
    ],

    // Google PageSpeed Insights API key (free). Works without one, but heavily rate-limited.
    'psi_key' => '',

    // Stripe: start with test keys (sk_test_...), switch to live keys when ready.
    'stripe_secret' => 'CHANGE_ME',
    'stripe_webhook_secret' => 'CHANGE_ME',
    'price_preview_cents' => 300,
    'price_full_cents' => 800,
    'currency' => 'eur',
    'promo_codes' => true,
    'stripe_fee_pct' => 1.5,
    'stripe_fee_fixed_cents' => 25,

    // AI model used for the redesign (Anthropic Messages API).
    'ai_key' => 'CHANGE_ME',
    'ai_model' => 'claude-sonnet-5-5',
    'ai_model_review' => '',     // optional, defaults to ai_model
    'ai_model_build' => '',      // optional, defaults to ai_model
    'ai_max_tokens' => 12000,
    'ai_build_tokens' => 32000,
    'design_review' => true,
    // US dollars per million tokens [input, output], per model; check against the Claude Console.
    'ai_prices' => [
        'default' => [3.0, 15.0],
    ],
    'usd_to_eur' => 0.92,

    // Secret used to sign render links; any long random string.
    'render_secret' => 'CHANGE_ME',

    'mail_from' => 'noreply@example.com',
    'upsell_text' => '',
    'upsell_email' => 'you@example.com',
    'upsell_price' => '',

    'scans_per_ip_per_hour' => 10,
    'scans_per_day' => 300,
    'site_scans_per_day' => 20,
    'max_parallel_scans' => 5,
    'max_parallel' => 3,
    'site_max_pages' => 50,
    'retention_days' => 30,
    'free_retries' => 1,

    // Optional image / screenshot providers.
    'unsplash_key' => '',
    'pexels_key' => '',
    'microlink_key' => '',
    'screenshotone_key' => '',
    'hd_screenshots' => true,

    // Accounts allowed into admin.php (register on the site with this email first).
    'admin_emails' => ['you@example.com'],

    // Seller details shown on terms.php / privacy.php.
    'business' => [
        'name' => 'Example Ltd',
        'company_id' => '00000000',
        'vat' => '',
        'address' => '1 Example Street, Example City',
        'email' => 'support@example.com',
    ],

    // Public profiles for structured data (Organization sameAs).
    'same_as' => [],

    // Credits.
    'credit_price_cents' => 10,
    'credit_markup' => 5,
    'credit_min_page' => 60,
    'credit_legacy_rate' => 30,
    'topup_min_cents' => 1200,
    'topup_max_cents' => 50000,
    'topup_presets' => [1200, 2400, 4800, 9600],

    // Search engines.
    'indexnow' => true,
    'google_site_verification' => '',
    'bing_site_verification' => '',
];
