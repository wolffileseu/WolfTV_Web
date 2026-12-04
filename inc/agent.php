<?php
/** WolfTV Panel — bridge to the Go agent (HTTP). */
declare(strict_types=1);

/**
 * JSON over HTTP. Always returns an array; on failure it carries `_error`.
 * `_code` holds the HTTP status (0 = no answer at all).
 */
function http_json(string $method, string $url, ?array $body = null, array $headers = [], int $timeout = 30): array
{
    $ch = curl_init($url);
    $h  = array_merge(['Content-Type: application/json', 'Accept: application/json',
                       'User-Agent: WolfTV-Panel/' . WOLFTV_PANEL_VERSION], $headers);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => min(4, $timeout),
        CURLOPT_HTTPHEADER     => $h,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
    ]);
    if ($body !== null) {
        // an empty PHP array must go out as a JSON object, not "[]"
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body ? json_encode($body) : '{}');
    }
    $res  = curl_exec($ch);
    $err  = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($res === false) {
        return ['_error' => $err ?: 'request failed', '_code' => 0];
    }
    $j = json_decode((string)$res, true);
    if (!is_array($j)) {
        $hint = stripos((string)$res, 'cloudflare') !== false || stripos((string)$res, 'just a moment') !== false
            ? ' (blocked by a Cloudflare challenge)' : '';
        return ['_error' => 'invalid JSON from ' . parse_url($url, PHP_URL_HOST) . " (HTTP $code)$hint", '_code' => $code];
    }
    return $j + ['_code' => $code];
}

/**
 * Call the configured agent. Normal routes answer within seconds; /start,
 * /switch, /stop and /update/install may take minutes, so callers of those
 * pass a long timeout.
 *
 * Kept from piling up when the agent is slow or gone (every waiting request
 * holds a PHP worker; too many of them and the web server answers 503):
 *  - after a call got no answer at all, GET calls fail at once for
 *    AGENT_DOWN_SEC (actions, POST, still try);
 *  - at most AGENT_MAX_PARALLEL GET calls per camera wait at the same time,
 *    more fail at once with "agent busy";
 *  - the session lock is released while waiting, so the page's other
 *    requests (status dots, polls) are not queued behind it.
 */
const AGENT_DOWN_SEC     = 15;
const AGENT_MAX_PARALLEL = 4;

function agent(string $method, string $path, ?array $body = null, ?int $timeout = null): array
{
    $url  = rtrim(cam()['url'], '/');
    $get  = $method === 'GET';
    $timeout ??= $get ? 8 : 20;
    $key  = substr(md5($url), 0, 12);
    $down = cache_dir() . "/agent-down-$key";
    if ($get && ($t = @filemtime($down)) && time() - $t < AGENT_DOWN_SEC) {
        clearstatcache(true, $down);
        return ['_error' => 'Agent offline (no answer ' . (time() - $t) . ' s ago, next try in '
            . (AGENT_DOWN_SEC - (time() - $t)) . ' s)', '_code' => 0];
    }
    $slot = $get ? agent_slot($key) : null;
    if ($get && $slot === false) {
        return ['_error' => 'Agent busy (' . AGENT_MAX_PARALLEL . ' requests already waiting for it)', '_code' => 0];
    }
    $reopen = false;
    if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
        session_write_close();
        $reopen = true;
    }
    try {
        $res = http_json($method, $url . $path, $body, ['Authorization: Bearer ' . cam()['token']], $timeout);
    } finally {
        if ($slot) {
            flock($slot, LOCK_UN);
            fclose($slot);
        }
        if ($reopen && !headers_sent()) {
            @session_start();
        }
    }
    if (($res['_code'] ?? 0) === 0 && isset($res['_error'])) {
        @touch($down);   // no answer: the next GETs fail fast for a while
    } elseif (is_file($down)) {
        @unlink($down);
    }
    return $res;
}

/**
 * Send one of the agent's pictures (/preview ...) to the browser without
 * handing out the token. Same rules as agent(): no session lock while waiting,
 * fail fast while the agent is down, at most AGENT_MAX_PARALLEL waits.
 */
function agent_image(string $path, int $timeout = 8): void
{
    session_release();
    $url  = rtrim(cam()['url'], '/');
    $key  = substr(md5($url), 0, 12);
    $down = cache_dir() . "/agent-down-$key";
    $fail = function (string $why): void {
        http_response_code(502);
        header('Content-Type: text/plain');
        header('Cache-Control: no-store');
        exit($why);
    };
    if (($t = @filemtime($down)) && time() - $t < AGENT_DOWN_SEC) {
        $fail('agent offline');
    }
    $slot = agent_slot($key);
    if ($slot === false) {
        $fail('agent busy');
    }
    $ch = curl_init($url . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . cam()['token']],
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $conn = (float) curl_getinfo($ch, CURLINFO_CONNECT_TIME);
    curl_close($ch);
    if ($slot) {
        flock($slot, LOCK_UN);
        fclose($slot);
    }
    if ($code === 0 && $conn <= 0) {
        @touch($down);   // could not even connect (a slow picture grab is no outage)
    } elseif ($code > 0 && is_file($down)) {
        @unlink($down);  // it answered: up again (a timeout after connecting proves nothing)
    }
    if ($body === false || $code !== 200 || !preg_match('#^image/(jpeg|png|webp)#', $type, $m)) {
        $fail('preview unavailable');
    }
    header('Content-Type: image/' . $m[1]);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo $body;
    exit;
}

