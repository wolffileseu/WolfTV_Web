<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();

if (($_GET['ajax'] ?? '') === '1') {
    $since = (int)($_GET['since'] ?? 0);
    $res = agent_clean(agent('GET', '/events?since=' . $since));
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
     This is the source the replay director draws from.</p>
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
const esc = s => (s||'').replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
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
const fmtTime = ms => new Date(ms).toLocaleTimeString();
function detail(e){
  if(e.kind==='kill'||e.kind==='teamkill')
    return etColor(e.attacker)+' <span class="dim">→</span> '+etColor(e.victim)+
           (e.weapon?' <span class="dim">('+esc(e.weapon)+')</span>':'');
  if(e.kind==='selfkill'||e.kind==='death') return etColor(e.victim);
  if(e.kind==='revive') return etColor(e.attacker)+' <span class="dim">+</span> '+etColor(e.victim);
  if(e.kind&&e.kind.indexOf('dynamite')===0) return etColor(e.attacker);
  return esc(e.text||'');
}
async function poll(){
  try{
    const r = await fetch('feed.php?ajax=1&since='+since);
    const d = await r.json();
    if(d.seq!==undefined) since = d.seq;

    const tb = document.querySelector('#events tbody');
    (d.events||[]).forEach(e=>{
      const tr=document.createElement('tr');
      if(e.highlight) tr.className='hl';
      tr.innerHTML='<td class="mono dim">'+fmtTime(e.recv)+'</td>'+
        '<td class="k-'+esc(e.kind)+' mono">'+esc(e.kind)+'</td>'+
        '<td>'+detail(e)+'</td><td class="mono dim">'+(e.svtime||'')+'</td>';
      tb.prepend(tr);
    });
    while(tb.rows.length>80) tb.deleteRow(-1);

    const hb=document.querySelector('#highlights tbody'); hb.innerHTML='';
    (d.highlights||[]).slice().reverse().slice(0,20).forEach(hl=>{
      hb.innerHTML+='<tr><td class="mono">'+esc(hl.kind)+'</td><td>'+etColor(hl.player)+
        '</td><td class="mono dim">'+hl.score+(hl.count?' ×'+hl.count:'')+'</td></tr>';
    });

    const sb=document.querySelector('#segments tbody'); sb.innerHTML='';
    (d.segments||[]).slice().reverse().slice(0,15).forEach(s=>{
      sb.innerHTML+='<tr><td class="mono" style="font-size:11px">'+esc(s.file)+'</td><td class="mono">'+
        esc(s.map)+'</td><td class="mono dim">'+s.seg_start_svtime+
        (s.seg_end_svtime?'–'+s.seg_end_svtime:'')+'</td></tr>';
    });
  }catch(e){}
  setTimeout(poll, 2000);
}
poll();
</script>
<?php
page_foot();
