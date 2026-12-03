<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();
require_role('operator');

/* ---- AJAX bridges to the agent ---- */
if (($_GET['ajax'] ?? '') === 'status') {
    json_out(agent_clean(agent('GET', '/director/status')));
}
if (($_GET['ajax'] ?? '') === 'config') {
    json_out(agent_clean(agent('GET', '/director/config')));
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // The director API is typed (booleans, floats), so this page posts JSON
    // rather than a form. PHP does not populate $_POST from a JSON body, and
    // csrf_check() reads $_POST -- so lift the token across before checking.
    $raw = json_decode((string) file_get_contents('php://input'), true);
    if (is_array($raw)) {
        if (isset($raw['csrf'])) {
            $_POST['csrf'] = $raw['csrf'];
        }
    } else {
        $raw = $_POST;
    }
    csrf_check();
    unset($raw['csrf']);
    $res = agent('POST', '/director/config', $raw);
    activity('director config: ' . implode(', ', array_keys($raw)));
    json_out(agent_clean($res));
}

page_head('Director');
?>
<div class="card">
  <h2>Auto-replay</h2>
  <p class="dim">The director watches the feed, keeps the camera where the action is,
     and cuts to a prepared replay when the round goes quiet.</p>

  <div class="btnrow" style="margin-bottom:14px">
    <span class="badge" id="autostate">…</span>
    <button class="sec" id="toggle">Toggle</button>
    <span class="dim mono" id="quiet"></span>
  </div>

  <div id="prepared" class="dim">—</div>
</div>

<div class="card">
  <h2>Candidates</h2>
  <p class="dim">Replayable highlights the director is currently considering,
     best first. A highlight is only replayable if the camera was following the
     player who made it — a demo records one perspective and cannot switch.</p>
  <div id="cands"><p class="dim">Loading…</p></div>
</div>

<div class="card">
  <h2>Tuning</h2>
  <p class="dim">Applied live, no agent restart. The right values are found by
     watching it run, so change one thing at a time.</p>
  <div id="cfgform"><p class="dim">Loading…</p></div>
  <div class="btnrow" style="margin-top:12px">
    <button id="save">Save</button>
    <span class="dim" id="saved"></span>
  </div>
</div>

<script>
const CSRF = <?= json_encode(csrf_token()) ?>;
const esc = s => (s==null?'':String(s)).replace(/[&<>"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
const label = k => k.replace(/_/g,' ').replace(/^./,c=>c.toUpperCase());
let CFG = {};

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

/* the agent owns the field names — render whatever it reports */
function renderConfig(cfg){
  CFG = cfg || {};
  const el = document.getElementById('cfgform');
  const keys = Object.keys(CFG).filter(k => typeof CFG[k] !== 'object');
  if(!keys.length){ el.innerHTML = '<p class="dim">Director API not available yet.</p>'; return; }
  let html = '<table><tbody>';
  keys.forEach(k => {
    const v = CFG[k];
    let input;
    if (typeof v === 'boolean') {
      input = '<input type="checkbox" data-k="'+esc(k)+'" data-t="bool"'+(v?' checked':'')+'>';
    } else if (typeof v === 'number') {
      const step = Number.isInteger(v) ? '1' : '0.05';
      input = '<input class="mono" style="width:120px" type="number" step="'+step+
              '" data-k="'+esc(k)+'" data-t="num" value="'+v+'">';
    } else {
      input = '<input class="mono" style="width:100%;max-width:420px" type="text" data-k="'+
              esc(k)+'" data-t="str" value="'+esc(v)+'">';
    }
    html += '<tr><th style="width:230px">'+esc(label(k))+'</th><td>'+input+'</td></tr>';
  });
  el.innerHTML = html + '</tbody></table>';
}

async function loadConfig(){
  try { renderConfig(await (await fetch('director.php?ajax=config')).json()); }
  catch(e){ document.getElementById('cfgform').innerHTML =
            '<p class="dim">Director API not available yet — the agent needs /director/config.</p>'; }
}

async function save(fields){
  const r = await fetch('director.php', {
    method:'POST',
    headers:{'Content-Type':'application/json'},
    body: JSON.stringify(Object.assign({csrf:CSRF}, fields))
  });
  const text = await r.text();
  try { return JSON.parse(text); }
  catch(e){ return {error: 'HTTP ' + r.status + ': ' + text.slice(0,120)}; }
}

document.getElementById('save').addEventListener('click', async () => {
  const out = {};
  document.querySelectorAll('#cfgform [data-k]').forEach(i => {
    const k = i.dataset.k;
    if (i.dataset.t === 'bool')      out[k] = i.checked;
    else if (i.dataset.t === 'num')  out[k] = parseFloat(i.value);
    else                             out[k] = i.value;
  });
  const res = await save(out);
  const s = document.getElementById('saved');
  s.textContent = res && res.error ? ('failed: ' + res.error) : 'saved';
  setTimeout(() => s.textContent = '', 4000);
  loadConfig();
});

/* the on/off key is the agent's to name — find the boolean that looks like it */
function autoKey(){
  return Object.keys(CFG).find(k => typeof CFG[k] === 'boolean' && /auto/.test(k));
}
document.getElementById('toggle').addEventListener('click', async () => {
  const k = autoKey();
  if(!k){ alert('No auto-replay switch reported by the agent.'); return; }
  const res = await save({[k]: !CFG[k]});
  if (res && res.error) { alert('Toggle failed — ' + res.error); return; }
  await loadConfig();
  refresh();
});

function fmtAgo(ts){
  if(!ts) return '—';
  const s = Math.max(0, Math.floor(Date.now()/1000 - ts));
  return s < 60 ? s+'s ago' : Math.floor(s/60)+'m '+(s%60)+'s ago';
}

async function refresh(){
  try{
    const d = await (await fetch('director.php?ajax=status')).json();

    const on = Object.keys(d).some(k => /auto/.test(k) && d[k] === true);
    const st = document.getElementById('autostate');
    st.textContent = on ? 'auto on' : 'auto off';
    st.className = 'badge' + (on ? ' on' : '');

    const q = d.quiet_for_sec;
    document.getElementById('quiet').textContent =
      (q == null ? '' : 'quiet for ' + Math.floor(q) + 's') +
      (d.last_replay_at ? ' · last replay ' + fmtAgo(d.last_replay_at) : '');

    const p = d.prepared;
    document.getElementById('prepared').innerHTML = (p && (p.file || p.path))
      ? 'Prepared and holding: <span class="mono">'+esc(p.path || p.file)+'</span>'+
        (p.label ? ' — '+etColor(p.label) : '')
      : '<span class="dim">nothing prepared</span>';

    const cands = d.candidates || [];
    document.getElementById('cands').innerHTML = cands.length
      ? '<table><thead><tr><th>Type</th><th>Player</th><th>Score</th><th>Camera</th></tr></thead><tbody>'+
        cands.map(c =>
          '<tr><td class="mono">'+esc(c.kind||'')+'</td>'+
          '<td>'+etColor(c.player||c.label||'')+'</td>'+
          '<td class="mono">'+esc(c.score!=null?c.score:'')+'</td>'+
          '<td class="dim">'+etColor(c.followed||'')+'</td></tr>').join('')+
        '</tbody></table>'
      : '<p class="dim">No replayable highlights right now.</p>';
  }catch(e){
    document.getElementById('autostate').textContent = 'unavailable';
  }
  setTimeout(refresh, 3000);
}

loadConfig();
refresh();
</script>
<?php
page_foot();
