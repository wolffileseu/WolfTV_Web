<?php
/** WolfTV Panel — bridge to the Go agent (HTTP). */
declare(strict_types=1);

function http_json(string $method, string $url, ?array $body = null, array $headers = [], int $timeout = 30): array
{
    $ch = curl_init($url);
    $h  = array_merge(['Content-Type: application/json', 'Accept: application/json'], $headers);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER     => $h,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $res  = curl_exec($ch);
    $err  = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($res === false) {
        return ['_error' => $err ?: 'request failed', '_code' => 0];
    }
    $j = json_decode((string)$res, true);
    return is_array($j) ? $j + ['_code' => $code] : ['_error' => 'invalid json', '_code' => $code];
}

/** Call the configured agent. */
function agent(string $method, string $path, ?array $body = null): array
{
    return http_json(
        $method,
        rtrim((string) cfg('agent.url'), '/') . $path,
        $body,
        ['Authorization: Bearer ' . cfg('agent.token')]
    );
}

/** Strip the internal _code/_error keys before passing an agent reply to JS. */
function agent_clean(array $res): array
{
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
function do_switch(string $addr, ?int $serverId, string $mode, ?string $eventId = null, int $holdUntil = 0): array
{
    $status = agent('GET', '/status');
    $ep     = empty($status['et_running']) ? '/start' : '/switch';

    $res = agent('POST', $ep, [
        'servers'     => [$addr],
        'overlay_url' => overlay_url($serverId),
    ]);

    if (!empty($res['ok'])) {
        $st = state_get();
        $st['mode']        = $mode;
        $st['server_id']   = $serverId;
        $st['server_addr'] = $addr;
        $st['event_id']    = $eventId;
        $st['hold_until']  = $holdUntil;
        $st['last_switch'] = time();
        $st['history']     = array_slice(
            array_values(array_unique(array_merge([$addr], $st['history'] ?? []))),
            0, (int) cfg('automation.history_size', 5)
        );
        state_set($st);
        activity("switch[$mode] -> $addr (id=" . ($serverId ?? '-') . ") via $ep");
    } else {
        activity("switch FAILED -> $addr: " . ($res['_error'] ?? $res['error'] ?? 'unknown'), 'error');
    }
    return $res;
}
