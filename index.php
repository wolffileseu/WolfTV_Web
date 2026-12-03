<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();

$st     = state_get();
$status = agent('GET', '/status');
$now    = time();
$ev     = event_active($now);

page_head('Control');

/* ---------- on-air state ---------- */
$streaming = !empty($status['streaming']);
echo '<div class="card">';
echo '<h2>Broadcast</h2>';
echo '<div class="btnrow bcast-head">';
echo '<div class="btnrow bcast-status">';
if ($streaming) {
    echo '<span class="onair live"><span class="dot live"></span>On air</span>';
} else {
    echo '<span class="onair idle"><span class="dot off"></span>Off air</span>';
}
$modeBadge = $st['mode'] === 'event' ? ' on' : '';
echo '<span class="badge' . $modeBadge . '">' . h(strtoupper($st['mode'])) . '</span>';
echo '<span class="mono dim">' . h($st['server_addr'] ?: 'no server') . '</span>';
if ($st['mode'] === 'manual' && $st['hold_until'] > $now) {
    echo '<span class="dim">hold ' . (int)ceil(($st['hold_until'] - $now) / 60) . ' min</span>';
}
if ($ev) {
    echo '<span class="onair live">EVENT · ' . h($ev['title']) . '</span>';
}
echo '</div>';

if (role_at_least('operator')) {
    echo '<div class="btnrow bcast-actions">';
    echo '<form method="post" action="action.php">' . csrf_field()
       . '<input type="hidden" name="do" value="rotate_now"><button class="sec">Rotate now</button></form>';
    echo '<form method="post" action="action.php" onsubmit="return confirm(\'Stop the broadcast?\')">' . csrf_field()
       . '<input type="hidden" name="do" value="stop"><button class="danger">Stop broadcast</button></form>';
    echo '</div>';
}
echo '</div>';

/* ---------- status strip ---------- */
if (isset($status['_error'])) {
    echo '<p class="err">Agent unreachable: ' . h($status['_error']) . '</p>';
} else {
    $t = $status['telemetry'] ?? [];
    $dot = fn(bool $v) => '<span class="dot ' . ($v ? 'on' : 'off') . '"></span>';
    echo '<div class="statusgrid">';
    $cell = function ($k, $v) { echo '<div class="stat"><div class="k">' . h($k) . '</div><div class="v">' . $v . '</div></div>'; };
    $cell('ET client',  $dot(!empty($status['et_running'])) . (!empty($status['et_running']) ? 'running' : 'stopped'));
    $cell('OBS',        $dot(!empty($status['obs_up'])) . (!empty($status['obs_up']) ? 'up' : 'down'));
    $cell('Pipeline',   $dot(!empty($status['pipeline'])) . (!empty($status['pipeline']) ? 'linked' : 'none'));
    $cell('Watchdog',   $dot(!empty($status['watchdog'])) . (!empty($status['watchdog']) ? 'armed' : 'off'));
    $cell('Map',        '<span class="mono">' . h($t['map'] ?? '-') . '</span>');
    $cell('Following',  '<span class="mono">' . h($status['following'] ?: ($t['following'] ?? '-')) . '</span>');

    // sound
    $aud = $status['audio'] ?? null;
    if (is_array($aud) && isset($aud['device_ok']) && !$aud['device_ok']) {
        $sound = '<span class="err">wrong device</span>';
    } elseif (is_array($aud) && !empty($aud['monitor'])) {
        $sound = !empty($aud['ok']) ? '<span class="ok">signal</span>'
               : '<span class="err">silent ' . (int)($aud['silent_sec'] ?? 0) . 's</span>';
    } else {
        $sound = '<span class="dim">off</span>';
    }
    $cell('Audio', $sound);
    $cell('Uptime', '<span class="mono">' . gmdate('H:i:s', (int)($status['uptime_sec'] ?? 0)) . '</span>');
    echo '</div>';
}

/* ---------- system monitor (populated via /system if the agent supports it) ---------- */
echo '<div class="card" id="sysmon" style="display:none"><h2>System</h2><div class="statusgrid" id="sysgrid"></div></div>';

