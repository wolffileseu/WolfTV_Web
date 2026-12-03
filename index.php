<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();

$st     = state_get();
$status = agent('GET', '/status');
$now    = time();
$ev     = event_active($now);
$agentErr  = agent_error($status);
$agentDown = $agentErr !== null;

page_head('Control');

/* ---------- on-air state ---------- */
$streaming = !empty($status['streaming']);
echo '<div class="card">';
echo '<h2>Broadcast</h2>';
echo '<div class="btnrow bcast-head">';
echo '<div class="btnrow bcast-status">';
if ($agentDown) {
    echo '<span class="onair idle"><span class="dot off"></span>Agent offline</span>';
} elseif ($streaming) {
    echo '<span class="onair live"><span class="dot live"></span>On air</span>';
} elseif (($status['obs_enabled'] ?? true) === false && !empty($status['et_running'])) {
    echo '<span class="onair idle" title="obs_enabled is false in the agent config: ET runs, nothing is streamed"><span class="dot on"></span>ET only — no OBS</span>';
} else {
    echo '<span class="onair idle"><span class="dot off"></span>Off air</span>';
}
$modeBadge = ['event' => ' on', 'stopped' => ' err', 'manual' => ' warn'][$st['mode']] ?? '';
echo '<span class="badge' . $modeBadge . '">' . h(strtoupper((string)$st['mode'])) . '</span>';
$onAir = (string) ($status['server'] ?? '') ?: (string) $st['server_addr'];
echo '<span class="mono dim">' . h($onAir ?: 'no server') . '</span>';
if ($st['mode'] === 'manual' && $st['hold_until'] > $now) {
    echo '<span class="dim">hold ' . h(fmt_duration((int)$st['hold_until'] - $now)) . '</span>';
} elseif ($st['mode'] === 'rotation' && $st['last_switch']) {
    $due = (int)$st['last_switch'] + (int) cfg('automation.rotation_hours', 12) * 3600;
    echo '<span class="dim">next rotation in ' . h(fmt_duration($due - $now)) . '</span>';
} elseif ($st['mode'] === 'stopped') {
    echo '<span class="dim">automation paused — “Rotate now” or a manual switch resumes it</span>';
}
if ($ev) {
    echo '<span class="onair live">EVENT · ' . h($ev['title']) . '</span>';
}
echo '</div>';

if (role_at_least('operator')) {
    echo '<div class="btnrow bcast-actions">';
    echo '<form method="post" action="action.php">' . csrf_field()
       . '<input type="hidden" name="do" value="rotate_now"><button class="sec">Rotate now</button></form>';
    echo '<form method="post" action="action.php" onsubmit="return confirm(\'Stop the broadcast and pause the automation?\')">' . csrf_field()
       . '<input type="hidden" name="do" value="stop"><button class="danger">Stop broadcast</button></form>';
    echo '</div>';
}
echo '</div>';

