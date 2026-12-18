<?php
declare(strict_types=1);

/** Languages the site is available in: code => name shown in the switcher. */
function available_langs(): array
{
    return ['en' => 'English', 'bg' => 'Български'];
}

/** Works out the visitor's language: ?lang= choice (remembered in a cookie), then the cookie, then the browser, then the default. */
function detect_lang(): string
{
    $langs = available_langs();
    $q = $_GET['lang'] ?? null;
    if (is_string($q) && isset($langs[$q])) {
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            setcookie('lang', $q, ['expires' => time() + 31536000, 'path' => '/', 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
        }
        return $q;
    }
    $c = $_COOKIE['lang'] ?? null;
    if (is_string($c) && isset($langs[$c])) {
        return $c;
    }
    // Bulgarian anywhere in the browser's language list, not only first: many people in Bulgaria use an
    // English browser or phone with Bulgarian as a second language ("en-US,en;q=0.9,bg;q=0.8").
    if (preg_match('/(^|,)\s*bg\b/i', (string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''))) {
        return 'bg';
    }
    $d = (string)cfg('default_lang');
    return isset($langs[$d]) ? $d : 'en';
}

/** Current language. Pass a code to force it (reports and emails use the language the audit was made in). */
function lang(?string $set = null): string
{
    static $current = null;
    if ($set !== null && isset(available_langs()[$set])) {
        $current = $set;
    }
    if ($current === null) {
        $current = detect_lang();
    }
    return $current;
}

/** Translated text for a key, with optional sprintf arguments. Falls back to English, then to the key. */
function t(string $key, ...$args): string
{
    static $cache = [];
    $l = lang();
    $cache[$l] ??= require __DIR__ . '/../lang/' . $l . '.php';
    $text = $cache[$l][$key] ?? null;
    if ($text === null) {
        $cache['en'] ??= require __DIR__ . '/../lang/en.php';
        $text = $cache['en'][$key] ?? $key;
    }
    return $args ? vsprintf($text, $args) : $text;
}

/** English name of the current language, for instructions to the AI model. */
function lang_name(): string
{
    return ['en' => 'English', 'bg' => 'Bulgarian'][lang()] ?? 'English';
}
