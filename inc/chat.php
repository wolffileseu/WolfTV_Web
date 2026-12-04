<?php
/**
 * WolfTV Panel — chat bridge (public watch page + moderation).
 *
 * The agent holds the merged chat (game, panel, Twitch) and says messages
 * into the game (GET /chat, POST /chat/say, chat.json via /chat/config;
 * needs agent 1.3+ and WolfTV client 1.4+). The panel adds what only it can
 * do: the public page, per-visitor rate limits, name rules, bans, and a log of
 * what web visitors sent (table chat_web, kept 30 days).
 */
declare(strict_types=1);

const CHAT_NAME_MIN  = 2;
const CHAT_NAME_MAX  = 20;
const CHAT_RESERVED  = ['wolftv', 'admin', 'administrator', 'console', 'server', 'moderator', 'mod', 'twitch', 'web'];
const CHAT_POLL_TTL  = 2;      // seconds the agent's chat is cached for all viewers
const CHAT_WEB_MAX_PER_MIN = 20; // web messages per minute and camera, all visitors together
const CHAT_KEEP_DAYS = 30;

/** Panel-side chat settings (Chat page). */
function chat_web_settings(): array
{
    $d = ['page' => true, 'send' => true, 'cooldown' => 20, 'show_twitch' => true];
    $j = json_decode((string) setting_get('chat.web', ''), true);
    return is_array($j) ? array_merge($d, array_intersect_key($j, $d)) : $d;
}

function chat_bans(): array
{
    $j = json_decode((string) setting_get('chat.bans', ''), true);
    $b = is_array($j) ? $j : [];
    return ['names' => array_values((array) ($b['names'] ?? [])), 'ips' => array_values((array) ($b['ips'] ?? []))];
}

function chat_bans_save(array $b): void
{
    $b['names'] = array_values(array_unique(array_slice($b['names'], -500)));
    $b['ips']   = array_values(array_unique(array_slice($b['ips'], -2000)));
    setting_set('chat.bans', json_encode($b));
}

/** Cache key of this camera's chat feed. */
function chat_feed_key(): string
{
    return 'chat-feed:' . cam_id();
}

/** Drop the cached feed so a new message shows right away. */
function chat_feed_flush(): void
{
    @unlink(cache_dir() . '/' . md5(chat_feed_key()) . '.json');
}

/** Stable, non-reversible id of the visitor's IP (bans, rate limit, log). */
function chat_ip_id(?string $ip = null): string
{
    return substr(hash_hmac('sha256', $ip ?? client_ip(), 'wtv-chat|' . (string) cfg('agent.token')), 0, 16);
}

/** Form token for the public page: time-stamped and signed, no session needed. */
function chat_form_token(): string
{
    $t = (string) time();
    return $t . '.' . substr(hash_hmac('sha256', 'chatform|' . $t, (string) cfg('agent.token')), 0, 24);
}

/** null if the token is fine, otherwise why not. */
function chat_form_token_error(string $tok): ?string
{
    [$t, $sig] = array_pad(explode('.', $tok, 2), 2, '');
    if (!ctype_digit($t) || !hash_equals(substr(hash_hmac('sha256', 'chatform|' . $t, (string) cfg('agent.token')), 0, 24), $sig)) {
        return 'Please reload the page.';
    }
    $age = time() - (int) $t;
    if ($age < 2) {
        return 'Too fast — try again.';
    }
    if ($age > 12 * 3600) {
        return 'The page is too old — please reload it.';
    }
    return null;
}

/** Plain name rule check; returns the cleaned name or throws a message. */
function chat_clean_name(string $name): array
{
    $name = trim(preg_replace('/\^./u', '', $name) ?? '');
    $name = preg_replace('/\s+/u', ' ', $name) ?? '';
    $len  = mb_strlen($name);
    if ($len < CHAT_NAME_MIN || $len > CHAT_NAME_MAX) {
        return [null, 'Name: ' . CHAT_NAME_MIN . '–' . CHAT_NAME_MAX . ' characters.'];
    }
    if (!preg_match('/^[\p{L}\p{N} ._\-\[\]()|!*+=#@~]+$/u', $name)) {
        return [null, 'Name: letters, digits, spaces and . _ - [ ] ( ) | ! * + = # @ ~ only.'];
    }
    $plain = mb_strtolower(preg_replace('/[^\p{L}\p{N}]/u', '', $name) ?? '');
    if (in_array($plain, CHAT_RESERVED, true)) {
        return [null, 'That name is reserved.'];
    }
    return [$name, null];
}

