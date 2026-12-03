<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();

/* system monitor proxy (GET, for the dashboard widget) */
if (($_GET['ajax'] ?? '') === 'system') {
    json_out(agent_clean(agent('GET', '/system')));
}

/* on-air state of the current camera and every camera's dot (page bar, menu); every 15 s per open page */
if (($_GET['ajax'] ?? '') === 'air') {
    $one = function (int $timeout): array {
        $r = agent('GET', '/status', null, $timeout);
        if (agent_error($r)) {
            return ['state' => 'down', 'label' => 'Agent offline'];
        }
        $t = is_array($r['telemetry'] ?? null) ? $r['telemetry'] : [];
        $state = !empty($r['streaming']) ? 'live' : (!empty($r['et_running']) ? 'et' : 'off');
        return ['state' => $state,
                'label' => ['live' => 'On air', 'et' => 'ET running', 'off' => 'Off air'][$state],
                'map' => (string) ($t['map'] ?? ''), 'server' => (string) ($r['server'] ?? '')];
    };
    session_write_close();      // no session lock while the agents answer
    $out = ['cam' => cam_id(), 'cur' => $one(5), 'cams' => []];
    if (cam_multi()) {
        $keep = cam_id();
        foreach (cam_list() as $c) {
            if ($c['id'] === $keep) {
                $out['cams'][$c['id']] = $out['cur']['state'];
            } elseif (!$c['enabled']) {
                $out['cams'][$c['id']] = 'disabled';
            } else {
                cam_set($c['id']);
                $out['cams'][$c['id']] = $one(3)['state'];
            }
        }
        cam_set($keep);
    }
    json_out($out);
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
        $pw = (string) ($_POST['server_password'] ?? '');
        if ($pw !== '') {
            if ($e = server_password_error($pw)) {
                flash('error', "Server password: $e.");
                break;
            }
            server_password_set($addr, $pw);
            activity("server password stored for $addr by " . actor());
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
