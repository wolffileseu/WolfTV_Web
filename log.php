<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();

if (($_GET['ajax'] ?? '') === '1') {
    $lines = (int)($_GET['lines'] ?? 200);
    json_out(agent_clean(agent('GET', '/log?lines=' . $lines)));
}

page_head('Log');
?>
<div class="card">
  <h2>Agent log</h2>
  <div class="btnrow">
    <label class="dim mono" style="font-size:11px">LINES
      <select id="lines"><option>100</option><option selected>200</option><option>500</option><option>1000</option></select>
    </label>
    <label class="dim mono" style="font-size:11px"><input type="checkbox" id="autoscroll" checked> AUTO-SCROLL</label>
  </div>
  <pre id="log">loading…</pre>
</div>
<script>
const esc = s => (s||'').replace(/[&<>]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;'}[c]));
async function load(){
  try{
    const n=document.getElementById('lines').value;
    const r=await fetch('log.php?ajax=1&lines='+n);
    const d=await r.json();
    const el=document.getElementById('log');
    const atBottom = el.scrollTop+el.clientHeight >= el.scrollHeight-40;
    let html=esc(d.log||d.error||'');
    html=html
      .replace(/(WARNING|error|failed|no signal|silent)/gi,'<span style="color:#e5484d">$1</span>')
      .replace(/(highlight:.*)/g,'<span style="color:#e8b53f">$1</span>')
      .replace(/(director:.*)/g,'<span style="color:#4bcf7a">$1</span>')
      .replace(/(demo:.*)/g,'<span style="color:#b98cff">$1</span>')
      .replace(/(pipeline:.*)/g,'<span style="color:#4a9fd5">$1</span>');
    el.innerHTML=html;
    if(document.getElementById('autoscroll').checked && atBottom) el.scrollTop=el.scrollHeight;
  }catch(e){}
  setTimeout(load,3000);
}
load();
</script>
<?php
page_foot();
