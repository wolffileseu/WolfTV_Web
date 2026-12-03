<?php
/** WolfTV Panel — server pool + event helpers. */
declare(strict_types=1);

/** Fetch the raw server list from the configured endpoint. */
function fetch_servers(): array
{
    $res  = http_json('GET', (string) cfg('servers.endpoint'), null, [], 15);
    $list = $res['data'] ?? (isset($res[0]) ? $res : []);
    $out  = [];
    foreach ($list as $s) {
        if (!isset($s['ip'], $s['port'])) {
            continue;
        }
        $s['addr'] = $s['ip'] . ':' . $s['port'];
        $out[] = $s;
    }
    return $out;
}

/** Servers eligible for rotation (online, no password, enough players). */
function pool_servers(): array
{
    $min  = (int) cfg('automation.min_players', 1);
    $live = array_values(array_filter(fetch_servers(), function ($s) use ($min) {
        return !empty($s['is_online'])
            && empty($s['needs_password'])
            && (int)($s['current_players'] ?? 0) >= $min;
    }));

    // Whitelist mode: only rotate through addresses the operator curated.
    // We still take the LIVE row from the tracker (players, map, online) so
    // an empty or offline whitelisted server is skipped -- the whitelist
    // narrows the pool, it doesn't bypass the "must be worth watching" check.
    if (whitelist_enabled()) {
        $wl = array_flip(whitelist_addrs());
        $live = array_values(array_filter($live, fn($s) => isset($wl[$s['addr']])));
    }
    return $live;
}

/** Whitelist rotation on/off. */
function whitelist_enabled(): bool
{
    return (string) setting_get('rotation.whitelist_on', '0') === '1';
}

/** Curated rotation addresses, one per line in the setting. */
function whitelist_addrs(): array
{
    $raw = (string) setting_get('rotation.whitelist', '');
    $out = [];
    foreach (preg_split('/\r?\n/', $raw) as $line) {
        $a = trim($line);
        if ($a !== '' && strpos($a, '#') !== 0) {
            $out[] = $a;
        }
    }
    return array_values(array_unique($out));
}

/** Pick a rotation server, avoiding the recent history. */
function pick_rotation_server(array $state): ?array
{
    $pool = pool_servers();
    if (!$pool) {
        return null;
    }
    $hist = $state['history'] ?? [];
    $cand = array_values(array_filter($pool, fn($s) => !in_array($s['addr'], $hist, true)));
    if (!$cand) {
        $cand = $pool;
    }
    return $cand[array_rand($cand)];
}

/* ---- events ---- */

function events_all(): array
{
    return qa('SELECT id, title, addr, server_id, starts_at, ends_at
               FROM events ORDER BY starts_at ASC');
}

function event_active(int $now): ?array
{
    $pre  = (int) cfg('automation.event_pre_minutes', 15) * 60;
    $post = (int) cfg('automation.event_post_minutes', 15) * 60;
    foreach (events_all() as $e) {
        $from = strtotime($e['starts_at']) - $pre;
        $to   = strtotime($e['ends_at']) + $post;
        if ($now >= $from && $now <= $to) {
            return $e;
        }
    }
    return null;
}

/**
 * Resolve one address (ip:port) to its full Wolffiles tracker row via the
 * search API -- this is what turns the agent's "current server" into a
 * server id, coloured hostname (hostname_html), map and player counts.
 * Cached briefly so the overlay polling doesn't hammer the API.
 */
function resolve_server(string $addr): ?array
{
    static $cache = [];
    if (isset($cache[$addr])) {
        return $cache[$addr] ?: null;
    }
    // The tracker search does NOT match "ip:port" -- searching the bare IP
    // returns every server on that IP, so we query by IP and pick the port
    // ourselves. (46.225.208.146:27960 finds nothing; 46.225.208.146 finds
    // both :27960 and :27970.)
    $ip   = explode(':', $addr)[0];
    $base = rtrim((string) cfg('wolffiles.api', 'https://wolffiles.eu'), '/');
    $url  = $base . '/api/v1/tracker/servers/search?q=' . rawurlencode($ip) . '&limit=20';
    $res  = http_json('GET', $url, null, [], 8);
    $rows = $res['data'] ?? [];
    foreach ($rows as $s) {
        $a = ($s['address'] ?? (($s['ip'] ?? '') . ':' . ($s['port'] ?? '')));
        if ($a === $addr) {
            return $cache[$addr] = $s;   // exact ip:port match
        }
    }
    // no exact port match -- don't guess a neighbour on the same IP
    $cache[$addr] = false;
    return null;
}

/** Global live counts for the stats widget: {players_online, servers_online}. */
function online_stats(): array
{
    $base = rtrim((string) cfg('wolffiles.api', 'https://wolffiles.eu'), '/');
    $res  = http_json('GET', $base . '/api/v1/tracker/online', null, [], 8);
    return [
        'players' => (int) ($res['players_online'] ?? 0),
        'servers' => (int) ($res['servers_online'] ?? 0),
    ];
}

/** Overlay appearance settings, panel-editable, with sane defaults. */
function overlay_config(): array
{
    $g = fn(string $k, $d) => setting_get('overlay.' . $k, $d);
    return [
        'pos_x'        => (int) $g('pos_x', 24),
        'pos_y'        => (int) $g('pos_y', 24),
        'anchor'       => (string) $g('anchor', 'bottom'),
        'accent'       => (string) $g('accent', '#e0982c'),
        'show_server'  => (string) $g('show_server', '1') === '1',
        'show_map'     => (string) $g('show_map', '1') === '1',
        'show_connect' => (string) $g('show_connect', '1') === '1',
        'show_players' => (string) $g('show_players', '1') === '1',
        'show_stats'   => (string) $g('show_stats', '1') === '1',
        // appearance
        'scale'        => max(50, min(200, (int) $g('scale', 100))),   // % size
        'opacity'      => max(20, min(100, (int) $g('opacity', 86))),  // bar bg %
        'logo_url'     => (string) $g('logo_url', ''),                 // image instead of WOLFTV text
        'footer_text'  => (string) $g('footer_text', 'Wolffiles.eu · 24/7 ET broadcast'),
        'refresh_sec'  => max(3, min(120, (int) $g('refresh_sec', 10))),
        // visibility cycle
        'cycle'        => (string) $g('cycle', '0') === '1',           // pulse in/out
        'cycle_every'  => max(30, min(3600, (int) $g('cycle_every', 300))), // seconds between
        'cycle_show'   => max(5, min(120, (int) $g('cycle_show', 20))),     // seconds visible
        // map of the week widget
        'show_motw'    => (string) $g('show_motw', '0') === '1',
        'motw_map'     => (string) $g('motw_map', ''),                 // manual override
    ];
}