<?php
/**
 * WolfTV Panel — automation tick (run every minute via cron):
 *   * * * * * php /path/to/wolftv-panel/tick.php
 *
 * Priority: active event > manual hold > N-hour rotation.
 *
 * Several cameras (Settings -> Cameras): this run does the shared work
 * (update check, pruning, nightly backup) and camera 1, and starts
 * `php tick.php --cam=N` for every other camera, so a long switch on one
 * camera never holds up another. Each camera has its own lock.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('cli only');
}

require __DIR__ . '/inc/bootstrap.php';

$camArg = null;
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--cam=(\d+)$/', $a, $m)) {
        $camArg = (int) $m[1];
    }
}

if ($camArg === null) {
    tick_shared();
    // the other cameras, each in its own process (or one after the other when exec is not allowed)
    $others = array_filter(cam_list(), fn($c) => $c['id'] > 1 && $c['enabled']);
    $canExec = function_exists('exec') && !in_array('exec', array_map('trim', explode(',', (string) ini_get('disable_functions'))), true);
    foreach ($others as $c) {
        if ($canExec) {
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --cam=' . (int) $c['id'] . ' > /dev/null 2>&1 &');
        }
    }
    tick_camera(1);
    if (!$canExec) {
        foreach ($others as $c) {
            tick_camera((int) $c['id']);
        }
    }
    exit(0);
}
$c = cam_list()[$camArg] ?? null;
if ($c && $c['enabled']) {
    tick_camera($camArg);
}
exit(0);

/** Once a minute, for the whole panel. */
function tick_shared(): void
{
    // panel update check (every 6 h; logs once when a new release appears)
    try {
        update_check(true);
    } catch (Throwable $e) {
    }
    if ((int) date('i') === 17) {
        chat_prune();   // web chat log older than 30 days, stale rate-limit stamps
        try {
            q('DELETE FROM activity_log WHERE created_at < (NOW() - INTERVAL 90 DAY)');
        } catch (Throwable $e) {
        }
        if ((int) date('G') === 4) {
            try {
                stats_prune();
            } catch (Throwable $e) {
            }
        }
    }

    // nightly backup (Backup page), from 04:27 when switched on
    try {
        backup_tick();
    } catch (Throwable $e) {
        error_log('wolftv backup: ' . $e->getMessage());
    }
}

/** One camera's tick: statistics, events, hold, rotation, vote, agent probe. */
function tick_camera(int $id): void
{
    cam_set($id);
    // One tick per camera at a time: a /start or /switch can take minutes, longer
    // than the cron interval, and two overlapping ticks would switch twice.
    $lock = fopen(cache_dir() . ($id === 1 ? '/tick.lock' : "/tick-cam$id.lock"), 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        return;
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
        return;
    }


    // 1) event active?
    $ev = event_active($now);
    if ($ev) {
        $evId = (int) $ev['id'];
        if ($st['mode'] !== 'event' || (int)$st['event_id'] !== $evId || $st['server_addr'] !== $ev['addr']) {
            activity('tick: event "' . $ev['title'] . '" -> ' . $ev['addr']);
            do_switch($ev['addr'], $ev['server_id'] ? (int)$ev['server_id'] : null, 'event', $evId);
        }
        return;
    }

    // 2) event just ended? -> back to rotation immediately
    if ($st['mode'] === 'event') {
        rotate($st, 'event over');
        return;
    }

    // 3) manual hold expired?
    if ($st['mode'] === 'manual') {
        if ($now >= (int)$st['hold_until']) {
            rotate($st, 'manual hold expired');
        }
        return;
    }

    // 4) rotation due?
    $due = (int)$st['last_switch'] + (int) cfg('automation.rotation_hours', 12) * 3600;
    if (vote_tick($st, $now, $due)) {   // viewers choose the next server (Rotation page)
        return;
    }
    if ($now >= $due) {
        rotate($st, 'rotation due');
        return;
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
