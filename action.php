<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();

/* system monitor proxy (GET, for the dashboard widget) */
if (($_GET['ajax'] ?? '') === 'system') {
    json_out(agent_clean(agent('GET', '/system')));
}

require_role('operator');
csrf_check();

$do = $_POST['do'] ?? '';

switch ($do) {
    case 'switch_manual':
        $addr = trim((string)($_POST['addr'] ?? ''));
        if (!preg_match('/^[\w.\-]+:\d{2,5}$/', $addr)) {
            activity('manual switch rejected (bad addr): ' . $addr, 'warn');
            break;
        }
        $sid  = (int)($_POST['server_id'] ?? 0) ?: null;
        $hold = time() + (int) cfg('automation.manual_hold_minutes', 120) * 60;
        do_switch($addr, $sid, 'manual', null, $hold);
        break;

    case 'rotate_now':
        $s = pick_rotation_server(state_get());
        if ($s) {
            do_switch($s['addr'], (int)$s['id'], 'rotation');
        } else {
            activity('rotate now: pool empty', 'warn');
        }
        break;

    case 'stop':
        agent('POST', '/stop', []);
        $st = state_get();
        $st['mode'] = 'stopped';
        state_set($st);
        activity('broadcast stopped by ' . (current_user()['username'] ?? '?'));
        break;

    case 'exec':
        $line = trim((string)($_POST['line'] ?? ''));
        if ($line !== '') {
            agent('POST', '/exec', ['line' => $line]);
            activity('exec: ' . $line);
        }
        break;
}

header('Location: index.php');
exit;
