<?php
/**
 * WolfTV Panel — bootstrap.
 * Loads config, starts the session, wires the include files.
 * Every entry point begins with: require __DIR__ . '/inc/bootstrap.php';
 */
declare(strict_types=1);

define('WOLFTV_ROOT', dirname(__DIR__));
define('WOLFTV_PANEL_VERSION', '1.13.0');

// ---- config ------------------------------------------------------------
$__cfgFile = WOLFTV_ROOT . '/config.php';
if (!is_file($__cfgFile)) {
    // No config yet → send the user to the installer (unless we ARE it).
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, 'WolfTV Panel is not installed yet (no config.php) - open it in a browser to run the installer.' . PHP_EOL);
        exit(1);
    }
    header('Location: install/');
    exit;
} else {
    $GLOBALS['__CFG'] = require $__cfgFile;
}

/**
 * Read a config section or dotted key: cfg('db'), cfg('agent.token').
 *
 * Values stored in the database (settings table, `cfg:` prefix) win over
 * config.php, which is what makes them editable in the panel. The `db` and
 * `security` sections are deliberately file-only: the database credentials
 * are needed before the database exists, and locking yourself out of your
 * own session by editing cookie flags in a web form is a bad afternoon.
 */
function cfg(string $key, $default = null)
{
    if (strpos($key, 'db') !== 0 && strpos($key, 'security') !== 0) {
        $ov = cfg_overrides();
        if (array_key_exists($key, $ov)) {
            $v = $ov[$key];
            // a number unless config.php holds a string there: an all-digit token
            // or channel name must stay a string (leading zeros, > PHP_INT_MAX)
            if (is_string($v) && ctype_digit($v) && strlen($v) < 19 && !is_string(cfg_file($key))) {
                return (int) $v;
            }
            return $v;
        }
    }
    return cfg_file($key, $default);
}

/** A value from config.php only (no database override). */
function cfg_file(string $key, $default = null)
{
    $parts = explode('.', $key);
    $ref = $GLOBALS['__CFG'];
    foreach ($parts as $p) {
        if (is_array($ref) && array_key_exists($p, $ref)) {
            $ref = $ref[$p];
        } else {
            return $default;
        }
    }
    return $ref;
}

/** Config overrides held in the database, keyed without the `cfg:` prefix. */
function cfg_overrides(bool $reload = false): array
{
    static $loaded = null;
    if ($loaded !== null && !$reload) {
        return $loaded;
    }
    $loaded = [];   // assigned first: an inner cfg() call during the query
                    // (e.g. from the DB connect) sees this and stops here
    if (!function_exists('q') || empty($GLOBALS['__CFG']['db'])) {
        return $loaded;
    }
    try {
        foreach (q('SELECT k, v FROM settings WHERE k LIKE ?', ['cfg:%'])->fetchAll() as $r) {
            $loaded[substr($r['k'], 4)] = $r['v'];
        }
    } catch (Throwable $e) {
        // No database yet (installer / migration) -- fall back to the file.
    }
    return $loaded;
}

/** Store a config override; null removes it and restores the config.php value. */
function cfg_set(string $key, $value): void
{
    if ($value === null) {
        q('DELETE FROM settings WHERE k = ?', ['cfg:' . $key]);
    } else {
        q('INSERT INTO settings (k, v) VALUES (?, ?)
           ON DUPLICATE KEY UPDATE v = VALUES(v)', ['cfg:' . $key, (string) $value]);
    }
    cfg_overrides(true);
}

/** True if this key currently comes from the database rather than config.php. */
function cfg_is_override(string $key): bool
{
    return array_key_exists($key, cfg_overrides());
}

/** True if this request came in over HTTPS (directly or via a proxy). */
function is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    return strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

// ---- includes ----------------------------------------------------------
require __DIR__ . '/db.php';
require __DIR__ . '/helpers.php';
require __DIR__ . '/cameras.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/agent.php';
require __DIR__ . '/servers.php';
require __DIR__ . '/layout.php';
require __DIR__ . '/update.php';
require __DIR__ . '/chat.php';
require __DIR__ . '/stats.php';
require __DIR__ . '/backup.php';

// ---- time zone + schema migrations --------------------------------------
if (!empty($GLOBALS['__CFG']['db'])) {
    // Event times are entered and shown in the panel's time zone (Settings);
    // MySQL's NOW()/CURRENT_TIMESTAMP is put on the same offset so stored and
    // compared times agree.
    $tz = (string) cfg('panel.timezone', '');
    if ($tz !== '' && in_array($tz, timezone_identifiers_list(), true)) {
        date_default_timezone_set($tz);
    }
    try {
        db()->exec("SET time_zone = '" . date('P') . "'");
    } catch (Throwable $e) {
    }
    db_migrate();
}

// ---- session (web only) ------------------------------------------------
if (PHP_SAPI !== 'cli') {
    session_name('wolftv_sess');
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        // forced on when the request itself is HTTPS
        'secure'   => (bool) cfg('security.secure_cookies', false) || is_https(),
    ]);
    session_start();
}
