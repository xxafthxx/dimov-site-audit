<?php
declare(strict_types=1);

/** The seller's details from config.php, as a block for the legal pages. */
function business_block(): string
{
    $b = (array)(cfg('business') ?? []);
    $rows = [
        t('legal.seller') => $b['name'] ?? '',
        t('legal.company_id') => $b['company_id'] ?? '',
        t('legal.vat') => $b['vat'] ?? '',
        t('legal.address') => $b['address'] ?? '',
        t('legal.contact') => $b['email'] ?? '',
    ];
    $out = '<ul class="plain" style="margin-bottom:1em">';
    foreach ($rows as $label => $value) {
        if (trim((string)$value) !== '') {
            $out .= '<li><b>' . h($label) . ':</b> ' . h($value) . '</li>';
        }
    }
    return $out . '</ul>';
}

/** True while any required business detail is missing. */
function business_incomplete(): bool
{
    $b = (array)(cfg('business') ?? []);
    foreach (['name', 'company_id', 'address', 'email'] as $k) {
        if (trim((string)($b[$k] ?? '')) === '') {
            return true;
        }
    }
    return false;
}

/** Contact email for customers: the business email, falling back to the support address. */
function business_email(): string
{
    $b = (array)(cfg('business') ?? []);
    return (string)(($b['email'] ?? '') ?: cfg('upsell_email'));
}

/** Prints a legal page: title, draft warning, seller block, then sections of [heading, paragraphs]. */
function legal_page(string $titleKey, array $sections, string $updated): void
{
    $script = '/' . basename((string)($_SERVER['SCRIPT_NAME'] ?? 'terms.php'));
    seo_alternates_for($script);
    $descKey = $script === '/privacy.php' ? 'seo.privacy.desc' : 'seo.terms.desc';
    page_top(t($titleKey), false, seo_head(['title' => t($titleKey), 'desc' => t($descKey), 'canonical' => seo_url($script)]));
    echo '<section class="text"><h1>' . h(t($titleKey)) . '</h1>';
    echo '<p class="muted">' . h(t('legal.updated', $updated)) . '</p>';
    if (business_incomplete()) {
        echo '<div class="draft">' . h(t('legal.draft')) . '</div>';
    }
    // The brand is Dimov Site Audit; the law needs the company behind it named plainly.
    $legalName = trim((string)(((array)(cfg('business') ?? []))['name'] ?? ''));
    if ($legalName !== '') {
        echo '<p>' . h(t('legal.operated', (string)cfg('site_name'), $legalName)) . '</p>';
    }
    echo business_block();
    foreach ($sections as [$heading, $paras]) {
        echo '<h2>' . h($heading) . '</h2>';
        foreach ((array)$paras as $p) {
            echo '<p>' . $p . '</p>';
        }
    }
    echo '</section>';
    page_bottom();
}
