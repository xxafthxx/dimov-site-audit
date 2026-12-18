<?php
// Sends the finished redesign as an HTML file (or ?file=tokens: its design tokens as CSS). Complete package only.
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/delivery.php';

$audit = audit_by_token((string)($_GET['t'] ?? ''));
if (!$audit || audit_plan($audit) !== 'full' || $audit['redesign_status'] !== 'done') {
    http_response_code(404);
    exit('Not found');
}
lang((string)($audit['lang'] ?? '') ?: null);
$p = parse_url($audit['url']);
$base = trim((string)preg_replace('/[^a-z0-9.-]+/i', '-', ($p['host'] ?? 'site') . rtrim((string)($p['path'] ?? ''), '/')), '-');
if (($_GET['file'] ?? '') === 'tokens') {
    // The design tokens (colours, fonts, spacing) as a stylesheet for developers.
    header('Content-Type: text/css; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $base . '-tokens.css"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    echo tokens_css($audit);
    exit;
}
$name = $base . '-redesign.html';
header('Content-Type: text/html; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $name . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex');
echo redesign_for_download($audit);
