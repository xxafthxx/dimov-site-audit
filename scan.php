<?php
require __DIR__ . '/lib/bootstrap.php';
ensure_schema();

// Back to the form with the reason, keeping where the visitor came from (the form's hidden fields carry it here).
$back = fn(string $why): string => '/?e=' . $why . (via_token() !== '' ? '&' . VIA_PARAM . '=' . rawurlencode(via_token()) : '');

$url = trim((string)($_POST['url'] ?? ''));
if ($url !== '' && !preg_match('~^https?://~i', $url)) {
    $url = 'https://' . $url;
}
if (empty($_POST['own'])) {
    redirect($back('own'));
}
if ($url === '' || strlen($url) > 500 || safe_host_ip($url) === null) {
    redirect($back('url'));
}

$ip = $_SERVER['REMOTE_ADDR'] ?? '';
$st = db()->prepare('SELECT COUNT(*) FROM audits WHERE ip = ? AND created_at > (NOW() - INTERVAL 1 HOUR)');
$st->execute([$ip]);
if ((int)$st->fetchColumn() >= (int)cfg('scans_per_ip_per_hour')) {
    redirect($back('rate'));
}

// Overall cap per day, whatever the visitor: each scan costs AI usage, so this bounds the worst case.
$daily = (int)(cfg('scans_per_day') ?: 300);
if ((int)db()->query('SELECT COUNT(*) FROM audits WHERE created_at > (NOW() - INTERVAL 1 DAY)')->fetchColumn() >= $daily) {
    redirect($back('busy'));
}

$token = bin2hex(random_bytes(16));
$me = current_user();
$tags = visit_tags();
db()->prepare('INSERT INTO audits (token, url, ip, lang, user_id, source, campaign, content) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute([$token, $url, $ip, lang(), $me ? (int)$me['id'] : null, $tags['source'],
        $tags['campaign'] !== '' ? $tags['campaign'] : null, $tags['content'] !== '' ? $tags['content'] : null]);
redirect('/result.php?t=' . $token);