/**
 * Agent chat, cached for CHAT_POLL_TTL seconds so a full page of viewers costs
 * the agent one request every two seconds.
 */
function chat_agent_feed(): array
{
    $v = cached(chat_feed_key(), CHAT_POLL_TTL, function () {
        $r = agent('GET', '/chat?limit=150', null, 5);
        if ($err = agent_error($r)) {
            return ['error' => (int) ($r['_code'] ?? 0) === 404 ? 'agent too old for chat (needs 1.3+)' : $err];
        }
        return agent_clean($r);
    });
    return is_array($v) ? $v : ['error' => 'no data'];
}

/** One message as the public page shows it (HTML pre-rendered, team chat dropped). */
function chat_public_messages(array $feed, int $since, bool $showTwitch): array
{
    $out = [];
    foreach ((array) ($feed['messages'] ?? []) as $m) {
        if ((int) ($m['seq'] ?? 0) <= $since || !empty($m['team'])) {
            continue;
        }
        $src = (string) ($m['source'] ?? '');
        if ($src === 'twitch' && !$showTwitch && empty($m['to_et'])) {
            continue;
        }
        $isET = $src === 'et';
        $out[] = [
            'seq'    => (int) $m['seq'],
            'time'   => (int) ($m['time'] ?? 0),
            'source' => in_array($src, ['et', 'web', 'twitch'], true) ? $src : 'et',
            'name'   => $isET ? (et_color((string) ($m['name'] ?? '')) ?: '<span>server</span>') : h((string) ($m['name'] ?? '')),
            'text'   => $isET || !empty($m['to_et']) ? et_color((string) ($m['text'] ?? '')) : h((string) ($m['text'] ?? '')),
            'badge'  => preg_match('/^(broadcaster|mod|vip|sub)$/', (string) ($m['badge'] ?? '')) ? $m['badge'] : '',
            'to_et'  => !empty($m['to_et']),
        ];
    }
    return $out;
}

