<?php
declare(strict_types=1);

/*
 * Customer accounts and admin access.
 *
 * Sign-in uses our own cookie holding a random token; only its SHA-256 hash is stored, in
 * user_sessions. Visitors who never sign in get no cookie at all. Admins are the accounts whose
 * email is listed in config.php under 'admin_emails'.
 */

const AUTH_COOKIE = 'sa_auth';
const AUTH_DAYS = 30;

/** "Y-m-d H:i:s" for now plus an offset in seconds, in PHP's time zone (the database uses the same one). */
function db_time(int $offset = 0): string
{
    return date('Y-m-d H:i:s', time() + $offset);
}

function cookie_path(): string
{
    $p = (string)(parse_url((string)cfg('base_url'), PHP_URL_PATH) ?: '/');
    return rtrim($p, '/') . '/';
}

function set_auth_cookie(string $value, int $expires): void
{
    setcookie(AUTH_COOKIE, $value, [
        'expires' => $expires,
        'path' => cookie_path(),
        'secure' => stripos((string)cfg('base_url'), 'https://') === 0,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/** The signed-in user, or null. Cached for the request. */
function current_user(): ?array
{
    static $user = false;
    if ($user !== false) {
        return $user;
    }
    $user = null;
    $raw = (string)($_COOKIE[AUTH_COOKIE] ?? '');
    if (!preg_match('/^[a-f0-9]{64}$/', $raw)) {
        return null;
    }
    ensure_schema();
    $st = db()->prepare('SELECT u.*, s.id AS session_id, s.last_seen FROM user_sessions s JOIN users u ON u.id = s.user_id
                         WHERE s.token_hash = ? AND s.expires_at > ? AND u.disabled = 0');
    $st->execute([hash('sha256', $raw), db_time()]);
    $row = $st->fetch();
    if (!$row) {
        return null;
    }
    // Sliding expiry, refreshed at most once an hour.
    if (strtotime((string)$row['last_seen']) < time() - 3600) {
        db()->prepare('UPDATE user_sessions SET last_seen = ?, expires_at = ? WHERE id = ?')
            ->execute([db_time(), db_time(AUTH_DAYS * 86400), $row['session_id']]);
        set_auth_cookie($raw, time() + AUTH_DAYS * 86400);
    }
    $user = $row;
    return $user;
}

function is_admin(?array $user = null): bool
{
    $user ??= current_user();
    if (!$user) {
        return false;
    }
    // Accounts can be registered without proving the email, so an admin email only counts once its
    // owner has opened a link sent to that mailbox (see require_admin() and reset.php).
    return is_admin_email((string)$user['email']) && !empty($user['email_verified']);
}

/** Is this one of the admin emails in config.php? */
function is_admin_email(string $email): bool
{
    $admins = array_map('strtolower', array_map('trim', (array)(cfg('admin_emails') ?? [])));
    return $email !== '' && in_array(strtolower(trim($email)), $admins, true);
}

/** Signs a user in on this browser. */
function login_user(array $user): void
{
    $raw = bin2hex(random_bytes(32));
    db()->prepare('INSERT INTO user_sessions (user_id, token_hash, created_at, last_seen, expires_at) VALUES (?, ?, ?, ?, ?)')
        ->execute([$user['id'], hash('sha256', $raw), db_time(), db_time(), db_time(AUTH_DAYS * 86400)]);
    db()->prepare('UPDATE users SET last_login = ? WHERE id = ?')->execute([db_time(), $user['id']]);
    set_auth_cookie($raw, time() + AUTH_DAYS * 86400);
    // Old expired sessions are cleared now and then.
    if (random_int(1, 20) === 1) {
        db()->prepare('DELETE FROM user_sessions WHERE expires_at < ?')->execute([db_time()]);
    }
}

function logout_user(): void
{
    $raw = (string)($_COOKIE[AUTH_COOKIE] ?? '');
    if ($raw !== '') {
        db()->prepare('DELETE FROM user_sessions WHERE token_hash = ?')->execute([hash('sha256', $raw)]);
    }
    set_auth_cookie('', time() - 3600);
}

/** Sends the visitor to the sign-in page unless signed in. */
function require_login(): array
{
    $u = current_user();
    if (!$u) {
        redirect('/login.php?next=' . rawurlencode((string)($_SERVER['REQUEST_URI'] ?? '')));
    }
    return $u;
}

/** Admin pages: a signed-in admin, or a plain 404 for everyone else. */
function require_admin(): array
{
    $u = current_user();
    if (!$u) {
        redirect('/login.php?next=' . rawurlencode((string)($_SERVER['REQUEST_URI'] ?? '')));
    }
    if (!is_admin($u)) {
        if (is_admin_email((string)$u['email']) && empty($u['email_verified'])) {
            // The right email, not yet proven: send a link to that mailbox (at most one every five minutes).
            send_reset((string)$u['email']);
            header('Cache-Control: no-store');
            exit('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Confirm your email</title>'
                . '<body style="font:17px/1.6 system-ui,sans-serif;max-width:560px;margin:15vh auto;padding:0 24px"><h1>Confirm your email first</h1>'
                . '<p>For safety, the admin panel opens only for an account whose email has been confirmed. We have emailed a link to '
                . h((string)$u['email']) . '. Open it and set your password (it can be the same one), then come back here.</p></body>');
        }
        http_response_code(404);
        exit('Not found');
    }
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    header('Referrer-Policy: no-referrer');
    return $u;
}

/** Form token tied to the sign-in cookie; protects signed-in actions from other sites. */
function csrf_token(): string
{
    return hash_hmac('sha256', 'csrf', (string)($_COOKIE[AUTH_COOKIE] ?? ''));
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

function csrf_ok(): bool
{
    return ($_COOKIE[AUTH_COOKIE] ?? '') !== '' && hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''));
}

/** Only allow redirects back into this site after sign-in. */
function safe_next(string $next, string $fallback = '/account.php'): string
{
    $base = (string)(parse_url((string)cfg('base_url'), PHP_URL_PATH) ?: '');
    if ($next !== '' && $next[0] === '/' && !str_starts_with($next, '//') && strpbrk($next, "\r\n\\") === false) {
        // REQUEST_URI includes the subfolder; strip it because redirect() adds base_url.
        return ($base !== '' && str_starts_with($next, $base . '/')) ? substr($next, strlen($base)) : $next;
    }
    return $fallback;
}

// ---- Sign-in protection -------------------------------------------------------

function client_ip(): string
{
    return (string)($_SERVER['REMOTE_ADDR'] ?? '');
}

/** True when this IP or this email has failed to sign in too often in the last 15 minutes. */
function login_blocked(string $email): bool
{
    $since = db_time(-900);
    $st = db()->prepare('SELECT COUNT(*) FROM login_fail WHERE at > ? AND ip = ?');
    $st->execute([$since, client_ip()]);
    if ((int)$st->fetchColumn() >= 20) {
        return true;
    }
    $st = db()->prepare('SELECT COUNT(*) FROM login_fail WHERE at > ? AND email = ?');
    $st->execute([$since, strtolower($email)]);
    return (int)$st->fetchColumn() >= 6;
}

function login_failed(string $email): void
{
    db()->prepare('INSERT INTO login_fail (ip, email, at) VALUES (?, ?, ?)')->execute([client_ip(), strtolower($email), db_time()]);
    if (random_int(1, 20) === 1) {
        db()->prepare('DELETE FROM login_fail WHERE at < ?')->execute([db_time(-86400)]);
    }
}

/** Checks email and password. Returns the user or an error key. */
function attempt_login(string $email, string $password): array
{
    $email = strtolower(trim($email));
    if (login_blocked($email)) {
        return [null, 'auth.err.blocked'];
    }
    $st = db()->prepare('SELECT * FROM users WHERE email = ?');
    $st->execute([$email]);
    $u = $st->fetch();
    // Always run a hash check, so response time does not reveal whether the email exists.
    static $dummy = null;
    $dummy ??= password_hash('not-a-real-password', PASSWORD_DEFAULT);
    $ok = password_verify($password, $u ? (string)$u['pass_hash'] : $dummy);
    if (!$u || !$ok) {
        login_failed($email);
        return [null, 'auth.err.wrong'];
    }
    if ($u['disabled']) {
        return [null, 'auth.err.disabled'];
    }
    if (password_needs_rehash((string)$u['pass_hash'], PASSWORD_DEFAULT)) {
        db()->prepare('UPDATE users SET pass_hash = ? WHERE id = ?')->execute([password_hash($password, PASSWORD_DEFAULT), $u['id']]);
    }
    return [$u, null];
}

/** Creates an account. Returns the user or an error key. */
function register_user(string $email, string $password): array
{
    $email = strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
        return [null, 'auth.err.email'];
    }
    if (strlen($password) < 8 || strlen($password) > 200) {
        return [null, 'auth.err.short'];
    }
    $st = db()->prepare('SELECT COUNT(*) FROM users WHERE reg_ip = ? AND created_at > ?');
    $st->execute([client_ip(), db_time(-3600)]);
    if ((int)$st->fetchColumn() >= 5) {
        return [null, 'auth.err.blocked'];
    }
    $st = db()->prepare('SELECT id FROM users WHERE email = ?');
    $st->execute([$email]);
    if ($st->fetch()) {
        return [null, 'auth.err.exists'];
    }
    db()->prepare('INSERT INTO users (email, pass_hash, lang, reg_ip, created_at) VALUES (?, ?, ?, ?, ?)')
        ->execute([$email, password_hash($password, PASSWORD_DEFAULT), lang(), client_ip(), db_time()]);
    $st = db()->prepare('SELECT * FROM users WHERE email = ?');
    $st->execute([$email]);
    return [$st->fetch(), null];
}

/** Links an unclaimed audit to a user. Having the report link is the proof of ownership. */
function claim_audit(int $userId, string $token): bool
{
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
        return false;
    }
    $st = db()->prepare('UPDATE audits SET user_id = ? WHERE token = ? AND user_id IS NULL');
    $st->execute([$userId, $token]);
    return $st->rowCount() > 0;
}

// ---- Email --------------------------------------------------------------------------

function send_mail(string $to, string $subject, string $body): bool
{
    $headers = 'From: ' . cfg('site_name') . ' <' . cfg('mail_from') . ">\r\n"
        . 'Reply-To: ' . (cfg('upsell_email') ?: cfg('mail_from')) . "\r\n"
        . "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit";
    return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers);
}

