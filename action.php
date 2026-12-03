<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();

/* system monitor proxy (GET, for the dashboard widget) */
if (($_GET['ajax'] ?? '') === 'system') {
    json_out(agent_clean(agent('GET', '/system')));
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('index.php');
}
require_role('operator');
csrf_check();

$do = (string) ($_POST['do'] ?? '');

switch ($do) {
    case 'switch_manual':
        $addr = trim((string)($_POST['addr'] ?? ''));
        if (!valid_addr($addr)) {
            activity('manual switch rejected (bad addr): ' . mb_substr($addr, 0, 120), 'warn');
            flash('error', 'Not a valid server address (ip:port): ' . $addr);
            break;
        }
        $sid  = (int)($_POST['server_id'] ?? 0) ?: null;
        $hold = time() + (int) cfg('automation.manual_hold_minutes', 120) * 60;
        $res  = do_switch($addr, $sid, 'manual', null, $hold);
        if ($err = agent_error($res)) {
            flash('error', "Switch to $addr failed: $err");
        } else {
            flash('ok', "Now watching $addr — held for " . fmt_duration($hold - time()) . '.');
        }
        break;

    case 'rotate_now':
        $s = pick_rotation_server(state_get());
        if (!$s) {
            activity('rotate now: pool empty', 'warn');
            flash('warn', 'Rotation pool is empty' . (servers_error() ? ': ' . servers_error() : '') . '.');
            break;
        }
        $res = do_switch($s['addr'], isset($s['id']) ? (int)$s['id'] : null, 'rotation');
        if ($err = agent_error($res)) {
            flash('error', 'Rotation to ' . $s['addr'] . " failed: $err");
        } else {
            flash('ok', 'Rotated to ' . $s['addr'] . '.');
        }
        break;

    case 'stop':
        $res = agent_long('POST', '/stop', []);
        // pause the automation even if the agent could not be reached, so the
        // cron does not start the broadcast again behind the operator's back
        $st = state_get();
        $st['mode'] = 'stopped';
        state_set($st);
        activity('broadcast stopped by ' . actor());
        if ($err = agent_error($res)) {
            flash('error', "Automation paused, but the agent did not confirm the stop: $err");
        } else {
            flash('ok', 'Broadcast stopped. Automation is paused until the next switch.');
        }
        break;

    case 'exec':
        $line = trim((string)($_POST['line'] ?? ''));
        if ($line === '' || mb_strlen($line) > 250 || preg_match('/[\x00-\x1f]/', $line)) {
            flash('error', 'Console command is empty, too long or contains control characters.');
            break;
        }
        $res = agent('POST', '/exec', ['line' => $line]);
        activity('exec by ' . actor() . ': ' . $line);
        if ($err = agent_error($res)) {
            flash('error', "Command not sent: $err");
        } else {
            flash('ok', 'Sent: ' . $line);
        }
        break;

    default:
        flash('error', 'Unknown action.');
}

redirect('index.php');
