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
        $res = agent('POST', '/scene', ['scene' => $s]);
        activity('scene -> ' . $s);
        json_out(agent_clean($res));
    }
    if ($do === 'replay') {
        $body = ['file' => (string)($_POST['file'] ?? '')];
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
        $res = agent('POST', '/replay', $body);
        activity('replay: ' . $body['file'] . ' @ ' . ($body['svtime'] ?? $body['offset_ms'] ?? '?'));
        json_out(agent_clean($res));
    }
    if ($do === 'replay_stop') {
        $res = agent('POST', '/replay/stop', []);
        activity('replay stopped');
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
const CSRF = <?= json_encode(csrf_token()) ?>;
const esc = s => (s||'').replace(/[&<>"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
function etColor(s){
  if(!s) return '';
  const c={'0':'#6b6b6b','1':'#e0685a','2':'#4bcf7a','3':'#e8b53f','4':'#4a9fd5',
           '5':'#4ad5d5','6':'#b98cff','7':'#e8e6dd','8':'#e08a3c','9':'#9c987f'};
  // Parse the RAW string: only ^0-^9 is a colour code, everything else is
  // literal text and is escaped as it is emitted. Escaping first would make
  // the parser walk over "&lt;" one character at a time.
  let out='', cur=c['7'], buf='';
  const flush = () => { if(buf){ out+='<span style="color:'+cur+'">'+esc(buf)+'</span>'; buf=''; } };
  for(let i=0;i<s.length;i++){
    if(s[i]==='^' && i+1<s.length && s[i+1]>='0' && s[i+1]<='9'){
      flush(); cur=c[s[i+1]]; i++;
    } else {
      buf+=s[i];
    }
  }
  flush();
  return out;
}
async function post(fields){
  const fd = new FormData();
  fd.append('csrf', CSRF);
  for (const [k,v] of Object.entries(fields)) fd.append(k, v);
  const r = await fetch('replay.php', {method:'POST', body:fd});
  return r.json();
}
async function setScene(s){ await post({do:'scene', scene:s}); refresh(); }
async function stopReplay(){ await post({do:'replay_stop'}); refresh(); }
async function playReplay(file, svtime){
  const st = document.getElementById('rpstate');
  st.textContent = 'starting…'; st.className = 'badge on';
  const res = await post({
    do:'replay', file, svtime,
    pre_sec: document.getElementById('pre').value,
    post_sec: document.getElementById('post').value,
    speed: document.getElementById('speed').value
  });
  if(res.error) alert('Replay failed: '+res.error);
  refresh();
}

function fmtOffset(ms){
  const s = Math.max(0, Math.round(ms/1000));
  return Math.floor(s/60)+':'+String(s%60).padStart(2,'0');
}

async function loadSegments(){
  const el = document.getElementById('seglist');
  try{
    const d = await (await fetch('replay.php?ajax=segments')).json();
    if(d.error || d.segments === undefined){
      el.innerHTML = '<p class="dim">Replay endpoints not on the agent yet '
        + '<span class="mono">(/replay/segments)</span>. Scene switching above works already.</p>';
      return;
    }
    const segs = d.segments || [];
    if(!segs.length){ el.innerHTML='<p class="dim">No demo segments recorded yet.</p>'; return; }
    let html='';
    segs.forEach(s=>{
      const hls = s.highlights || [];
      html += '<h3 style="margin-top:16px">'+esc(s.map||'?')+
              (s.mod ? ' <span class="badge">'+esc(s.mod)+'</span>' : '')+
              ' <span class="dim mono" style="font-weight:400;font-size:12px">'+esc(s.file)+'</span></h3>';
      if(!hls.length){ html += '<p class="dim" style="margin:4px 0 0">no highlights in this segment</p>'; return; }
      html += '<table><thead><tr><th>At</th><th>Type</th><th>Player</th><th></th></tr></thead><tbody>';
      hls.forEach(h=>{
        html += '<tr><td class="mono dim">'+fmtOffset(h.offset_ms||0)+'</td>'+
                '<td class="mono">'+esc(h.kind||'')+'</td>'+
                '<td>'+etColor(h.player||h.label||'')+
                (h.score?' <span class="dim mono">'+esc(String(h.score))+'</span>':'')+'</td>'+
                '<td><button class="sec play-btn" data-file="'+esc(s.file)+
                '" data-svtime="'+(h.svtime||0)+'">Play</button></td></tr>';
      });
      html += '</tbody></table>';
    });
    el.innerHTML = html;
    el.querySelectorAll('.play-btn').forEach(function(b){
      b.addEventListener('click', function(){
        playReplay(b.dataset.file, parseInt(b.dataset.svtime,10));
      });
    });
  }catch(e){
    el.innerHTML = '<p class="dim">Replay API not available yet — the agent needs the replay endpoints.</p>';
  }
}

async function refresh(){
  try{
    const d = await (await fetch('replay.php?ajax=state')).json();
    const sc = d.scene || {};
    document.getElementById('curscene').textContent =
      sc.scene || (sc.error ? 'agent: ' + sc.error : '–');
    const rp = d.replay || {};
    const st = document.getElementById('rpstate');
    st.textContent = rp.phase || (rp.active ? 'active' : 'idle');
    st.className = 'badge' + (rp.active ? ' on' : '');
    document.getElementById('rpfile').textContent = rp.file || '';
    document.getElementById('rpstop').style.display = rp.active ? '' : 'none';
  }catch(e){}
  setTimeout(refresh, 3000);
}
refresh();
loadSegments();
</script>
<?php
page_foot();
