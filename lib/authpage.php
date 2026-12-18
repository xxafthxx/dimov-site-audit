<?php
declare(strict_types=1);

/** Opens the centred card used by the sign-in, register and password pages. */
function auth_card_top(string $title, string $heading, string $intro = ''): void
{
    page_top($title);
    echo '<section class="authcard"><h1>' . h($heading) . '</h1>' . ($intro !== '' ? '<p class="muted">' . h($intro) . '</p>' : '');
}

function auth_card_bottom(string $footHtml = ''): void
{
    echo ($footHtml !== '' ? '<div class="authfoot">' . $footHtml . '</div>' : '') . '</section>';
    page_bottom();
}

function auth_error(?string $key): string
{
    return $key ? '<p class="formerr" role="alert">' . h(t($key)) . '</p>' : '';
}

function auth_ok(string $text): string
{
    return '<p class="formok" role="status">' . h($text) . '</p>';
}

/** The host name of an audit, for "this report will be saved" notes. */
function audit_host_for(string $token): ?string
{
    $a = audit_by_token($token);
    return $a ? (string)parse_url($a['url'], PHP_URL_HOST) : null;
}

/** Where customers write about their data: the business email, or the support address. */
function business_contact_email(): string
{
    $b = (array)(cfg('business') ?? []);
    return (string)(($b['email'] ?? '') ?: cfg('upsell_email'));
}
