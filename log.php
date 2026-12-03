<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();

if (($_GET['ajax'] ?? '') === '1') {
    $lines = max(10, min(2000, (int)($_GET['lines'] ?? 200)));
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
async function load(){
  const n = document.getElementById('lines').value;
  const d = await getJSON('log.php?ajax=1&lines='+encodeURIComponent(n));
  const el = document.getElementById('log');
  const atBottom = el.scrollTop+el.clientHeight >= el.scrollHeight-40;
  // escape first, then colour whole lines -- the patterns never span an escape
  const html = esc(d.log||d.error||'').split('\n').map(l =>
      /(WARNING|error|failed|no signal|silent|panic)/i.test(l) ? '<span style="color:var(--live)">'+l+'</span>'
    : /highlight:/.test(l) ? '<span style="color:#e8b53f">'+l+'</span>'
    : /director:/.test(l)  ? '<span style="color:#4bcf7a">'+l+'</span>'
    : /(demo|replay):/.test(l) ? '<span style="color:#b98cff">'+l+'</span>'
    : /pipeline:/.test(l)  ? '<span style="color:#4a9fd5">'+l+'</span>'
    : l).join('\n');
  el.innerHTML = html;
  if (document.getElementById('autoscroll').checked && atBottom) el.scrollTop = el.scrollHeight;
}
document.getElementById('lines').addEventListener('change', load);
poll(load, 3000);
</script>
<?php
page_foot();