/** Emails a password-reset link, at most one every five minutes per account. Never says whether the email exists. */
function send_reset(string $email): void
{
    $st = db()->prepare('SELECT * FROM users WHERE email = ? AND disabled = 0');
    $st->execute([strtolower(trim($email))]);
    $u = $st->fetch();
    if (!$u) {
        return;
    }
    if (!empty($u['reset_expires']) && strtotime((string)$u['reset_expires']) > time() + 3300) {
        return;
    }
    $key = bin2hex(random_bytes(24));
    db()->prepare('UPDATE users SET reset_hash = ?, reset_expires = ? WHERE id = ?')->execute([hash('sha256', $key), db_time(3600), $u['id']]);
    $link = cfg('base_url') . '/reset.php?u=' . $u['id'] . '&k=' . $key;
    send_mail((string)$u['email'], t('auth.reset.mail_subject'), t('auth.reset.mail_body', $link));
}

/** The user a reset link belongs to, if the link is valid and not expired. */
function reset_user(int $id, string $key): ?array
{
    $st = db()->prepare('SELECT * FROM users WHERE id = ? AND disabled = 0');
    $st->execute([$id]);
    $u = $st->fetch();
    if (!$u || empty($u['reset_hash']) || strtotime((string)$u['reset_expires']) < time()
        || !hash_equals((string)$u['reset_hash'], hash('sha256', $key))) {
        return null;
    }
    return $u;
}

