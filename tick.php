<?php
/**
 * WolfTV Panel — automation tick (run every minute via cron):
 *   * * * * * php /path/to/wolftv-panel/tick.php
 *
 * Priority: active event > manual hold > N-hour rotation.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('cli only');
}

require __DIR__ . '/inc/bootstrap.php';

// One tick at a time: a /start or /switch can take minutes, longer than the
// cron interval, and two overlapping ticks would switch twice.
$lock = fopen(cache_dir() . '/tick.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}

// panel update check (every 6 h; logs once when a new release appears)
try {
    update_check(true);
} catch (Throwable $e) {
}
if ((int) date('i') === 17) {
    chat_prune();   // web chat log older than 30 days, stale rate-limit stamps
    if ((int) date('G') === 4) {
        try {
            stats_prune();
        } catch (Throwable $e) {
        }
    }
}

// nightly backup (System -> Backup), 04:27 when switched on
try {
    backup_tick();
} catch (Throwable $e) {
    error_log('wolftv backup: ' . $e->getMessage());
}

$now = time();
$st  = state_get();

// statistics: one sample a minute, also while stopped (shows the off time)
try {
    stats_record($now);
} catch (Throwable $e) {
    error_log('wolftv stats: ' . $e->getMessage());
}

// stopped = automation fully paused (Control → Stop broadcast)
if ($st['mode'] === 'stopped') {
    exit(0);
}

/** Switch to a rotation server, or log why not. */
function rotate(array $st, string $why): void
{
    $s = pick_rotation_server($st);
    if (!$s) {
        // retried every minute: log it at most every 30 minutes
        if (time() - (int) setting_get('tick.pool_warned', '0') >= 1800) {
            $err = servers_error();
            activity("tick: $why, but the rotation pool is empty" . ($err ? " ($err)" : ''), 'warn');
            setting_set('tick.pool_warned', (string) time());
        }
        return;
    }
    activity("tick: $why -> rotation " . $s['addr']);
    do_switch($s['addr'], isset($s['id']) ? (int)$s['id'] : null, 'rotation');
}

// 1) event active?
$ev = event_active($now);
if ($ev) {
    $evId = (int) $ev['id'];
    if ($st['mode'] !== 'event' || (int)$st['event_id'] !== $evId || $st['server_addr'] !== $ev['addr']) {
        activity('tick: event "' . $ev['title'] . '" -> ' . $ev['addr']);
        do_switch($ev['addr'], $ev['server_id'] ? (int)$ev['server_id'] : null, 'event', $evId);
    }
    exit(0);
}

// 2) event just ended? -> back to rotation immediately
if ($st['mode'] === 'event') {
    rotate($st, 'event over');
    exit(0);
}

// 3) manual hold expired?
if ($st['mode'] === 'manual') {
    if ($now >= (int)$st['hold_until']) {
        rotate($st, 'manual hold expired');
    }
    exit(0);
}

// 4) rotation due?
$due = (int)$st['last_switch'] + (int) cfg('automation.rotation_hours', 12) * 3600;
if (vote_tick($st, $now, $due)) {   // viewers choose the next server (Rotation page)
    exit(0);
}
if ($now >= $due) {
    rotate($st, 'rotation due');
    exit(0);
}

// 5) idle — just probe the agent so we log outages (once per outage, not every minute)
$status = agent('GET', '/status');
$wasDown = setting_get('tick.agent_down', '0') === '1';
if ($err = agent_error($status)) {
    if (!$wasDown) {
        activity('tick: agent unreachable: ' . $err, 'warn');
        setting_set('tick.agent_down', '1');
    }
} elseif ($wasDown) {
    activity('tick: agent reachable again');
    setting_set('tick.agent_down', '0');
}
