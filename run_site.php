<?php
// Called by site.php in the background: one step of a whole-site scan (find the pages, then read and price them).
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/audit.php';
require __DIR__ . '/lib/redesign.php';
require __DIR__ . '/lib/site.php';

ignore_user_abort(true);
set_time_limit(90);
header('Content-Type: application/json');
header('Cache-Control: no-store');
ensure_schema();
$me = current_user();
$scan = $me ? site_scan((int)($_GET['id'] ?? 0), (int)$me['id']) : null;
if (!$scan) {
    http_response_code(404);
    exit('{"ok":false}');
}
// One step at a time per scan: take the lock, or say "busy" and let the page ask again.
// The lock is a lease: updated_at is set a minute ahead, and saving the step's results sets it back to now.
$lock = db()->prepare("UPDATE site_scans SET updated_at = ? WHERE id = ? AND status IN ('new','running') AND (updated_at IS NULL OR updated_at <= ?)");
$lock->execute([db_time(60), $scan['id'], db_time()]);
if ($lock->rowCount() > 0) {
    lang((string)($me['lang'] ?? '') ?: null);
    $scan = site_scan_step($scan);
}
$pages = json_decode((string)($scan['pages'] ?? ''), true) ?: [];
echo json_encode([
    'ok' => true,
    'status' => $scan['status'],
    'found' => count($pages),
    'checked' => count(array_filter($pages, fn($p) => $p['s'] !== 'todo')),
]);
