<?php
/**
 * Camera angles: several cameras on the same server for one broadcast. The
 * agent runs them (angles.json); this page shows each angle small (multiview),
 * cuts one on air, shows one as picture in picture and sets the options.
 */
require __DIR__ . '/inc/bootstrap.php';
require_login();
require_role('operator');

$ajax = $_GET['ajax'] ?? '';
if ($ajax === 'status') {
    $res = agent('GET', '/angles', null, 8);
    if (($res['_code'] ?? 0) === 404) {
        json_out(['error' => 'this agent has no camera angles yet -- update it to v1.11.0 or newer (System -> Agent)']);
    }
    json_out(agent_clean($res));
}
if ($ajax === 'players') {
    json_out(agent_clean(agent('GET', '/players', null, 8)));
}
/* one angle's picture (the agent's JPEG, without handing out the token) */
if ($ajax === 'image') {
    $k   = max(1, min(4, (int) ($_GET['angle'] ?? 1)));
    $url = rtrim(cam()['url'], '/') . '/preview?width=480&angle=' . $k;
    $ch  = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . cam()['token']],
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
    header('Content-Type: image/jpeg');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo $body;
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $raw = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($raw)) {
        json_out(['error' => 'bad request'], 400);
    }
    $_POST['csrf'] = $raw['csrf'] ?? '';
    csrf_check();
    $what = (string) ($raw['what'] ?? '');
    switch ($what) {
        case 'program':
            $res = agent('POST', '/angles', ['program' => (int) ($raw['angle'] ?? 1)]);
            $log = 'angle ' . (int) ($raw['angle'] ?? 1) . ' on air';
            break;
        case 'pip':
            $res = agent('POST', '/angles', ['pip' => (int) ($raw['angle'] ?? 0)]);
            $log = 'picture in picture: angle ' . (int) ($raw['angle'] ?? 0);
            break;
        case 'follow':
            $res = agent('POST', '/angles', ['angle' => (int) ($raw['angle'] ?? 1), 'slot' => (int) ($raw['slot'] ?? 0)]);
            $log = 'angle ' . (int) ($raw['angle'] ?? 1) . ' follows slot ' . (int) ($raw['slot'] ?? 0);
            break;
        case 'config':
            if (!role_at_least('admin') && isset($raw['count'])) {
                // more cameras = more ET clients on the stream PC
                json_out(['error' => 'only an admin changes the number of angles'], 403);
            }
            $c = [];
            foreach (['count' => 'int', 'pip_size' => 'int', 'auto' => 'bool', 'pip' => 'bool', 'pip_auto' => 'bool', 'pip_corner' => 'str'] as $k => $t) {
                if (!array_key_exists($k, $raw)) {
                    continue;
                }
                $c[$k] = $t === 'int' ? (int) $raw[$k] : ($t === 'bool' ? (bool) $raw[$k] : (string) $raw[$k]);
            }
            if (isset($c['pip_corner']) && !in_array($c['pip_corner'], ['br', 'bl', 'tr', 'tl'], true)) {
                json_out(['error' => 'corner: br, bl, tr or tl'], 400);
            }
            if (!$c) {
                json_out(['error' => 'nothing to save'], 400);
            }
            $res = agent('POST', '/angles/config', $c);
            $log = 'angle settings: ' . implode(', ', array_map(fn($k, $v) => $k . '=' . var_export($v, true), array_keys($c), $c));
            break;
        default:
            json_out(['error' => 'unknown action'], 400);
    }
    if (!agent_error($res)) {
        activity($log . ' by ' . actor());
    }
    json_out(agent_clean($res));
}

