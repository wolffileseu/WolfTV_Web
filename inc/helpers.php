<?php
/** WolfTV Panel — small helpers. */
declare(strict_types=1);

/** HTML-escape. */
function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/** Send a JSON response and exit. */
function json_out($data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** Redirect (same site) and exit. */
function redirect(string $to): void
{
    header('Location: ' . $to);
    exit;
}

/* ---- CSRF ---- */

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

function csrf_valid(?string $token): bool
{
    return $token !== null && $token !== '' && hash_equals($_SESSION['csrf'] ?? '', $token);
}

function csrf_check(): void
{
    if (!csrf_valid(isset($_POST['csrf']) ? (string)$_POST['csrf'] : null)) {
        http_response_code(403);
        exit('CSRF token mismatch — reload the page and try again.');
    }
}

/* ---- flash messages (one-shot, shown on the next page) ---- */

/** Queue a message for the next rendered page. $type: ok | warn | error */
function flash(string $type, string $message): void
{
    if (PHP_SAPI === 'cli' || session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    $_SESSION['flash'][] = ['type' => $type, 'msg' => $message];
}

/**
 * Write the session now and release its file lock: later requests of the same
 * browser (other tabs, status polls) no longer queue behind this one while it
 * waits for the agent. $_SESSION stays readable; changes after this are lost.
 */
function session_release(): void
{
    if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
}

/** Take all queued messages. */
function flash_take(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return is_array($f) ? $f : [];
}

/* ---- settings key/value store (DB) ---- */

function setting_get(string $key, $default = null)
{
    $v = qv('SELECT v FROM settings WHERE k = ?', [cam_scoped_key($key)]);
    return $v === null ? $default : $v;
}

function setting_set(string $key, $value): void
{
    q('INSERT INTO settings (k, v) VALUES (?, ?)
       ON DUPLICATE KEY UPDATE v = VALUES(v)', [cam_scoped_key($key), (string)$value]);
}

/** The panel's runtime state is a JSON blob in settings['state']. */
function state_get(): array
{
    $def = [
        'mode'        => 'rotation',   // rotation | manual | event | stopped
        'server_id'   => null,
        'server_addr' => '',
        'event_id'    => null,
        'hold_until'  => 0,
        'last_switch' => 0,
        'history'     => [],
    ];
    $raw = setting_get('state', '');
    $j = $raw ? json_decode($raw, true) : null;
    // merge over the defaults so a partial/older blob never yields undefined keys
    return is_array($j) ? array_merge($def, $j) : $def;
}

function state_set(array $st): void
{
    setting_set('state', json_encode($st, JSON_UNESCAPED_SLASHES));
}

/* ---- activity log (DB) ---- */

function activity(string $message, string $level = 'info'): void
{
    try {
        db_insert('activity_log', ['level' => $level, 'message' => mb_substr(cam_log_prefix() . $message, 0, 500)]);
    } catch (Throwable $e) {
        // logging must never break the app
    }
}

function activity_recent(int $limit = 50): array
{
    return qa('SELECT created_at, level, message FROM activity_log
               ORDER BY id DESC LIMIT ' . max(1, min(1000, $limit)));
}

/** Who is acting, for the activity log. */
function actor(): string
{
    if (PHP_SAPI === 'cli') {
        return 'cron';
    }
    return current_user()['username'] ?? '?';
}

/* ---- validation ---- */

/** "host:port" with a sane host and a port in 1..65535. */
function valid_addr(string $addr): bool
{
    if (!preg_match('/^([A-Za-z0-9.\-]{1,100}):(\d{1,5})$/', $addr, $m)) {
        return false;
    }
    $port = (int)$m[2];
    return $port >= 1 && $port <= 65535;
}

/** scheme://host:port of a URL, lower case ('' if it has no host). */
function url_origin(string $u): string
{
    $p = parse_url(trim($u));
    if (!is_array($p) || empty($p['host'])) {
        return '';
    }
    $scheme = strtolower((string) ($p['scheme'] ?? 'http'));
    $port = (int) ($p['port'] ?? ($scheme === 'https' ? 443 : 80));
    return $scheme . '://' . strtolower((string) $p['host']) . ':' . $port;
}

/** A link from outside data (agent, tracker) for href: https:// only, else ''. */
function ext_url(string $u): string
{
    $u = trim($u);
    return preg_match('#^https://[^\s"\'<>]+$#i', $u) ? $u : '';
}

/* ---- small cache for outbound HTTP (tracker API) ---- */

function cache_dir(): string
{
    static $dir = null;
    if ($dir !== null) {
        return $dir;
    }
    // data/ is closed to the web (.htaccess / nginx rule) and belongs to the
    // panel alone; the shared temp dir only if data/ is not writable, and only
    // a folder that is ours (another local user could have made it first)
    $d = WOLFTV_ROOT . '/data/cache';
    if ((is_dir($d) || @mkdir($d, 0700, true)) && is_writable($d)) {
        return $dir = $d;
    }
    $d = sys_get_temp_dir() . '/wolftv-panel-' . substr(md5(WOLFTV_ROOT), 0, 10);
    if (!is_dir($d)) {
        @mkdir($d, 0700, true);
    }
    $mine = !function_exists('posix_geteuid') || @fileowner($d) === posix_geteuid();
    if (!$mine || is_link($d)) {
        // another user (e.g. cron vs. the web server) owns it: a fixed folder
        // per user, never a random one -- the tick/update locks and the agent
        // slots live here and must be the same for every process of this user
        $uid = function_exists('posix_geteuid') ? (string) posix_geteuid() : 'x';
        $d = sys_get_temp_dir() . '/wolftv-panel-' . substr(md5(WOLFTV_ROOT), 0, 10) . '-u' . $uid;
        if (!is_dir($d)) {
            @mkdir($d, 0700, true);
        }
        if (is_link($d) || (function_exists('posix_geteuid') && @fileowner($d) !== posix_geteuid())) {
            if (PHP_SAPI === 'cli') {
                fwrite(STDERR, "wolftv: no private cache folder -- make data/cache writable for this user\n");
            }
            $d = sys_get_temp_dir() . '/wolftv-panel-' . bin2hex(random_bytes(6));
            @mkdir($d, 0700, true);
        }
    }
    return $dir = $d;
}

/**
 * Failure markers: an outside service that just failed is not asked again for
 * $ttl seconds (every overlay poll and page load would otherwise wait for its
 * timeout). Returns the stored error while the marker is fresh.
 */
function fail_recent(string $key, int $ttl = 45): ?string
{
    $f = cache_dir() . '/fail-' . md5($key);
    if (is_file($f) && (time() - (int) @filemtime($f)) < $ttl) {
        $m = (string) @file_get_contents($f);
        return $m !== '' ? $m : 'failed';
    }
    return null;
}

function fail_mark(string $key, string $msg): void
{
    @file_put_contents(cache_dir() . '/fail-' . md5($key), mb_substr($msg, 0, 300));
}

function fail_clear(string $key): void
{
    @unlink(cache_dir() . '/fail-' . md5($key));
}

/**
 * Return the cached value for $key if younger than $ttl seconds, otherwise
 * call $fn, cache and return its result. Results equal to null are not cached.
 */
function cached(string $key, int $ttl, callable $fn)
{
    $f = cache_dir() . '/' . md5($key) . '.json';
    if (is_file($f) && (time() - (int) @filemtime($f)) < $ttl) {
        $raw = @file_get_contents($f);
        if ($raw !== false) {
            $j = json_decode($raw, true);
            if (is_array($j) && array_key_exists('v', $j)) {
                return $j['v'];
            }
        }
    }
    $v = $fn();
    if ($v !== null) {
        $tmp = $f . '.' . getmypid();
        if (@file_put_contents($tmp, json_encode(['v' => $v])) !== false) {
            @rename($tmp, $f);
        }
    }
    return $v;
}

/* ---- ET text ---- */

/**
 * ET colour table, as in the engine (ET 2.55 / 2.60 / 2.60b and ET:Legacy):
 * "^" + any printable character except "^" is a colour code, index
 * (char - '0') & 31. ^0-^9 are softened for a dark page, dark entries lifted.
 * Keep in sync with ET_COLORS in assets/panel.js.
 */
const ET_COLORS = ['#6b6b6b','#e0685a','#4bcf7a','#e8b53f','#4a9fd5','#4ad5d5','#b98cff','#e8e6dd','#e08a3c','#9c987f','#bfbfbf','#bfbfbf','#2e9e4f','#9e9e3a','#5a5ac8','#b04545','#a0601c','#ff991a','#1f9e9e','#a64ca6','#3a8fff','#9a4dff','#3399cc','#ccffcc','#1f8a55','#ff3355','#c43d3d','#b0521a','#cc9933','#a8a840','#ffffbf','#ffff80'];

/**
 * Render ET colour codes as HTML spans; escapes the raw text. ^* (ET:Legacy)
 * resets to the default colour; "\n" (literal or real) becomes a space.
 */
function et_color(string $s): string
{
    if ($s === '') return '';
    $s = preg_replace('/\\\\n|\r?\n/', ' ', $s) ?? $s;
    $def = ET_COLORS[7];
    $out = ''; $cur = $def; $buf = '';
    $flush = function () use (&$out, &$buf, &$cur) {
        if ($buf !== '') { $out .= '<span style="color:' . $cur . '">' . h($buf) . '</span>'; $buf = ''; }
    };
    for ($i = 0, $n = strlen($s); $i < $n; $i++) {
        if ($s[$i] === '^' && $i + 1 < $n) {
            $c = ord($s[$i + 1]);
            if ($s[$i + 1] === '*') { $flush(); $cur = $def; $i++; continue; }
            if ($c > 32 && $c < 127 && $s[$i + 1] !== '^') { $flush(); $cur = ET_COLORS[($c - 48) & 31]; $i++; continue; }
        }
        $buf .= $s[$i];
    }
    $flush();
    return $out;
}

/**
 * Sanitise coloured-name HTML from the server tracker (hostname_html).
 * Only <span> survives, with at most a colour style and a plain class; every
 * other tag is dropped and all text is escaped. The tracker is a third party
 * from the panel's point of view, so its HTML is never echoed as-is.
 */
function safe_name_html(?string $html): string
{
    $html = (string) $html;
    if ($html === '') {
        return '';
    }
    $out = '';
    $open = 0;
    foreach (preg_split('/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $part) {
        if ($part[0] !== '<') {
            $out .= h(html_entity_decode($part, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            continue;
        }
        if (preg_match('#^</span\s*>$#i', $part)) {
            if ($open > 0) { $out .= '</span>'; $open--; }
            continue;
        }
        if (preg_match('#^<span\b([^>]*)>$#i', $part, $m)) {
            $attrs = '';
            if (preg_match('/\bstyle\s*=\s*["\']\s*color\s*:\s*(#[0-9a-fA-F]{3,8}|[a-zA-Z]{3,20}|rgba?\([0-9.,\s%]+\))\s*;?\s*["\']/i', $m[1], $c)) {
                $attrs .= ' style="color:' . h($c[1]) . '"';
            }
            if (preg_match('/\bclass\s*=\s*["\']([\w\- ]{1,60})["\']/', $m[1], $c)) {
                $attrs .= ' class="' . h($c[1]) . '"';
            }
            $out .= '<span' . $attrs . '>';
            $open++;
        }
        // anything else: dropped
    }
    return $out . str_repeat('</span>', $open);
}

/** Best display name for a tracker row: coloured if possible, plain otherwise. */
function server_name_html(array $s): string
{
    if (!empty($s['hostname_html'])) {
        return safe_name_html((string)$s['hostname_html']);
    }
    foreach (['hostname', 'name'] as $k) {
        if (!empty($s[$k])) {
            return et_color((string)$s[$k]);
        }
    }
    return h((string)($s['hostname_clean'] ?? $s['addr'] ?? ''));
}

/** "3h 05m" / "12m" / "40s" */
function fmt_duration(int $sec): string
{
    $sec = max(0, $sec);
    if ($sec >= 3600) {
        return sprintf('%dh %02dm', intdiv($sec, 3600), intdiv($sec % 3600, 60));
    }
    if ($sec >= 60) {
        return intdiv($sec, 60) . 'm';
    }
    return $sec . 's';
}