/** Send one message from the public page. Returns [ok, message]. */
function chat_web_send(string $name, string $text, string $token, string $honeypot): array
{
    $ws = chat_web_settings();
    if (!$ws['page'] || !$ws['send']) {
        return [false, 'Sending is switched off.'];
    }
    if ($honeypot !== '') {
        return [false, 'Rejected.'];
    }
    if ($e = chat_form_token_error($token)) {
        return [false, $e];
    }
    [$clean, $err] = chat_clean_name($name);
    if ($err) {
        return [false, $err];
    }
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    if ($text === '') {
        return [false, 'Empty message.'];
    }
    if (mb_strlen($text) > 200) {
        $text = mb_substr($text, 0, 200);
    }
    $ip = chat_ip_id();
    $bans = chat_bans();
    if (in_array($ip, $bans['ips'], true) || in_array(mb_strtolower($clean), $bans['names'], true)) {
        return [false, 'You can\'t send messages here.'];
    }
    // all web visitors together: at most CHAT_WEB_MAX_PER_MIN per minute and
    // camera (many addresses must not flood the game chat)
    try {
        // every attempt counts, failed ones too: a script must not keep the
        // web server busy with sends that wait for an offline agent
        $n = (int) (q1("SELECT COUNT(*) AS n FROM chat_web WHERE camera = ?
                        AND created_at > NOW() - INTERVAL 1 MINUTE", [cam_id()])['n'] ?? 0);
        if ($n >= CHAT_WEB_MAX_PER_MIN) {
            return [false, 'The chat is busy — try again in a minute.'];
        }
    } catch (Throwable $e) {
    }
    // per-visitor cooldown (file stamp; survives without a session)
    $stamp = cache_dir() . '/chat-rl-' . $ip;
    $wait = (int) $ws['cooldown'] - (time() - (int) @filemtime($stamp));
    if (is_file($stamp) && $wait > 0) {
        return [false, "Slow down — next message in {$wait} s."];
    }
    @touch($stamp);
    if ($why = agent_down_reason()) {
        return [false, 'The broadcast is not reachable right now — try again later.'];
    }
    $r = agent('POST', '/chat/say', ['source' => 'web', 'name' => $clean, 'text' => $text], 8);
    $err = agent_error($r);
    try {
        q('INSERT INTO chat_web (camera, name, text, ip_id, result) VALUES (?, ?, ?, ?, ?)',
          [cam_id(), $clean, mb_substr($text, 0, 255), $ip, $err ? mb_substr($err, 0, 64) : 'ok']);
    } catch (Throwable $e) {
    }
    if ($err) {
        $code = (int) ($r['_code'] ?? 0);
        if ($code !== 429 && $code !== 0) {
            @touch($stamp, time() - 3600); // refused by the game side: no cooldown (no answer at all keeps it)
        }
        return [false, (int) ($r['_code'] ?? 0) === 404 ? 'Chat is not available yet.' : $err];
    }
    chat_feed_flush(); // show it right away
    return [true, 'Sent.'];
}

/** Drop old web chat log rows (tick). */
function chat_prune(): void
{
    try {
        q('DELETE FROM chat_web WHERE created_at < (NOW() - INTERVAL ' . CHAT_KEEP_DAYS . ' DAY)');
    } catch (Throwable $e) {
    }
    foreach (array_merge(glob(cache_dir() . '/chat-rl-*') ?: [], glob(cache_dir() . '/vote-rl-*') ?: [], glob(cache_dir() . '/fail-*') ?: []) as $f) {
        if (time() - (int) @filemtime($f) > 3600) {
            @unlink($f);
        }
    }
}

/** Twitch player URL for the configured channel, or ''. */
function chat_twitch_player(string $channel, bool $muted = false): string
{
    if (!preg_match('/^[A-Za-z0-9_]{3,25}$/', $channel)) {
        return '';
    }
    $parent = preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''));
    return 'https://player.twitch.tv/?channel=' . rawurlencode($channel) . '&parent=' . rawurlencode((string) $parent)
         . ($muted ? '&muted=true' : '');
}

/* ---- per-server switch (Rotation page) ---- */

/** {default: allow|block, allow: [ip:port], block: [ip:port]} */
function chat_server_rules(): array
{
    $j = json_decode((string) setting_get('chat.servers', ''), true);
    $r = is_array($j) ? $j : [];
    return [
        'default' => ($r['default'] ?? 'allow') === 'block' ? 'block' : 'allow',
        'allow'   => array_values(array_filter((array) ($r['allow'] ?? []), 'is_string')),
        'block'   => array_values(array_filter((array) ($r['block'] ?? []), 'is_string')),
    ];
}

function chat_server_allowed(string $addr, ?array $r = null): bool
{
    $r = $r ?? chat_server_rules();
    if (in_array($addr, $r['block'], true)) {
        return false;
    }
    if (in_array($addr, $r['allow'], true)) {
        return true;
    }
    return $r['default'] === 'allow';
}

/** Store the rules and hand them to the agent. Returns an error or null. */
function chat_server_rules_save(array $r): ?string
{
    $r['allow'] = array_values(array_unique($r['allow']));
    $r['block'] = array_values(array_unique($r['block']));
    setting_set('chat.servers', json_encode($r));
    $res = agent('POST', '/chat/config', [
        'server_default'  => $r['default'],
        'allowed_servers' => $r['allow'],
        'blocked_servers' => $r['block'],
    ], 10);
    chat_feed_flush();
    if ($err = agent_error($res)) {
        return (int) ($res['_code'] ?? 0) === 404 ? 'agent too old for the chat bridge' : $err;
    }
    return null;
}

/** Flip chat into the game for one server. Returns [now allowed, error]. */
function chat_server_toggle(string $addr): array
{
    $r = chat_server_rules();
    $allowed = !chat_server_allowed($addr, $r);
    $r['allow'] = array_values(array_diff($r['allow'], [$addr]));
    $r['block'] = array_values(array_diff($r['block'], [$addr]));
    if ($allowed !== ($r['default'] === 'allow')) {   // differs from the default: list it
        $r[$allowed ? 'allow' : 'block'][] = $addr;
    }
    return [$allowed, chat_server_rules_save($r)];
}