/** Why the camera's agent is known to be down right now (fail-fast marker), or null. */
function agent_down_reason(): ?string
{
    $key  = substr(md5(rtrim(cam()['url'], '/')), 0, 12);
    $t    = @filemtime(cache_dir() . "/agent-down-$key");
    return ($t && time() - $t < AGENT_DOWN_SEC) ? 'agent offline' : null;
}

/** A free waiting slot for this agent (flock), false if all are taken. */
function agent_slot(string $key)
{
    for ($i = 0; $i < AGENT_MAX_PARALLEL; $i++) {
        $f = @fopen(cache_dir() . "/agent-slot-$key-$i", 'c');
        if ($f && flock($f, LOCK_EX | LOCK_NB)) {
            return $f;
        }
        if ($f) {
            fclose($f);
        }
    }
    return false;
}

/** Long agent call (deploys, installs): keep PHP alive even if the browser leaves. */
function agent_long(string $method, string $path, ?array $body = null): array
{
    ignore_user_abort(true);
    @set_time_limit(260);
    return agent($method, $path, $body, 240);
}

/** The error of an agent reply, or null if it succeeded. */
function agent_error(array $res): ?string
{
    if (isset($res['_error'])) {
        return (string) $res['_error'];
    }
    $code = (int) ($res['_code'] ?? 200);
    // the agent answers a wrong token with 401; its own 403s ("chat bridge
    // is off", ...) carry a reason and are shown as they are
    $why = (string) ($res['error'] ?? '');
    if ($code === 401 || ($code === 403 && ($why === '' || $why === 'unauthorized'))) {
        return "the agent rejected the panel's token (HTTP $code) — agent.token must equal \"token\" in the agent's config.json";
    }
    if (isset($res['error']) && $res['error'] !== '') {
        return (string) $res['error'];
    }
    if ($code >= 400) {
        return 'HTTP ' . $code;
    }
    return null;
}

/**
 * The player on air, from /status: the agent's "following" (a name), else the
 * client's own report -- unless that is only a slot number (what "follow" was
 * given), which is no name to show or count.
 */
function status_following(array $status): string
{
    $f = trim((string) ($status['following'] ?? ''));
    if ($f === '') {
        $t = is_array($status['telemetry'] ?? null) ? $status['telemetry'] : [];
        $f = trim((string) ($t['following'] ?? ''));
    }
    return ctype_digit($f) ? '' : $f;
}

/** Strip the internal _code/_error keys before passing an agent reply to JS. */
function agent_clean(array $res): array
{
    if ($e = agent_error($res)) {
        $res['error'] = $e;   // keep the reason visible to the page (incl. a token mismatch)
    }
    unset($res['_code'], $res['_error']);
    return $res;
}

function overlay_url(?int $serverId): string
{
    $tpl = (string) cfg('servers.overlay_template', '');
    return ($serverId && $tpl) ? str_replace('{id}', (string)$serverId, $tpl) : '';
}

/**
 * Switch the stream to a server. Uses /start if ET isn't running yet,
 * otherwise /switch (seamless). Records state + history.
 */
function do_switch(string $addr, ?int $serverId, string $mode, ?int $eventId = null, int $holdUntil = 0): array
{
    $status = agent('GET', '/status');
    if ($err = agent_error($status)) {
        activity("switch FAILED -> $addr: agent: $err", 'error');
        return $status;
    }
    $ep = empty($status['et_running']) ? '/start' : '/switch';

    // /start and /switch may take up to 3 minutes (agent README)
    $res = agent_long('POST', $ep, [
        'servers'     => [$addr],
        'password'    => server_password($addr),   // '' = no password (clears the previous one)
        'overlay_url' => overlay_url($serverId),
    ]);

    if (!empty($res['ok'])) {
        $st = state_get();
        $st['mode']        = $mode;
        $st['server_id']   = $serverId;
        $st['server_addr'] = (string) ($res['server'] ?? $addr);
        $st['event_id']    = $eventId;
        $st['hold_until']  = $holdUntil;
        $st['last_switch'] = time();
        $st['history']     = array_slice(
            array_values(array_unique(array_merge([$st['server_addr']], $st['history'] ?? []))),
            0, max(1, (int) cfg('automation.history_size', 5))
        );
        state_set($st);
        activity("switch[$mode] -> $addr (id=" . ($serverId ?? '-') . ") via $ep by " . actor());
    } else {
        activity("switch FAILED -> $addr: " . (agent_error($res) ?? 'unknown'), 'error');
    }
    return $res;
}
