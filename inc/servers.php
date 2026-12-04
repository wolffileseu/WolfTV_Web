<?php
/** WolfTV Panel — server pool + event helpers. */
declare(strict_types=1);

/** Last error of fetch_servers() in this request, or null. */
function servers_error(?string $set = null, bool $clear = false): ?string
{
    static $err = null;
    if ($clear) {
        $err = null;
    } elseif ($set !== null) {
        $err = $set;
    }
    return $err;
}

/**
 * Fetch the raw server list from the configured endpoint. Cached for 30 s so
 * the control page, the rotation page and the cron tick share one request.
 */
function fetch_servers(): array
{
    servers_error(null, true);
    $endpoint = (string) cfg('servers.endpoint');
    if (($err = fail_recent('servers:' . $endpoint)) !== null) {
        servers_error($err);                   // failed a moment ago: don't wait again
        return [];
    }
    $list = cached('servers:' . $endpoint, 30, function () use ($endpoint) {
        $res = http_json('GET', $endpoint, null, [], 15);
        if (isset($res['_error'])) {
            servers_error($res['_error']);
            fail_mark('servers:' . $endpoint, (string) $res['_error']);
            return null;                       // not cached: retry after the marker
        }
        fail_clear('servers:' . $endpoint);
        $rows = $res['data'] ?? (isset($res[0]) ? $res : []);
        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    });
    $out = [];
    foreach ((array) $list as $s) {
        if (!isset($s['ip'], $s['port']) || !is_scalar($s['ip']) || !is_scalar($s['port'])) {
            continue;
        }
        $s['addr'] = $s['ip'] . ':' . $s['port'];
        if (!valid_addr($s['addr'])) {
            continue;                          // never hand junk from the tracker to the agent
        }
        $out[] = $s;
    }
    return $out;
}

/* ---- passwords of password-protected servers (game or TV servers) ----
 * One list for every camera: settings['server.passwords'] = {"ip:port": "pw"}.
 * A stored password is sent to the agent with every switch to that address
 * (manual, event, rotation, vote) and is never shown again. */

function server_passwords(): array
{
    $j = json_decode((string) setting_get('server.passwords', '{}'), true);
    return is_array($j) ? array_filter($j, 'is_string') : [];
}

function server_password(string $addr): string
{
    return server_passwords()[$addr] ?? '';
}

/** Error text, or null if the agent will accept it (same rule as the agent). */
function server_password_error(string $pw): ?string
{
    if (strlen($pw) > 64) {
        return 'at most 64 characters';
    }
    if (!preg_match('/^[\x20-\x7e]*$/', $pw) || strpbrk($pw, "\";\\") !== false) {
        return 'letters, digits and signs without " ; or \\';
    }
    return null;
}

/** Store ($pw non-empty) or forget ($pw '') the password of $addr. */
function server_password_set(string $addr, string $pw): void
{
    $all = server_passwords();
    if ($pw === '') {
        unset($all[$addr]);
    } else {
        $all[$addr] = $pw;
    }
    ksort($all);
    setting_set('server.passwords', json_encode((object) $all));
}

