<?php
// A small "Design score 82/100" badge for sites that score 75 or more, to place in their footer.
require __DIR__ . '/lib/bootstrap.php';
ensure_schema();

$a = audit_by_share((string)($_GET['c'] ?? ''));
$ds = $a ? design_score($a) : null;
if ($ds === null || $ds < 75) {
    http_response_code(404);
    exit;
}
lang((string)($a['lang'] ?? '') ?: null);
$esc = fn(string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
$label = $esc(t('badge.label'));
$site = $esc((string)cfg('site_name'));
header('Content-Type: image/svg+xml; charset=utf-8');
header('Cache-Control: public, max-age=86400');
header('X-Content-Type-Options: nosniff');
echo <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" width="220" height="56" viewBox="0 0 220 56" role="img" aria-label="{$label} {$ds}/100">
  <rect width="220" height="56" rx="12" fill="#15171c"/>
  <circle cx="28" cy="28" r="15" fill="none" stroke="#2c3039" stroke-width="5"/>
  <circle cx="28" cy="28" r="15" fill="none" stroke="#1a8f5b" stroke-width="5" stroke-linecap="round"
    stroke-dasharray="{$ds} 100" pathLength="100" transform="rotate(-90 28 28)"/>
  <text x="28" y="32.5" text-anchor="middle" font-family="Manrope, Arial, sans-serif" font-size="12" font-weight="800" fill="#fff">{$ds}</text>
  <text x="54" y="25" font-family="Manrope, Arial, sans-serif" font-size="13" font-weight="700" fill="#fff">{$label} {$ds}/100</text>
  <text x="54" y="42" font-family="Manrope, Arial, sans-serif" font-size="11" fill="#9ea3ae">{$site}</text>
</svg>
SVG;