function set_password(int $userId, string $password): void
{
    db()->prepare('UPDATE users SET pass_hash = ?, reset_hash = NULL, reset_expires = NULL WHERE id = ?')
        ->execute([password_hash($password, PASSWORD_DEFAULT), $userId]);
    // Changing the password signs out every other browser.
    db()->prepare('DELETE FROM user_sessions WHERE user_id = ?')->execute([$userId]);
}

/** Deletes an account; its reports stay reachable by their links but are no longer tied to anyone. */
function delete_user(int $userId): void
{
    db()->prepare('UPDATE audits SET user_id = NULL WHERE user_id = ?')->execute([$userId]);
    db()->prepare('DELETE FROM site_scans WHERE user_id = ? AND status NOT IN (\'ordered\', \'finished\')')->execute([$userId]);
    db()->prepare('DELETE FROM user_sessions WHERE user_id = ?')->execute([$userId]);
    db()->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
}

// ---- Credits given from the admin panel ------------------------------------------------------

/**
 * Gives credits to an email address. An existing account gets them at once; otherwise a gift is kept
 * and a claim link is emailed. The link only works for someone signed in with that same email, so a
 * stranger who registers the address first cannot take the credits without the link.
 * Returns ['added'|'gift', user id or gift id, whether the email was sent].
 */
