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
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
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

function csrf_check(): void
{
    $ok = isset($_POST['csrf']) && hash_equals($_SESSION['csrf'] ?? '', (string)$_POST['csrf']);
    if (!$ok) {
        http_response_code(403);
        exit('CSRF token mismatch');
    }
}

/* ---- settings key/value store (DB) ---- */

function setting_get(string $key, $default = null)
{
    $v = qv('SELECT v FROM settings WHERE k = ?', [$key]);
    return $v === null ? $default : $v;
}

function setting_set(string $key, $value): void
{
    q('INSERT INTO settings (k, v) VALUES (?, ?)
       ON DUPLICATE KEY UPDATE v = VALUES(v)', [$key, (string)$value]);
}

/** The panel's runtime state is a JSON blob in settings['state']. */
function state_get(): array
{
    $raw = setting_get('state', '');
    $j = $raw ? json_decode($raw, true) : null;
    return is_array($j) ? $j : [
        'mode'        => 'rotation',   // rotation | manual | event | stopped
        'server_id'   => null,
        'server_addr' => '',
        'event_id'    => null,
        'hold_until'  => 0,
        'last_switch' => 0,
        'history'     => [],
    ];
}

function state_set(array $st): void
{
    setting_set('state', json_encode($st, JSON_UNESCAPED_SLASHES));
}

/* ---- activity log (DB) ---- */

function activity(string $message, string $level = 'info'): void
{
    try {
        db_insert('activity_log', ['level' => $level, 'message' => mb_substr($message, 0, 500)]);
    } catch (Throwable $e) {
        // logging must never break the app
    }
}

function activity_recent(int $limit = 50): array
{
    return qa('SELECT created_at, level, message FROM activity_log
               ORDER BY id DESC LIMIT ' . (int)$limit);
}

/** Render ET colour codes (^0-^9) as HTML spans. Escapes the raw text. */
function et_color(string $s): string
{
    if ($s === '') return '';
    $c = ['0'=>'#6b6b6b','1'=>'#e0685a','2'=>'#4bcf7a','3'=>'#e8b53f','4'=>'#4a9fd5',
          '5'=>'#4ad5d5','6'=>'#b98cff','7'=>'#e8e6dd','8'=>'#e08a3c','9'=>'#9c987f'];
    $out = ''; $cur = $c['7']; $buf = '';
    $flush = function () use (&$out, &$buf, &$cur) {
        if ($buf !== '') { $out .= '<span style="color:'.$cur.'">'.htmlspecialchars($buf, ENT_QUOTES).'</span>'; $buf=''; }
    };
    for ($i = 0, $n = strlen($s); $i < $n; $i++) {
        if ($s[$i] === '^' && $i+1 < $n && $s[$i+1] >= '0' && $s[$i+1] <= '9') {
            $flush(); $cur = $c[$s[$i+1]]; $i++;
        } else { $buf .= $s[$i]; }
    }
    $flush();
    return $out;
}