/* ---------- status strip ---------- */
if ($agentDown) {
    echo '<p class="err">Agent: ' . h($agentErr) . '</p>';
} else {
    $t = is_array($status['telemetry'] ?? null) ? $status['telemetry'] : [];
    $dot = fn(bool $v) => '<span class="dot ' . ($v ? 'on' : 'off') . '"></span>';
    echo '<div class="statusgrid">';
    $cell = function ($k, $v) { echo '<div class="stat"><div class="k">' . h($k) . '</div><div class="v">' . $v . '</div></div>'; };
    $et = !empty($status['et_running']);
    $cell('ET client',  $dot($et) . ($et ? (!empty($status['adopted']) ? 'running (adopted)' : 'running') : 'stopped'));
    if (($status['obs_enabled'] ?? true) === false) {
        $cell('OBS',    '<span class="dim" title="obs_enabled false in the agent config">disabled</span>');
    } else {
        $cell('OBS',    $dot(!empty($status['obs_up'])) . (!empty($status['obs_up']) ? 'up' : 'down'));
    }
    $cell('Pipeline',   $dot(!empty($status['pipeline'])) . (!empty($status['pipeline']) ? 'linked' : 'none'));
    $cell('Watchdog',   $dot(!empty($status['watchdog'])) . (!empty($status['watchdog']) ? 'armed' : 'off'));
    $cell('Map',        '<span class="mono">' . h((string)($t['map'] ?? '-')) . '</span>');
    $following = status_following($status) ?: '-';
    $cell('Following',  et_color($following));

    // sound
    $aud = $status['audio'] ?? null;
    if (is_array($aud) && isset($aud['device_ok']) && !$aud['device_ok']) {
        $sound = '<span class="err">wrong device</span>';
    } elseif (is_array($aud) && !empty($aud['monitor'])) {
        $db = isset($aud['db']) && $aud['db'] > -120 ? ' <span class="dim mono">' . h(number_format((float) $aud['db'], 1)) . ' dB</span>' : '';
        $sound = !empty($aud['ok']) ? '<span class="ok">signal</span>' . $db
               : '<span class="err">silent ' . (int)($aud['silent_sec'] ?? 0) . 's</span>';
    } else {
        $sound = '<span class="dim">off</span>';
    }
    $cell('Audio', $sound);
    $cell('Uptime', '<span class="mono">' . h(fmt_duration((int)($status['uptime_sec'] ?? 0))) . '</span>');
    echo '</div>';

    // agent notices: stale snapshot, available update, recent crash
    $notes = [];
    if (!empty($status['stale'])) {
        $notes[] = '<span class="warn">status is a cached snapshot (' . (int)($status['stale_sec'] ?? 0) . 's old) — the agent is busy</span>';
    }
    $upd = $status['update'] ?? null;
    if (is_array($upd) && !empty($upd['available'])) {
        $link = role_at_least('admin') ? ' — <a href="maintenance.php">install</a>' : '';
        $notes[] = '<span class="warn">agent update available: ' . h((string)($upd['latest'] ?? '')) . '</span>' . $link;
    }
    $crash = $status['last_crash'] ?? null;
    if (is_array($crash) && !empty($crash['time'])) {
        $ct = is_numeric($crash['time']) ? (int)$crash['time'] : (int) strtotime((string)$crash['time']);
        if ($ct > $now - 86400) {
            $notes[] = '<span class="err">agent recovered from a crash in ' . h((string)($crash['subsystem'] ?? '?'))
                     . ' ' . h(fmt_duration($now - $ct)) . ' ago</span>';
        }
    }
    $ver = (string) ($status['agent_version'] ?? '');
    echo '<p class="dim" style="margin:0;font-size:12px">'
       . ($ver !== '' ? 'agent <span class="mono">' . h($ver) . '</span>' : '')
       . (!empty($status['client_version']) ? ' · client <span class="mono">' . h((string)$status['client_version']) . '</span>' : '')
       . ($notes ? ' · ' . implode(' · ', $notes) : '')
       . '</p>';
}
echo '</div>';

/* ---------- system monitor (populated via /system if the agent supports it) ---------- */
echo '<div class="card" id="sysmon" style="display:none"><h2>System</h2><div class="statusgrid" id="sysgrid"></div></div>';

/* ---------- manual + console ---------- */
if (role_at_least('operator')) {
    echo '<div class="grid cols-2">';

    echo '<div class="card"><h2>Manual switch</h2>';
    echo '<form method="post" action="action.php" class="btnrow">' . csrf_field();
    echo '<input type="hidden" name="do" value="switch_manual">';
    echo '<input name="addr" placeholder="ip:port" required pattern="[A-Za-z0-9.\-]+:[0-9]{1,5}" style="flex:1">';
    echo '<input name="server_password" type="password" autocomplete="new-password" maxlength="64" placeholder="password (if any)" style="flex:1;min-width:120px">';
    echo '<button>Watch (' . h(fmt_duration((int) cfg('automation.manual_hold_minutes', 120) * 60)) . ')</button></form>';
    echo '<p class="dim" style="margin:10px 0 0">A password is stored for that server (also for events, rotation and vote) — '
       . '<a href="rotation.php#passwords">Rotation → Server passwords</a>.</p></div>';

    echo '<div class="card"><h2>Client console</h2>';
    echo '<form method="post" action="action.php" class="btnrow">' . csrf_field();
    echo '<input type="hidden" name="do" value="exec">';
    echo '<input name="line" maxlength="250" placeholder="follownext · say hi · cl_wtvEventScan 1" required style="flex:1">';
    echo '<button class="sec">Send</button></form>';
    echo '<p class="dim" style="margin:10px 0 0">Sends a console command to the ET client over the pipeline.</p></div>';

    echo '</div>';
}

