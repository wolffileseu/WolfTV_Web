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
    // only flat scalar fields: the agent owns the schema, nested values are read-only here
    $raw = array_filter($raw, fn($v) => is_scalar($v));
    if (!$raw) {
        json_out(['error' => 'nothing to save'], 400);
    }
    $res = agent('POST', '/director/config', $raw);
    if (!agent_error($res)) {
        activity('director config by ' . actor() . ': ' . implode(', ', array_keys($raw)));
    }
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
const label = k => k.replace(/_/g,' ').replace(/^./,c=>c.toUpperCase());
let CFG = {};

/* the agent owns the field names — render whatever it reports */
function renderConfig(cfg){
  const el = document.getElementById('cfgform');
  if (!cfg || cfg.error) {
    CFG = {};
    el.innerHTML = '<p class="dim">Director API not available'+(cfg && cfg.error ? ': '+esc(cfg.error) : '')+'.</p>';
    return;
  }
  CFG = cfg;
  const keys = Object.keys(CFG).filter(k => CFG[k] === null || typeof CFG[k] !== 'object');
  if(!keys.length){ el.innerHTML = '<p class="dim">Director API not available yet.</p>'; return; }
  let html = '<table class="kv"><tbody>';
  keys.forEach(k => {
    const v = CFG[k];
    let input;
    if (typeof v === 'boolean') {
      input = '<input type="checkbox" data-k="'+esc(k)+'" data-t="bool"'+(v?' checked':'')+'>';
    } else if (typeof v === 'number') {
      const step = Number.isInteger(v) ? '1' : 'any';
      input = '<input class="mono" style="width:120px" type="number" step="'+step+
              '" data-k="'+esc(k)+'" data-t="num" value="'+esc(v)+'">';
    } else {
      input = '<input class="mono" style="width:100%;max-width:420px" type="text" data-k="'+
              esc(k)+'" data-t="str" value="'+esc(v)+'">';
    }
    html += '<tr><th>'+esc(label(k))+'</th><td>'+input+'</td></tr>';
  });
  el.innerHTML = html + '</tbody></table>';
}

async function loadConfig(){ renderConfig(await getJSON('director.php?ajax=config')); }

document.getElementById('save').addEventListener('click', async () => {
  const out = {};
  let bad = '';
  document.querySelectorAll('#cfgform [data-k]').forEach(i => {
    const k = i.dataset.k;
    let v;
    if (i.dataset.t === 'bool')     v = i.checked;
    else if (i.dataset.t === 'num') { v = parseFloat(i.value); if (!isFinite(v)) { bad = k; return; } }
    else                            v = i.value;
    if (v !== CFG[k]) out[k] = v;           // send only what changed
  });
  const s = document.getElementById('saved');
  if (bad) { s.textContent = 'not a number: ' + label(bad); return; }
  if (!Object.keys(out).length) { s.textContent = 'nothing changed'; setTimeout(() => s.textContent = '', 3000); return; }
  const res = await postJSON('director.php', out);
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
  const res = await postJSON('director.php', {[k]: !CFG[k]});
  if (res && res.error) { alert('Toggle failed — ' + res.error); return; }
  await loadConfig();
  refresh();
});

async function refresh(){
  const d = await getJSON('director.php?ajax=status');
  const st = document.getElementById('autostate');
  if (d.error) { st.textContent = 'unavailable'; st.className = 'badge err'; return; }

  const on = Object.keys(d).some(k => /auto/.test(k) && d[k] === true);
  st.textContent = on ? 'auto on' : 'auto off';
  st.className = 'badge' + (on ? ' on' : '');

  const q = d.quiet_for_sec;
  document.getElementById('quiet').textContent =
    // the agent reports a huge number until it has seen any action
    (q == null ? '' : q > 864000 ? 'no action seen yet' : 'quiet for ' + Math.floor(q) + 's') +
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
}

loadConfig();
poll(refresh, 3000);
</script>
<?php
page_foot();