/* ---------- manual + console ---------- */
if (role_at_least('operator')) {
    echo '<div class="grid cols-2">';

    echo '<div class="card"><h2>Manual switch</h2>';
    echo '<form method="post" action="action.php" class="btnrow">' . csrf_field();
    echo '<input type="hidden" name="do" value="switch_manual">';
    echo '<input name="addr" placeholder="ip:port" required style="flex:1">';
    echo '<button>Watch (' . (int) cfg('automation.manual_hold_minutes', 120) . ' min)</button></form></div>';

    echo '<div class="card"><h2>Client console</h2>';
    echo '<form method="post" action="action.php" class="btnrow">' . csrf_field();
    echo '<input type="hidden" name="do" value="exec">';
    echo '<input name="line" placeholder="follownext · say hi · cl_wtvEventScan 1" required style="flex:1">';
    echo '<button class="sec">Send</button></form>';
    echo '<p class="dim" style="margin:10px 0 0">Sends a console command to the ET client over the pipeline.</p></div>';

    echo '</div>';
}

/* ---------- server pool ---------- */
echo '<div class="card"><h2>Server pool</h2>';
$pool = pool_servers();
if (!$pool) {
    echo '<p class="dim">No eligible servers. Check the endpoint in Settings.</p>';
} else {
    usort($pool, fn($a, $b) => ($b['current_players'] ?? 0) <=> ($a['current_players'] ?? 0));
    echo '<table><thead><tr><th>Server</th><th>Map</th><th>Players</th><th>Mod</th><th></th></tr></thead><tbody>';
    foreach (array_slice($pool, 0, 30) as $s) {
        echo '<tr><td>' . ($s['hostname_html'] ?? h($s['hostname_clean'] ?? $s['addr']))
           . ' <span class="dim mono">' . h($s['addr']) . '</span></td>';
        echo '<td class="mono">' . h($s['current_map'] ?? '-') . '</td>';
        echo '<td class="mono">' . (int)($s['current_players'] ?? 0) . '/' . (int)($s['max_players'] ?? 0) . '</td>';
        echo '<td class="mono">' . h($s['mod_name'] ?? '-') . '</td>';
        echo '<td>';
        if (role_at_least('operator')) {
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
?>
<script>
/* system monitor — only shows if the agent exposes /system */
(async function(){
  try{
    const r = await fetch('action.php?ajax=system');
    if(!r.ok) return;
    const d = await r.json();
    if(d._error || !d.cpu_percent === undefined) return;
    const g = document.getElementById('sysgrid');
    const meter = (p,hot)=>`<div class="meter${p>85?' hot':''}"><span style="width:${Math.min(100,p)}%"></span></div>`;
    const cell = (k,v)=>`<div class="stat"><div class="k">${k}</div><div class="v mono">${v}</div></div>`;
    let html='';
    if(d.cpu_percent!==undefined) html+=cell('CPU', d.cpu_percent.toFixed(0)+'%'+meter(d.cpu_percent));
    if(d.mem_percent!==undefined) html+=cell('Memory', d.mem_percent.toFixed(0)+'%'+meter(d.mem_percent));
    if(d.disk_percent!==undefined) html+=cell('Disk', d.disk_percent.toFixed(0)+'%'+meter(d.disk_percent));
    // one cell, so the values don't leave a hole in a two-column grid
    if(d.net_rx_mbps!==undefined || d.net_tx_mbps!==undefined){
      const rx = (d.net_rx_mbps||0).toFixed(1), tx = (d.net_tx_mbps||0).toFixed(1);
      html += cell('Network', '↓'+rx+' ↑'+tx+' Mb/s');
    }
    // GPU: the encoder figure is what limits concurrent streams, not the cores
    if(d.gpu && d.gpu.present){
      html += cell('GPU', d.gpu.util_percent.toFixed(0)+'%'+meter(d.gpu.util_percent));
      html += cell('GPU encoder', d.gpu.encoder_percent.toFixed(0)+'%'+meter(d.gpu.encoder_percent));
      if(d.gpu.mem_total_mb){
        const pct = d.gpu.mem_used_mb / d.gpu.mem_total_mb * 100;
        html += cell('GPU memory', pct.toFixed(0)+'%'+meter(pct));
      }
      if(d.gpu.temp_c) html += cell('GPU temp', d.gpu.temp_c.toFixed(0)+' °C');
    }
    if(html){ g.innerHTML=html; document.getElementById('sysmon').style.display=''; }
  }catch(e){}
})();
</script>
<?php
page_foot();
