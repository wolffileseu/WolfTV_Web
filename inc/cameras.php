<?php
/**
 * WolfTV Panel — several cameras (agents) in one panel.
 *
 * Camera 1 is the agent from the configuration (Settings: Agent URL / token,
 * Twitch channel) -- a panel with one camera works exactly as before. More
 * cameras live in the `cameras` table (Settings -> Cameras), each its own
 * agent: another PC, another Docker container, another channel.
 *
 * Everything that belongs to one broadcast is kept per camera:
 *   - settings: the keys in cam_scoped_key() get a "c<N>:" prefix for camera
 *     N > 1 (state, rotation, vote, tick, stats, overlay layout, chat page);
 *   - rows: events, statistics, votes and web chat carry a `camera` column.
 * Global: users, panel configuration, backups, updates, chat bans.
 *
 * The current camera: web pages take ?cam=N (kept in the session, the
 * camera list in the menu), public pages (watch, overlay) take ?cam=N only,
 * tick.php runs once per camera (--cam=N).
 */
declare(strict_types=1);

$GLOBALS['__CAM'] = 1;

/** All cameras, id => row (id, name, url, token, twitch, enabled, main). */
function cam_list(bool $reload = false): array
{
    static $list = null;
    if ($list !== null && !$reload) {
        return $list;
    }
    $list = [1 => [
        'id' => 1, 'main' => true, 'enabled' => true,
        'name' => (string) (setting_get('camera.main_name') ?: 'Main'),
        'url' => (string) cfg('agent.url'), 'token' => (string) cfg('agent.token'),
        'twitch' => strtolower(trim((string) cfg('twitch.channel', ''))),
    ]];
    try {
        foreach (qa('SELECT * FROM cameras ORDER BY id') as $r) {
            $list[(int) $r['id']] = [
                'id' => (int) $r['id'], 'main' => false, 'enabled' => (bool) $r['enabled'],
                'name' => (string) $r['name'], 'url' => (string) $r['agent_url'], 'token' => (string) $r['agent_token'],
                'twitch' => strtolower(trim((string) $r['twitch_channel'])),
            ];
        }
    } catch (Throwable $e) {
        // schema < 5 (before the migration ran): only the main camera
    }
    return $list;
}

/** More than one camera configured (camera list in the menu, log prefix). */
function cam_multi(): bool
{
    return count(cam_list()) > 1;
}

function cam_id(): int
{
    return (int) $GLOBALS['__CAM'];
}

/** Switch the current camera (unknown ids fall back to 1). */
function cam_set(int $id): void
{
    $GLOBALS['__CAM'] = isset(cam_list()[$id]) ? $id : 1;
}

function cam(?int $id = null): array
{
    $l = cam_list();
    return $l[$id ?? cam_id()] ?? $l[1];
}

/** The camera's Twitch channel (camera 1: Settings; others: their own, else none). */
function cam_twitch(): string
{
    return cam()['twitch'];
}

/**
 * Settings key for the current camera: the per-broadcast keys get "c<N>:"
 * for camera N > 1; everything else is shared.
 */
function cam_scoped_key(string $k): string
{
    $id = cam_id();
    if ($id === 1) {
        return $k;
    }
    static $scoped = ['state', 'chat.servers', 'chat.web'];
    static $prefixes = ['rotation.', 'vote.', 'tick.', 'stats.', 'overlay.'];
    if ($k === 'overlay.token') {
        return $k;      // one overlay token for every camera
    }
    if (in_array($k, $scoped, true)) {
        return "c$id:$k";
    }
    foreach ($prefixes as $p) {
        if (strncmp($k, $p, strlen($p)) === 0) {
            return "c$id:$k";
        }
    }
    return $k;
}

/**
 * Web pages: ?cam=N (remembered in the session), else the session's choice.
 * panel.js adds the page's camera to every request and form, so a tab keeps
 * driving the camera it shows even after another tab switched.
 */
function cam_init_web(): void
{
    $want = $_GET['cam'] ?? $_POST['cam'] ?? null;
    if ($want !== null && ctype_digit((string) $want)) {
        cam_set((int) $want);
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['cam'] = cam_id();
        }
        return;
    }
    if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['cam'])) {
        cam_set((int) $_SESSION['cam']);
    }
}

/** Public pages (watch, overlay): only ?cam=N, never the session. */
function cam_init_public(): void
{
    $id = isset($_GET['cam']) && ctype_digit((string) $_GET['cam']) ? (int) $_GET['cam'] : 1;
    cam_set(isset(cam_list()[$id]) && cam_list()[$id]['enabled'] ? $id : 1);
}

/** "?cam=N" / "&cam=N" for links to public pages of the current camera. */
function cam_param(string $sep = '?'): string
{
    return cam_id() === 1 ? '' : $sep . 'cam=' . cam_id();
}

/** Prefix for log lines of camera N > 1. */
function cam_log_prefix(): string
{
    return cam_id() === 1 || !cam_multi() ? '' : '[' . cam()['name'] . '] ';
}

function cam_valid_url(string $u): bool
{
    return (bool) preg_match('#^https?://[^\s/]+(:\d+)?/?$#', $u);
}

/** Add or change a camera (id 0 = new). Returns the error or null. */
function cam_save(int $id, string $name, string $url, string $token, string $twitch, bool $enabled): ?string
{
    $name = trim($name);
    $url = rtrim(trim($url), '/');
    $twitch = strtolower(trim(preg_replace('#^https?://(www\.)?twitch\.tv/#i', '', trim($twitch)), '/ '));
    if ($name === '' || mb_strlen($name) > 40) {
        return 'name: 1-40 characters';
    }
    if (!cam_valid_url($url)) {
        return 'agent URL: http://host:8788';
    }
    if ($twitch !== '' && !preg_match('/^[a-z0-9_]{3,25}$/', $twitch)) {
        return 'Twitch channel: the channel name (letters, digits, _)';
    }
    if ($id === 0) {
        if (strlen($token) < 16) {
            return 'agent token: at least 16 characters (the "token" in that agent\'s config.json)';
        }
        q('INSERT INTO cameras (name, agent_url, agent_token, twitch_channel, enabled) VALUES (?, ?, ?, ?, ?)',
            [$name, $url, $token, $twitch, (int) $enabled]);
    } else {
        if ($token !== '' && strlen($token) < 16) {
            return 'agent token: at least 16 characters';
        }
        // the stored token goes to the stored agent only: a new address needs
        // the token again, or the panel would hand it to any host typed here
        $old = cam($id);
        if ($token === '' && (int) $old['id'] === $id && url_origin($url) !== url_origin($old['url'])) {
            return 'new agent address: enter that agent\'s token again';
        }
        q('UPDATE cameras SET name = ?, agent_url = ?, twitch_channel = ?, enabled = ?' . ($token !== '' ? ', agent_token = ?' : '') . ' WHERE id = ?',
            array_merge([$name, $url, $twitch, (int) $enabled], $token !== '' ? [$token] : [], [$id]));
    }
    cam_list(true);
    return null;
}

/** Remove a camera and everything stored for it. */
function cam_delete(int $id): void
{
    if ($id <= 1) {
        return;
    }
    foreach (['events', 'stats_samples', 'stats_kills', 'stats_highlights', 'votes', 'chat_web'] as $t) {
        q("DELETE FROM `$t` WHERE camera = ?", [$id]);
    }
    q('DELETE FROM settings WHERE k LIKE ?', ["c$id:%"]);
    q('DELETE FROM cameras WHERE id = ?', [$id]);
    cam_list(true);
}