function give_credits_to_email(string $email, int $credits, string $mailLang, bool $notify = true): array
{
    $email = strtolower(trim($email));
    $st = db()->prepare('SELECT * FROM users WHERE email = ?');
    $st->execute([$email]);
    $u = $st->fetch();
    $prev = lang();
    if ($u) {
        add_credits((int)$u['id'], $credits, 'admin');
        $sent = false;
        if ($notify) {
            lang((string)($u['lang'] ?: $mailLang));
            $sent = send_mail($email, t('gift.added_subject'), t('gift.added_body', $credits, credits_money($credits), cfg('base_url') . '/account.php'));
            lang($prev);
        }
        return ['added', (int)$u['id'], $sent];
    }
    $key = bin2hex(random_bytes(24));
    db()->prepare('INSERT INTO credit_gifts (email, credits, token_hash, created_at) VALUES (?, ?, ?, ?)')
        ->execute([$email, $credits, hash('sha256', $key), db_time()]);
    $id = (int)db()->lastInsertId();
    lang($mailLang);
    $sent = send_mail($email, t('gift.mail_subject'), t('gift.mail_body', $credits, credits_money($credits), cfg('base_url') . '/gift.php?k=' . $key . '&lang=' . $mailLang, $email));
    lang($prev);
    return ['gift', $id, $sent];
}

/** Claims a gift for the signed-in user. Returns [credits, null] or [0, error key]. */
function claim_gift(array $user, string $key): array
{
    if (!preg_match('/^[a-f0-9]{48}$/', $key)) {
        return [0, 'gift.err.bad'];
    }
    $st = db()->prepare('SELECT * FROM credit_gifts WHERE token_hash = ?');
    $st->execute([hash('sha256', $key)]);
    $g = $st->fetch();
    if (!$g || $g['cancelled_at']) {
        return [0, 'gift.err.bad'];
    }
    if ($g['claimed_at']) {
        return [0, (int)$g['claimed_by'] === (int)$user['id'] ? 'gift.err.done' : 'gift.err.bad'];
    }
    if (strtolower((string)$user['email']) !== strtolower((string)$g['email'])) {
        return [0, 'gift.err.email'];
    }
    // The UPDATE claims the gift, so two requests arriving together cannot both add the credits.
    $up = db()->prepare('UPDATE credit_gifts SET claimed_at = ?, claimed_by = ? WHERE id = ? AND claimed_at IS NULL AND cancelled_at IS NULL');
    $up->execute([db_time(), $user['id'], $g['id']]);
    if ($up->rowCount() !== 1) {
        return [0, 'gift.err.done'];
    }
    add_credits((int)$user['id'], (int)$g['credits'], 'gift');
    return [(int)$g['credits'], null];
}
