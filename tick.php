<?php
/**
 * WolfTV Panel — automation tick (run every minute via cron):
 *   * * * * * php /path/to/wolftv-panel/tick.php
 *
 * Priority: active event > manual hold > N-hour rotation.
 */
require __DIR__ . '/inc/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit('cli only');
}

$now = time();
$st  = state_get();

// stopped = automation fully paused (Control → Stop broadcast)
if (($st['mode'] ?? '') === 'stopped') {
    exit;
}

// 1) event active?
$ev = event_active($now);
if ($ev) {
    if ($st['event_id'] !== $ev['id'] || $st['server_addr'] !== $ev['addr']) {
        activity('tick: event "' . $ev['title'] . '" -> ' . $ev['addr']);
        do_switch($ev['addr'], $ev['server_id'] ? (int)$ev['server_id'] : null, 'event', $ev['id']);
    }
    exit;
}

// 2) event just ended? -> back to rotation immediately
if ($st['mode'] === 'event') {
    $s = pick_rotation_server($st);
    if ($s) {
        activity('tick: event over -> rotation ' . $s['addr']);
        do_switch($s['addr'], (int)$s['id'], 'rotation');
    }
    exit;
}

// 3) manual hold expired?
if ($st['mode'] === 'manual') {
    if ($now < (int)$st['hold_until']) {
        exit;
    }
    $s = pick_rotation_server($st);
    if ($s) {
        activity('tick: manual hold expired -> rotation ' . $s['addr']);
        do_switch($s['addr'], (int)$s['id'], 'rotation');
    }
    exit;
}

// 4) rotation due?
$due = (int)$st['last_switch'] + (int) cfg('automation.rotation_hours', 12) * 3600;
if ($now >= $due) {
    $s = pick_rotation_server($st);
    if ($s) {
        activity('tick: rotation -> ' . $s['addr']);
        do_switch($s['addr'], (int)$s['id'], 'rotation');
    } else {
        activity('tick: rotation due but pool empty', 'warn');
    }
    exit;
}

// 5) idle — just probe the agent so we log outages
$status = agent('GET', '/status');
if (isset($status['_error'])) {
    activity('tick: agent unreachable: ' . $status['_error'], 'warn');
}
