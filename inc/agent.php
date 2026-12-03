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
        CURLOPT_CONNECTTIMEOUT => 8,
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
 */
function agent(string $method, string $path, ?array $body = null, int $timeout = 20): array
{
    return http_json(
        $method,
        rtrim(cam()['url'], '/') . $path,
        $body,
        ['Authorization: Bearer ' . cam()['token']],
        $timeout
    );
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
