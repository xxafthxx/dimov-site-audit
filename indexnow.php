<?php
// Serves the IndexNow key file ({key}.txt, see .htaccess), so search engines can confirm the site sent the notice.
require __DIR__ . '/lib/bootstrap.php';
ensure_schema();
$k = (string)($_GET['k'] ?? '');
if (!hash_equals(indexnow_key(), $k)) {
    http_response_code(404);
    exit;
}
header('Content-Type: text/plain; charset=utf-8');
header('X-Robots-Tag: noindex');
echo $k;
