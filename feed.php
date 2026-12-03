<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();

if (($_GET['ajax'] ?? '') === '1') {
    $since = max(0, (int)($_GET['since'] ?? 0));
    $res = agent_clean(agent('GET', '/events?since=' . $since));
    if (isset($res['error'])) {
        json_out(['error' => $res['error']]);
    }
    json_out([
        'seq'        => $res['seq'] ?? 0,
        'events'     => $res['events'] ?? [],
        'highlights' => $res['highlights'] ?? [],
        'segments'   => $res['segments'] ?? [],
    ]);
}

page_head('Live Feed');
?>
<div class="card">
  <h2>Live feed</h2>
  <p class="dim">Everything the client reports from the server — kills, objectives, dynamite, revives.
     This is the source the replay director draws from. <span class="err" id="feedstate"></span></p>
  <div class="feedcols">
    <div>
      <h3>Events</h3>
      <table id="events"><thead><tr><th>Time</th><th>Kind</th><th>Detail</th><th>svtime</th></tr></thead><tbody></tbody></table>
    </div>
    <div>
      <h3>Highlights</h3>
      <table id="highlights"><thead><tr><th>Type</th><th>Player</th><th>Score</th></tr></thead><tbody></tbody></table>
      <h3 style="margin-top:20px">Demo segments</h3>
      <table id="segments"><thead><tr><th>File</th><th>Map</th><th>svtime</th></tr></thead><tbody></tbody></table>
    </div>
  </div>
</div>

<script>
let since = 0;
const fmtTime = ms => ms ? new Date(ms).toLocaleTimeString() : '';
function detail(e){
  if(e.kind==='kill'||e.kind==='teamkill')
    return etColor(e.attacker)+' <span class="dim">→</span> '+etColor(e.victim)+
           (e.weapon?' <span class="dim">('+esc(e.weapon)+')</span>':'');
  if(e.kind==='selfkill'||e.kind==='death') return etColor(e.victim);
  if(e.kind==='revive') return etColor(e.attacker)+' <span class="dim">+</span> '+etColor(e.victim);
  if(e.kind&&e.kind.indexOf('dynamite')===0) return etColor(e.attacker);
  return etColor(e.text||'');
}
poll(async () => {
  const d = await getJSON('feed.php?ajax=1&since='+since);
  const st = document.getElementById('feedstate');
  if (d.error) { st.textContent = 'agent: ' + d.error; return; }
  st.textContent = '';
  // the agent restarted: its sequence starts again from 0 -- resync
  if (typeof d.seq === 'number') {
    if (d.seq < since) { since = 0; document.querySelector('#events tbody').innerHTML = ''; return; }
    since = d.seq;
  }

  const tb = document.querySelector('#events tbody');
  (d.events||[]).forEach(e=>{
    const tr=document.createElement('tr');
    if(e.highlight) tr.className='hl';
    tr.innerHTML='<td class="mono dim">'+esc(fmtTime(e.recv))+'</td>'+
      '<td class="k-'+esc(e.kind)+' mono">'+esc(e.kind)+'</td>'+
      '<td>'+detail(e)+'</td><td class="mono dim">'+esc(e.svtime||'')+'</td>';
    tb.prepend(tr);
  });
  while(tb.rows.length>80) tb.deleteRow(-1);

  const hb=document.querySelector('#highlights tbody');
  hb.innerHTML=(d.highlights||[]).slice().reverse().slice(0,20).map(hl=>
    '<tr><td class="mono">'+esc(hl.kind)+'</td><td>'+etColor(hl.player)+
    '</td><td class="mono dim">'+esc(hl.score)+(hl.count?' ×'+esc(hl.count):'')+'</td></tr>').join('');

  const sb=document.querySelector('#segments tbody');
  sb.innerHTML=(d.segments||[]).slice().reverse().slice(0,15).map(s=>
    '<tr><td class="mono" style="font-size:11px">'+esc(s.path||s.file)+'</td><td class="mono">'+
    esc(s.map)+'</td><td class="mono dim">'+esc(s.seg_start_svtime)+
    (s.seg_end_svtime?'–'+esc(s.seg_end_svtime):'')+'</td></tr>').join('');
}, 2000);
</script>
<?php
page_foot();