/* ---------- server pool ---------- */
echo '<div class="card"><h2>Server pool</h2>';
$pool = pool_servers();
if (!$pool) {
    $why = servers_error();
    echo '<p class="dim">No eligible servers'
       . ($why ? ': <span class="err">' . h($why) . '</span>' : ' (none online with ≥ '
           . (int) cfg('automation.min_players', 1) . ' players' . (whitelist_enabled() ? ' on the whitelist' : '') . ')')
       . '. Check the endpoint in Settings.</p>';
} else {
    usort($pool, fn($a, $b) => ($b['current_players'] ?? 0) <=> ($a['current_players'] ?? 0));
    echo '<table><thead><tr><th>Server</th><th>Map</th><th>Players</th><th>Mod</th><th></th></tr></thead><tbody>';
    foreach (array_slice($pool, 0, 30) as $s) {
        $isCur = $s['addr'] === $onAir;
        echo '<tr' . ($isCur ? ' class="hl"' : '') . '><td>' . server_name_html($s)
           . ' <span class="dim mono">' . h($s['addr']) . '</span></td>';
        echo '<td class="mono">' . h((string)($s['current_map'] ?? '-')) . '</td>';
        echo '<td class="mono">' . (int)($s['current_players'] ?? 0) . '/' . (int)($s['max_players'] ?? 0) . '</td>';
        echo '<td class="mono">' . h((string)($s['mod_name'] ?? '-')) . '</td>';
        echo '<td>';
        if ($isCur) {
            echo '<span class="badge on">on air</span>';
        } elseif (role_at_least('operator')) {
            echo '<form method="post" action="action.php">' . csrf_field()
               . '<input type="hidden" name="do" value="switch_manual">'
               . '<input type="hidden" name="addr" value="' . h($s['addr']) . '">'
               . '<input type="hidden" name="server_id" value="' . (int)($s['id'] ?? 0) . '">'
               . '<button class="sec">Watch</button></form>';
        }
        echo '</td></tr>';
    }
    echo '</tbody></table>';
}
echo '</div>';

/* ---------- recent panel activity ---------- */
echo '<div class="card"><h2>Recent activity</h2>';
$act = activity_recent(12);
if (!$act) {
    echo '<p class="dim">Nothing yet.</p>';
} else {
    echo '<table><tbody>';
    foreach ($act as $a) {
        $cls = $a['level'] === 'error' ? 'err' : ($a['level'] === 'warn' ? 'warn' : '');
        echo '<tr><td class="mono dim" style="width:170px">' . h($a['created_at']) . '</td>'
           . '<td class="' . $cls . '">' . h($a['message']) . '</td></tr>';
    }
    echo '</tbody></table>';
}
echo '</div>';
?>
<script>
/* system monitor — only shows if the agent exposes /system */
(async function(){
  const d = await getJSON('action.php?ajax=system');
  if (!d || d.error) return;
  const g = document.getElementById('sysgrid');
  const n = v => (typeof v === 'number' && isFinite(v)) ? v : null;
  const meter = p => `<div class="meter${p>85?' hot':''}"><span style="width:${Math.min(100,Math.max(0,p))}%"></span></div>`;
  const cell = (k,v) => `<div class="stat"><div class="k">${esc(k)}</div><div class="v mono">${v}</div></div>`;
  const pct = (k,v) => n(v) === null ? '' : cell(k, v.toFixed(0)+'%'+meter(v));
  let html = '';
  html += pct('CPU', d.cpu_percent);
  html += pct('Memory', d.mem_percent);
  html += pct('Disk', d.disk_percent);
  // one cell, so the values don't leave a hole in a two-column grid
  if (n(d.net_rx_mbps) !== null || n(d.net_tx_mbps) !== null) {
    html += cell('Network', '↓'+(d.net_rx_mbps||0).toFixed(1)+' ↑'+(d.net_tx_mbps||0).toFixed(1)+' Mb/s');
  }
  // GPU: the encoder figure is what limits concurrent streams, not the cores
  const gpu = d.gpu;
  if (gpu && gpu.present) {
    html += pct('GPU', gpu.util_percent);
    html += pct('GPU encoder', gpu.encoder_percent);
    if (n(gpu.mem_total_mb) && n(gpu.mem_used_mb) !== null) html += pct('GPU memory', gpu.mem_used_mb / gpu.mem_total_mb * 100);
    if (n(gpu.temp_c)) html += cell('GPU temp', gpu.temp_c.toFixed(0)+' °C');
  }
  if (html) { g.innerHTML = html; document.getElementById('sysmon').style.display = ''; }
})();
</script>
<?php
page_foot();