page_head('Angles');
$admin = role_at_least('admin');
?>
<div class="card">
  <h2>Multiview</h2>
  <p class="dim">Several cameras on the same server, one broadcast. Every angle
     is its own spectator following its own player; <b>On air</b> is a hard cut
     to that camera. With <b>Director cuts</b> on, the director cuts by itself:
     to the angle that already follows the action, or it sends a free angle
     there first.</p>
  <div class="btnrow" style="margin-bottom:12px">
    <span class="badge" id="astate">…</span>
    <span class="dim mono" id="anote"></span>
  </div>
  <div class="anglegrid" id="grid"><p class="dim">Loading…</p></div>
</div>

<div class="card">
  <h2>Settings</h2>
  <div class="anglecfg">
    <label>Cameras
      <select id="c-count" <?= $admin ? '' : 'disabled' ?>>
        <option value="1">1 (off)</option><option value="2">2</option><option value="3">3</option><option value="4">4</option>
      </select>
    </label>
    <label><input type="checkbox" id="c-auto"> Director cuts between the angles</label>
    <label><input type="checkbox" id="c-pip"> Picture in picture</label>
    <label><input type="checkbox" id="c-pip_auto"> Director shows a second hot player small</label>
    <label>Corner
      <select id="c-pip_corner">
        <option value="br">bottom right</option><option value="bl">bottom left</option>
        <option value="tr">top right</option><option value="tl">top left</option>
      </select>
    </label>
    <label>Size <input type="number" id="c-pip_size" min="20" max="45" step="1" style="width:70px"> %</label>
  </div>
  <div class="btnrow" style="margin-top:12px">
    <button id="save">Save</button><span class="dim mono" id="cstate"></span>
  </div>
  <p class="dim" style="margin-top:12px">Each angle is one more ET client on the
     stream PC (CPU/GPU, about 300 MB RAM each) and takes a player slot on the
     server. With OBS add one scene per angle (<code>Live 2</code>,
     <code>Live 3</code>, … with a window capture of <code>WolfTV-A2</code>, …
     plus the sound source and the overlay of <code>Live</code>); the agent puts the
     picture in picture into the scene on air itself (agent v1.12+). Only angle 1 has
     sound.</p>
</div>

<script>
const grid = document.getElementById('grid');
let last = null, players = [], cfgLoaded = false;

async function act(body){
  const r = await postJSON('angles.php', body);
  if (r.error) alert(r.error);
  await load();
}

function tile(a, d){
  const k = parseInt(a.angle, 10) || 0;
  const st = a.on_air ? '<span class="badge err">ON AIR</span>' :
             (a.pip ? '<span class="badge on">PIP</span>' :
             (a.ready ? '<span class="badge on">ready</span>' :
             (a.running ? '<span class="badge warn">' + esc(a.state || 'starting') + '</span>' : '<span class="badge">off</span>')));
  const opts = ['<option value="">follow…</option>'].concat(players.filter(p => p.team === 'axis' || p.team === 'allies' || p.team === 1 || p.team === 2)
    .map(p => '<option value="' + (parseInt(p.slot, 10) || 0) + '"' + (p.slot === a.following_slot ? ' selected' : '') + '>' +
      esc(String(p.name || '').replace(/\^./g, '')) + '</option>')).join('');
  const pipBtn = d.config.pip && !a.on_air
    ? '<button class="sec" data-pip="' + (a.pip ? 0 : k) + '">' + (a.pip ? 'PiP off' : 'PiP') + '</button>' : '';
  return '<div class="angle' + (a.on_air ? ' is-air' : '') + (a.pip ? ' is-pip' : '') + '" data-k="' + k + '">' +
    '<div class="ashot"><img alt="" data-img="' + k + '"><span class="anum">' + k + '</span></div>' +
    '<div class="ameta">' + st + ' <span class="afollow">' + (a.following ? etColor(a.following) : '<span class="dim">free cam</span>') + '</span></div>' +
    '<div class="btnrow">' +
      '<button ' + (a.on_air ? 'disabled' : '') + ' data-prog="' + k + '">On air</button>' + pipBtn +
      '<select data-follow="' + k + '">' + opts + '</select>' +
    '</div></div>';
}

