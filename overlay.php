<?php
require __DIR__ . '/inc/bootstrap.php';
cam_init_public();   // ?cam=N (never the session)

/*
 * Browser source for OBS. Not behind the panel login (OBS can't auth), so it
 * only exposes public tracker data. Appearance is set on the Overlay page.
 */
// The token lives in the settings table (Overlay page). It used to be read
// through cfg(), which only sees `cfg:` overrides and config.php -- so a token
// set on the Overlay page was never enforced.
$token = overlay_token();
if ($token !== '' && !hash_equals($token, (string) ($_GET['token'] ?? ''))) {
    http_response_code(403);
    exit('forbidden');
}
header('X-Content-Type-Options: nosniff');
$oc = overlay_config();
$cfgHash = substr(md5(json_encode($oc)), 0, 8);

/* ---- data endpoint ---- */
if (($_GET['data'] ?? '') === '1') {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $status = cached('overlay-status:' . cam_id(), 2, fn() => agent('GET', '/status'));
    $addr   = (string) ($status['server'] ?? '');
    $out    = ['ok' => false, 'addr' => $addr];
    if ($addr !== '') {
        $s = resolve_server($addr);
        if ($s) {
            $out = [
                'ok' => true, 'addr' => $addr, 'id' => $s['id'] ?? null,
                'hostname_html' => server_name_html($s),
                'map' => $s['current_map'] ?? ($status['telemetry']['map'] ?? ''),
                'players' => (int) ($s['current_players'] ?? 0),
                'max_players' => (int) ($s['max_players'] ?? 0),
                'mod' => $s['mod_name'] ?? ($s['mod'] ?? ''),
            ];
        } else {
            $out['map'] = (string) ($status['telemetry']['map'] ?? '');
        }
    }
    if ($oc['show_stats']) {
        $out['online'] = online_stats();
    }
    $out['cfg'] = $cfgHash;   // lets the overlay detect a settings change and reload
    echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/* ---- display ---- */
$tok = $token !== '' ? '&token=' . rawurlencode($token) : '';
$acc = preg_match('/^#[0-9a-fA-F]{6}$/', $oc['accent']) ? $oc['accent'] : '#e3261c';
$edge = $oc['anchor'] === 'top' ? 'top' : 'bottom';
$bgA = sprintf('%.2f', $oc['opacity'] / 100);
$scale = $oc['scale'] / 100;
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta http-equiv="Cache-Control" content="no-store, no-cache, must-revalidate">
<meta http-equiv="Pragma" content="no-cache">
<meta http-equiv="Expires" content="0">
<title>WolfTV Overlay</title>
<style>
  * { margin:0; padding:0; box-sizing:border-box; }
  html,body { background:transparent; font-family:'Segoe UI',system-ui,sans-serif;
              overflow:hidden; -webkit-font-smoothing:antialiased; }
  .wrap { position:fixed; left:<?= $oc['pos_x'] ?>px; <?= $edge ?>:<?= $oc['pos_y'] ?>px;
          transform:scale(<?= $scale ?>); transform-origin:<?= $edge ?> left;
          display:flex; flex-direction:column; gap:8px;
          opacity:0; transition:opacity .5s ease; }
  .wrap.on { opacity:1; }
  .bar { display:flex; align-items:stretch; border-radius:10px; overflow:hidden;
         border:1px solid rgba(255,255,255,.10); background:rgba(18,23,30,<?= $bgA ?>);
         box-shadow:0 6px 24px rgba(0,0,0,.45); }
  .logo { background:<?= $acc ?>; color:#1a1205; display:flex; align-items:center;
          padding:0 18px; font-weight:600; font-size:17px; letter-spacing:1px;
          font-family:'Consolas',monospace; }
  .logo b { color:#7a1f1f; }
  .logo img { height:34px; display:block; }
  .logo.brand { background:transparent; padding:0 6px 0 10px; }
  .logo.brand img { height:46px; }
  .seg { display:flex; align-items:center; gap:22px; padding:14px 22px; min-width:0; flex:1; }
  .cell { min-width:0; } .cell.fixed { flex-shrink:0; }
  .label { color:#7a8492; font-size:10px; letter-spacing:2.5px;
           font-family:'Consolas',monospace; margin-bottom:4px; }
  .value { font-size:18px; font-weight:600; color:#e8e6dd;
           white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .value.mono { font-family:'Consolas',monospace; }
  .value .max { color:#7a8492; }
  .divider { width:1px; align-self:center; height:38px;
             background:rgba(255,255,255,.10); flex-shrink:0; }
  .connect { display:flex; align-items:center; gap:10px; padding:0 22px;
             border-left:1px solid rgba(255,255,255,.10); flex-shrink:0; }
  .connect .dot { width:9px; height:9px; border-radius:50%; background:#4bcf7a;
                  box-shadow:0 0 8px #4bcf7a; flex-shrink:0; }
  .footer { display:flex; align-items:center; justify-content:space-between;
            padding:0 6px; font-family:'Consolas',monospace; font-size:13px; }
  .footer .brand span { color:#7a8492; }
  .footer .stats { display:flex; gap:18px; color:#7a8492; }
  .footer .stats b { color:#c9cdd4; }
  .motw { display:flex; align-items:center; gap:10px; padding:0 22px;
          border-left:1px solid rgba(255,255,255,.10); flex-shrink:0; }
</style>
</head>
<body data-cfg="<?= $cfgHash ?>">
  <div class="wrap" id="wrap">
    <div class="bar">
      <?php if ($oc['logo_mode'] === 'image' && $oc['logo_url'] !== ''): ?>
      <div class="logo"><img src="<?= h($oc['logo_url']) ?>" alt="logo"></div>
      <?php elseif ($oc['logo_mode'] === 'text'): ?>
      <div class="logo">WOLF<b>TV</b></div>
      <?php else: ?>
      <div class="logo brand"><img src="<?= asset('assets/img/badge.png') ?>" alt="WolfTV"></div>
      <?php endif; ?>
      <div class="seg">
        <div class="cell" id="serverCell" <?= $oc['show_server'] ? '' : 'style="display:none"' ?>>
          <div class="label">SERVER</div><div class="value" id="server">—</div>
        </div>
        <div class="divider"></div>
        <div class="cell fixed" id="mapCell" <?= $oc['show_map'] ? '' : 'style="display:none"' ?>>
          <div class="label">MAP</div><div class="value mono" id="map">—</div>
        </div>
        <div class="divider"></div>
        <div class="cell fixed" id="pcell" <?= $oc['show_players'] ? '' : 'style="display:none"' ?>>
          <div class="label">PLAYERS</div><div class="value mono" id="players">—</div>
        </div>
      </div>
      <?php if ($oc['show_motw']): ?>
      <div class="motw">
        <i class="label" style="font-style:normal">MAP OF THE WEEK</i>
        <div class="cell fixed"><div class="value mono" style="color:<?= $acc ?>" id="motw"><?= h($oc['motw_map'] ?: '—') ?></div></div>
      </div>
      <?php endif; ?>
      <div class="connect" id="connectBox" style="background:<?= $acc ?>1a;<?= $oc['show_connect'] ? '' : 'display:none' ?>">
        <div class="dot"></div>
        <div class="cell fixed"><div class="label">CONNECT</div>
          <div class="value mono" id="connect" style="color:<?= $acc ?>">—</div></div>
      </div>
    </div>
    <div class="footer" id="footer" <?= $oc['show_stats'] ? '' : 'style="display:none"' ?>>
      <div class="brand" style="color:<?= $acc ?>"><?= h($oc['footer_text']) ?></div>
      <div class="stats">
        <span><b id="stServers">—</b> servers</span><span><b id="stPlayers">—</b> online</span>
      </div>
    </div>
  </div>
<script>
const WITH_STATS = <?= $oc['show_stats'] ? 'true':'false' ?>;
const REFRESH = <?= $oc['refresh_sec'] ?> * 1000;
const CYCLE = <?= $oc['cycle'] ? 'true':'false' ?>;
const CYCLE_EVERY = <?= $oc['cycle_every'] ?> * 1000;
const CYCLE_SHOW = <?= $oc['cycle_show'] ?> * 1000;
const CFG = '<?= $cfgHash ?>';
const DATA_URL = 'overlay.php?data=1<?= $tok ?><?= cam_param('&') ?>&_=' ;
const wrap = document.getElementById('wrap');
const num = n => Number(n||0).toLocaleString('en-US');
let hasData = false;

async function tick(){
  try {
    const d = await (await fetch(DATA_URL + Date.now(), {cache:'no-store'})).json();
    hasData = !!(d.ok || d.addr);
    if (hasData) {
      const sv=document.getElementById('server'); if(sv) sv.innerHTML=d.hostname_html||'—';
      const mp=document.getElementById('map'); if(mp) mp.textContent=d.map||'—';
      const pc=document.getElementById('pcell');
      if (pc && pc.style.display!=='none' && d.max_players)
        document.getElementById('players').innerHTML=num(d.players)+'<span class="max">/'+num(d.max_players)+'</span>';
      const cb=document.getElementById('connectBox');
      if (cb && cb.style.display!=='none' && d.addr)
        document.getElementById('connect').textContent='/connect '+d.addr;
    }
    if (WITH_STATS && d.online) {
      document.getElementById('stServers').textContent=num(d.online.servers);
      document.getElementById('stPlayers').textContent=num(d.online.players);
    }
    // self-heal: if the panel settings changed, reload so new layout applies
    if (d.cfg && d.cfg !== CFG) location.reload();
  } catch(e){ hasData=false; }
  if (!CYCLE) wrap.classList.toggle('on', hasData);
}

function cycleLoop(){
  if (!CYCLE) return;
  const showIt = () => {
    if (hasData) wrap.classList.add('on');
    setTimeout(()=>wrap.classList.remove('on'), CYCLE_SHOW);
  };
  showIt();
  setInterval(showIt, CYCLE_EVERY);
}

tick();
setInterval(tick, REFRESH);
cycleLoop();
</script>
</body>
</html>