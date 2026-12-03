<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();

/* Sound level for the meter (agent /status -> audio). */
if (($_GET['ajax'] ?? '') === 'audio') {
    $st = agent('GET', '/status', null, 6);
    if ($err = agent_error($st)) {
        json_out(['error' => $err]);
    }
    $a = is_array($st['audio'] ?? null) ? $st['audio'] : [];
    json_out([
        'monitor'    => !empty($a['monitor']),
        'ok'         => !empty($a['ok']),
        'db'         => isset($a['db']) ? (float) $a['db'] : null,
        'level'      => (float) ($a['level'] ?? 0),
        'silent_sec' => (int) ($a['silent_sec'] ?? 0),
    ]);
}

/* Proxy the agent's JPEG so the browser doesn't need the agent token. */
if (($_GET['ajax'] ?? '') === 'image') {
    $url = rtrim((string) cfg('agent.url'), '/') . '/preview?width=960';
    if (($_GET['source'] ?? '') !== '') {
        $url .= '&source=' . rawurlencode(mb_substr((string) $_GET['source'], 0, 100));
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . cfg('agent.token')],
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);

    if ($body === false || $code !== 200 || strpos($type, 'image/') !== 0) {
        http_response_code(502);
        header('Content-Type: text/plain');
        exit('preview unavailable');
    }
    header('Content-Type: ' . (preg_match('#^image/(jpeg|png|webp)#', $type, $m) ? 'image/' . $m[1] : 'image/jpeg'));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo $body;
    exit;
}

$channel = trim((string) cfg('twitch.channel', ''));
// Twitch wants the bare host name as `parent` -- no port, no scheme
$parent  = preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''));

page_head('Preview');
?>
<div class="card">
  <h2>Scene preview</h2>
  <p class="dim">A still of what is on air right now — from OBS, or without OBS
     the agent's own picture with overlay. No stream delay; works while the
     broadcast is stopped too.</p>
  <div class="btnrow" style="margin-bottom:12px">
    <label class="dim mono" style="font-size:11px">
      <input type="checkbox" id="auto" checked> refresh every
      <input id="every" type="number" value="3" min="1" max="60" style="width:60px"> s
    </label>
    <button class="sec" id="now">Refresh now</button>
    <span class="dim mono" id="pstate"></span>
  </div>
  <img id="shot" alt="scene preview"
       style="width:100%;max-width:960px;border:1px solid var(--line);border-radius:8px;display:block;background:#000">
  <div style="max-width:960px;margin-top:12px;display:flex;align-items:center;gap:12px">
    <span class="dim mono" style="font-size:11px;min-width:44px">SOUND</span>
    <div style="flex:1;height:10px;background:var(--line);border-radius:5px;overflow:hidden">
      <div id="meter" style="height:100%;width:0;background:#3fb950;transition:width .3s"></div>
    </div>
    <span class="mono" id="mstate" style="font-size:12px;min-width:150px;text-align:right">–</span>
  </div>
</div>

<?php if ($channel !== ''): ?>
<div class="card">
  <h2>Stream</h2>
  <p class="dim">The public broadcast, as viewers see it — 10–20 s behind live.</p>
  <div style="position:relative;width:100%;max-width:960px;aspect-ratio:16/9">
    <iframe
      src="https://player.twitch.tv/?channel=<?= h($channel) ?>&parent=<?= h($parent) ?>&muted=true"
      style="position:absolute;inset:0;width:100%;height:100%;border:0;border-radius:8px"
      allowfullscreen></iframe>
  </div>
</div>
<?php else: ?>
<div class="card">
  <h2>Stream</h2>
  <p class="dim">Set <code>twitch.channel</code> in Settings to embed the
     Twitch player here.</p>
</div>
<?php endif; ?>

<script>
const shot = document.getElementById('shot');
const pstate = document.getElementById('pstate');
let timer = null;

function load(){
  if (document.hidden) return;   // no screenshots for a background tab
  const img = new Image();
  img.onload = () => { shot.src = img.src; pstate.textContent = new Date().toLocaleTimeString(); };
  img.onerror = () => { pstate.textContent = 'preview unavailable'; };
  img.src = 'preview.php?ajax=image&t=' + Date.now();
}

function schedule(){
  if (timer) { clearTimeout(timer); timer = null; }
  if (!document.getElementById('auto').checked) return;
  const s = Math.max(1, parseInt(document.getElementById('every').value, 10) || 3);
  timer = setTimeout(() => { load(); schedule(); }, s * 1000);
}

// sound meter: -60 dB .. 0 dB across the bar
const meter = document.getElementById('meter'), mstate = document.getElementById('mstate');
function audio(){
  if (document.hidden) return;
  fetch('preview.php?ajax=audio', {cache: 'no-store'}).then(r => r.json()).then(a => {
    if (a.error || !a.monitor || a.db === null) {
      meter.style.width = '0'; mstate.className = 'mono dim';
      mstate.textContent = a.error ? 'agent offline' : 'no meter';
      return;
    }
    const pct = Math.max(0, Math.min(100, (a.db + 60) / 60 * 100));
    meter.style.width = pct + '%';
    meter.style.background = a.db > -3 ? '#f85149' : (a.db > -12 ? '#d29922' : '#3fb950');
    if (a.ok) { mstate.className = 'mono'; mstate.textContent = a.db.toFixed(1) + ' dB'; }
    else { mstate.className = 'mono err'; mstate.textContent = 'silent ' + a.silent_sec + ' s'; }
  }).catch(() => { mstate.textContent = '–'; });
}
setInterval(audio, 1000);
audio();

document.getElementById('now').addEventListener('click', load);
document.getElementById('auto').addEventListener('change', schedule);
document.getElementById('every').addEventListener('change', schedule);

load();
schedule();
</script>
<?php
page_foot();