/** Servers eligible for rotation (online, no password -- unless stored --, enough players). */
function pool_servers(): array
{
    $min  = (int) cfg('automation.min_players', 1);
    $live = array_values(array_filter(fetch_servers(), function ($s) use ($min) {
        return !empty($s['is_online'])
            && (empty($s['needs_password']) || server_password($s['addr']) !== '')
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
               FROM events WHERE camera = ? ORDER BY starts_at ASC', [cam_id()]);
}

/** Events that are still relevant (not ended more than the post window + $keepDays ago). */
function events_upcoming(int $keepDays = 7): array
{
    $cut = date('Y-m-d H:i:s', time() - $keepDays * 86400);
    return qa('SELECT id, title, addr, server_id, starts_at, ends_at
               FROM events WHERE camera = ? AND ends_at >= ? ORDER BY starts_at ASC', [cam_id(), $cut]);
}

function event_active(int $now): ?array
{
    $pre  = (int) cfg('automation.event_pre_minutes', 15) * 60;
    $post = (int) cfg('automation.event_post_minutes', 15) * 60;
    // earliest-starting match wins when windows overlap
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
    // The tracker search does NOT match "ip:port" -- searching the bare IP
    // returns every server on that IP, so we query by IP and pick the port
    // ourselves. (46.225.208.146:27960 finds nothing; 46.225.208.146 finds
    // both :27960 and :27970.) Cached 30 s: every overlay instance polls this.
    if (fail_recent('tracker') !== null) {
        return null;
    }
    $row = cached('resolve:' . $addr, 30, function () use ($addr) {
        $ip   = explode(':', $addr)[0];
        $base = rtrim((string) cfg('wolffiles.api', 'https://wolffiles.eu'), '/');
        $url  = $base . '/api/v1/tracker/servers/search?q=' . rawurlencode($ip) . '&limit=20';
        $res  = http_json('GET', $url, null, [], 8);
        if (isset($res['_error'])) {
            fail_mark('tracker', (string) $res['_error']);
            return null;                       // not cached: retry after the marker
        }
        foreach (($res['data'] ?? []) as $s) {
            $a = ($s['address'] ?? (($s['ip'] ?? '') . ':' . ($s['port'] ?? '')));
            if ($a === $addr) {
                return $s;                     // exact ip:port match
            }
        }
        return false;                          // no exact port match -- don't guess a neighbour
    });
    return is_array($row) ? $row : null;
}

/** Global live counts for the stats widget: {players_online, servers_online}. */
function online_stats(): array
{
    if (fail_recent('tracker') !== null) {
        return ['players' => 0, 'servers' => 0];
    }
    $v = cached('online', 60, function () {
        $base = rtrim((string) cfg('wolffiles.api', 'https://wolffiles.eu'), '/');
        $res  = http_json('GET', $base . '/api/v1/tracker/online', null, [], 8);
        if (isset($res['_error'])) {
            fail_mark('tracker', (string) $res['_error']);
            return null;
        }
        return [
            'players' => (int) ($res['players_online'] ?? 0),
            'servers' => (int) ($res['servers_online'] ?? 0),
        ];
    });
    return is_array($v) ? $v : ['players' => 0, 'servers' => 0];
}

/** Overlay access token (DB setting, set on the Overlay page). */
function overlay_token(): string
{
    return trim((string) setting_get('overlay.token', ''));
}

/** Overlay appearance settings, panel-editable, with sane defaults. */
function overlay_config(): array
{
    $g = fn(string $k, $d) => setting_get('overlay.' . $k, $d);
    return [
        'pos_x'        => (int) $g('pos_x', 24),
        'pos_y'        => (int) $g('pos_y', 24),
        'anchor'       => (string) $g('anchor', 'bottom'),
        'accent'       => (string) $g('accent', '#e3261c'),
        'show_server'  => (string) $g('show_server', '1') === '1',
        'show_map'     => (string) $g('show_map', '1') === '1',
        'show_connect' => (string) $g('show_connect', '1') === '1',
        'show_players' => (string) $g('show_players', '1') === '1',
        'show_stats'   => (string) $g('show_stats', '1') === '1',
        'show_follow'  => (string) $g('show_follow', '1') === '1',    // top bar: player on air
        // appearance
        'scale'        => max(50, min(200, (int) $g('scale', 100))),   // % size
        'opacity'      => max(20, min(100, (int) $g('opacity', 86))),  // bar bg %
        'logo_url'     => (string) $g('logo_url', ''),                 // custom logo image
        // badge = WolfTV badge (default) | text = WOLFTV lettering | image = logo_url
        'logo_mode'    => in_array($g('logo_mode', ''), ['badge', 'text', 'image'], true)
                            ? (string) $g('logo_mode', '')
                            : ((string) $g('logo_url', '') !== '' ? 'image' : 'badge'),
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