async function load(){
  const [d, p] = await Promise.all([getJSON('angles.php?ajax=status'), getJSON('angles.php?ajax=players')]);
  if (!p.error) players = p.players || [];
  const badge = document.getElementById('astate'), note = document.getElementById('anote');
  if (d.error && !d.angles) { badge.className = 'badge err'; badge.textContent = 'agent'; note.textContent = d.error; grid.innerHTML = ''; return; }
  last = d;
  badge.className = 'badge ' + (d.count > 1 ? 'on' : '');
  badge.textContent = d.count > 1 ? d.count + ' angles' + (d.config.auto ? ' · director cuts' : ' · manual') : 'one camera';
  note.textContent = [d.note, d.error, d.manual_hold ? 'manual cut holds' : ''].filter(Boolean).join(' · ');
  if (d.count > 1) {
    const focused = document.activeElement && document.activeElement.matches('select[data-follow]');
    if (!focused) {
      const keep = {};
      grid.querySelectorAll('img[data-img]').forEach(i => { if (i.src) keep[i.dataset.img] = i.src; });
      grid.innerHTML = d.angles.map(a => tile(a, d)).join('');
      grid.querySelectorAll('img[data-img]').forEach(i => { if (keep[i.dataset.img]) i.src = keep[i.dataset.img]; });
    }
  } else {
    grid.innerHTML = '<p class="dim">One camera. Set <b>Cameras</b> to 2–4 below' +
      (d.supported ? '' : ' (needs OBS or the agent\'s own stream)') + '.</p>';
  }
  if (!cfgLoaded) {
    cfgLoaded = true;
    const c = d.config || {};
    document.getElementById('c-count').value = String(c.count || 1);
    for (const k of ['auto', 'pip', 'pip_auto']) document.getElementById('c-' + k).checked = !!c[k];
    document.getElementById('c-pip_corner').value = c.pip_corner || 'br';
    document.getElementById('c-pip_size').value = c.pip_size || 30;
  }
}

// pictures one after the other (each is an ffmpeg grab on the agent)
let shotBusy = false;
async function shots(){
  if (shotBusy || !last || last.count < 2) return;
  shotBusy = true;
  try {
    for (const a of last.angles) {
      if (!a.running) continue;
      await new Promise(res => {
        const img = new Image();
        img.onload = () => { const el = grid.querySelector('img[data-img="' + (parseInt(a.angle, 10) || 0) + '"]'); if (el) el.src = img.src; res(); };
        img.onerror = res;
        img.src = 'angles.php?ajax=image&angle=' + (parseInt(a.angle, 10) || 0) + '&t=' + Date.now();
      });
    }
  } finally { shotBusy = false; }
}

grid.addEventListener('click', e => {
  const p = e.target.closest('button[data-prog]');
  if (p) return act({what: 'program', angle: +p.dataset.prog});
  const q = e.target.closest('button[data-pip]');
  if (q) return act({what: 'pip', angle: +q.dataset.pip});
});
grid.addEventListener('change', e => {
  const s = e.target.closest('select[data-follow]');
  if (s && s.value !== '') { act({what: 'follow', angle: +s.dataset.follow, slot: +s.value}); s.blur(); }
});
document.getElementById('save').addEventListener('click', async () => {
  const body = {what: 'config',
    auto: document.getElementById('c-auto').checked,
    pip: document.getElementById('c-pip').checked,
    pip_auto: document.getElementById('c-pip_auto').checked,
    pip_corner: document.getElementById('c-pip_corner').value,
    pip_size: +document.getElementById('c-pip_size').value};
  <?php if ($admin): ?>body.count = +document.getElementById('c-count').value;<?php endif; ?>
  const r = await postJSON('angles.php', body);
  document.getElementById('cstate').textContent = r.error ? r.error : 'saved';
  cfgLoaded = false;
  await load();
});

poll(load, 2000);
poll(shots, 3000);
</script>
<?php
page_foot();
