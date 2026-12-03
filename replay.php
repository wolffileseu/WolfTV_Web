<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();
require_role('operator');

/* ---- AJAX bridges to the agent ---- */
if (($_GET['ajax'] ?? '') === 'state') {
    json_out([
        'scene'  => agent_clean(agent('GET', '/scene')),
        'replay' => agent_clean(agent('GET', '/replay/status')),
    ]);
}
if (($_GET['ajax'] ?? '') === 'segments') {
    json_out(agent_clean(agent('GET', '/replay/segments')));
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = $_POST['do'] ?? '';
    if ($do === 'scene') {
        $s = (string)($_POST['scene'] ?? '');
        if (!in_array($s, ['live', 'replay', 'standby'], true)) {
            json_out(['error' => 'unknown scene'], 400);
        }
        $res = agent('POST', '/scene', ['scene' => $s]);
        if (!agent_error($res)) {
            activity('scene -> ' . $s . ' by ' . actor());
        }
        json_out(agent_clean($res));
    }
    if ($do === 'replay') {
        $body = ['file' => (string)($_POST['file'] ?? '')];
        if ($body['file'] === '') {
            json_out(['error' => 'no demo file'], 400);
        }
        if (($_POST['svtime'] ?? '') !== '') {
            $body['svtime'] = (int)$_POST['svtime'];
        } elseif (($_POST['offset_ms'] ?? '') !== '') {
            $body['offset_ms'] = (int)$_POST['offset_ms'];
        }
        foreach (['pre_sec', 'post_sec', 'speed'] as $k) {
            if (($_POST[$k] ?? '') !== '') {
                $body[$k] = $k === 'speed' ? (float)$_POST[$k] : (int)$_POST[$k];
            }
        }
        $res = agent('POST', '/replay', $body, 60);
        if (!agent_error($res)) {
            activity('replay by ' . actor() . ': ' . $body['file'] . ' @ ' . ($body['svtime'] ?? $body['offset_ms'] ?? '?'));
        }
        json_out(agent_clean($res));
    }
    if ($do === 'replay_stop') {
        $res = agent('POST', '/replay/stop', []);
        activity('replay stopped by ' . actor());
        json_out(agent_clean($res));
    }
    json_out(['error' => 'unknown action'], 400);
}

page_head('Replay');
?>
<div class="card">
  <h2>Scene</h2>
  <p class="dim">Cut the broadcast between scenes. The replay director does this
     automatically; these are the manual overrides.</p>
  <div class="btnrow">
    <button class="sec" onclick="setScene('live')">Live</button>
    <button class="sec" onclick="setScene('replay')">Replay</button>
    <button class="sec" onclick="setScene('standby')">Standby</button>
    <span class="dim">current: <b class="mono" id="curscene">–</b></span>
  </div>
</div>

<div class="card">
  <h2>Replay</h2>
  <div class="btnrow" style="margin-bottom:12px">
    <span class="badge" id="rpstate">idle</span>
    <span class="dim mono" id="rpfile"></span>
    <button class="danger" id="rpstop" onclick="stopReplay()" style="display:none">Stop replay</button>
  </div>

  <div class="btnrow" style="margin-bottom:14px">
    <label class="dim mono" style="font-size:11px">PRE
      <input id="pre" type="number" value="8" min="0" max="60" style="width:64px">
    </label>
    <label class="dim mono" style="font-size:11px">POST
      <input id="post" type="number" value="5" min="0" max="60" style="width:64px">
    </label>
    <label class="dim mono" style="font-size:11px">SPEED
      <input id="speed" type="number" value="0.4" min="0.1" max="2" step="0.1" style="width:70px">
    </label>
    <button class="sec" onclick="loadSegments()">Refresh</button>
  </div>

  <div id="seglist"><p class="dim">Loading segments…</p></div>
</div>

<script>
async function setScene(s){
  const res = await postForm('replay.php', {do:'scene', scene:s});
  if (res.error) alert('Scene switch failed: ' + res.error);
  refresh();
}
async function stopReplay(){
  const res = await postForm('replay.php', {do:'replay_stop'});
  if (res.error) alert('Stop failed: ' + res.error);
  refresh();
}
async function playReplay(file, svtime){
  const st = document.getElementById('rpstate');
  st.textContent = 'starting…'; st.className = 'badge on';
  const res = await postForm('replay.php', {
    do:'replay', file, svtime,
    pre_sec: document.getElementById('pre').value,
    post_sec: document.getElementById('post').value,
    speed: document.getElementById('speed').value
  });
  if (res.error) alert('Replay failed: ' + res.error);
  refresh();
}

function fmtOffset(ms){
  const s = Math.max(0, Math.round(ms/1000));
  return Math.floor(s/60)+':'+String(s%60).padStart(2,'0');
}

async function loadSegments(){
  const el = document.getElementById('seglist');
  const d = await getJSON('replay.php?ajax=segments');
  if (d.error || d.segments === undefined){
    el.innerHTML = '<p class="dim">Replay segments unavailable'
      + (d.error ? ': <span class="err">'+esc(d.error)+'</span>' : '')
      + '. Scene switching above works independently.</p>';
    return;
  }
  const segs = d.segments || [];
  if(!segs.length){ el.innerHTML='<p class="dim">No demo segments recorded yet.</p>'; return; }
  let html='';
  segs.forEach(s=>{
    const hls = s.highlights || [];
    html += '<h3 style="margin-top:16px">'+esc(s.map||'?')+
            (s.mod ? ' <span class="badge">'+esc(s.mod)+'</span>' : '')+
            ' <span class="dim mono" style="font-weight:400;font-size:12px">'+esc(s.path||s.file)+'</span></h3>';
    if(!hls.length){ html += '<p class="dim" style="margin:4px 0 0">no highlights in this segment</p>'; return; }
    html += '<table><thead><tr><th>At</th><th>Type</th><th>Player</th><th></th></tr></thead><tbody>';
    hls.forEach(h=>{
      html += '<tr><td class="mono dim">'+fmtOffset(h.offset_ms||0)+'</td>'+
              '<td class="mono">'+esc(h.kind||'')+'</td>'+
              '<td>'+etColor(h.player||h.label||'')+
              (h.score?' <span class="dim mono">'+esc(h.score)+'</span>':'')+'</td>'+
              '<td><button class="sec play-btn" data-file="'+esc(s.file)+
              '" data-svtime="'+(parseInt(h.svtime,10)||0)+'">Play</button></td></tr>';
    });
    html += '</tbody></table>';
  });
  el.innerHTML = html;
}
document.getElementById('seglist').addEventListener('click', e => {
  const b = e.target.closest('.play-btn');
  if (b) playReplay(b.dataset.file, parseInt(b.dataset.svtime,10));
});

async function refresh(){
  const d = await getJSON('replay.php?ajax=state');
  const sc = d.scene || {};
  document.getElementById('curscene').textContent =
    sc.scene ? sc.scene + (sc.on_air && sc.on_air !== sc.scene ? ' (on air: ' + sc.on_air + ')' : '')
             : (sc.error ? 'agent: ' + sc.error : (d.error || '–'));
  const rp = d.replay || {};
  const st = document.getElementById('rpstate');
  st.textContent = rp.phase || (rp.active ? 'active' : 'idle');
  st.className = 'badge' + (rp.active ? ' on' : '');
  document.getElementById('rpfile').textContent = rp.file || '';
  document.getElementById('rpstop').style.display = rp.active ? '' : 'none';
}
poll(refresh, 3000);
loadSegments();
</script>
<?php
page_foot();
