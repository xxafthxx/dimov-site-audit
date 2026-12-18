<?php
// Serves a screenshot of the redesign (the picture shown to Redesign-tier buyers).
require __DIR__ . '/lib/bootstrap.php';

$audit = audit_by_token((string)($_GET['t'] ?? ''));
$view = ($_GET['v'] ?? '') === 'mobile' ? 'shot_mobile' : 'shot_desktop';
if (!$audit || !$audit['paid'] || empty($audit[$view])) {
    http_response_code(404);
    exit('Not found');
}
header('Content-Type: image/jpeg');
header('Cache-Control: private, max-age=86400');
header('X-Robots-Tag: noindex');
header('X-Content-Type-Options: nosniff');
echo $audit[$view];
