<?php
require __DIR__ . '/inc/bootstrap.php';
cam_init_public();   // ?cam=N (never the session)

/*
 * Public watch page: the Twitch stream plus the merged chat of the game, this
 * page and Twitch. No login. Visitors pick a name and write into the game;
 * the agent sanitises and paces what reaches the server (see inc/chat.php).
 */
$ws = chat_web_settings();
if (!$ws['page']) {
    http_response_code(404);
    exit('not found');
}
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

/* ---- chat feed ---- */
if (($_GET['chat'] ?? '') === '1') {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $feed = chat_agent_feed();
    $since = max(0, (int) ($_GET['since'] ?? 0));
    if (isset($feed['error'])) {
        echo json_encode(['ok' => false, 'seq' => $since, 'messages' => [], 'can_send' => false]);
        exit;
    }
    $seq = (int) ($feed['seq'] ?? 0);
    if ($seq < $since) {
        $since = 0;   // agent restarted: its sequence starts over
    }
    echo json_encode([
        'ok'       => true,
        'seq'      => $seq,
        'reset'    => $since === 0,
        'messages' => chat_public_messages($feed, $since, (bool) $ws['show_twitch']),
        'can_send' => $ws['send'] && !empty($feed['web_to_et']),
        'server_chat' => !isset($feed['server_chat']) || !empty($feed['server_chat']),
        'max_len'  => (int) ($feed['max_len'] ?? 100),
    ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/* ---- viewer vote (next server) ---- */
if (($_GET['vote'] ?? '') === '1') {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $v = cached('watch:vote:' . cam_id(), 2, function () {
        $r = agent('GET', '/vote', null, 5);
        return agent_error($r) ? ['open' => false] : $r;
    });
    $out = ['open' => !empty($v['open']), 'id' => (int) ($v['id'] ?? 0)];
    if ($out['open'] || !empty($v['winner'])) {
        $out['title'] = (string) ($v['title'] ?? '');
        $out['total'] = (int) ($v['total'] ?? 0);
        $out['ends_in_sec'] = (int) ($v['ends_in_sec'] ?? 0);
        $out['options'] = array_map(fn($o) => ['n' => (int) $o['n'], 'label' => (string) $o['label'], 'votes' => (int) $o['votes']],
            (array) ($v['options'] ?? []));
        if (!empty($v['winner'])) {
            $out['winner'] = (int) $v['winner']['n'];
        }
        $out['closed_ago'] = !$out['open'] ? time() - (int) ($v['ends'] ?? 0) : 0;
    }
    echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['vote'])) {
    header('Content-Type: application/json');
    if ($e = chat_form_token_error((string) ($_POST['t'] ?? ''))) {
        echo json_encode(['ok' => false, 'msg' => $e]);
        exit;
    }
    $ipId = chat_ip_id();
    if (in_array($ipId, chat_bans()['ips'], true)) {
        echo json_encode(['ok' => false, 'msg' => 'You cannot vote here.']);
        exit;
    }
    $stamp = cache_dir() . '/vote-rl-' . md5($ipId);
    if (time() - (int) @filemtime($stamp) < 3) {
        echo json_encode(['ok' => false, 'msg' => 'One moment, please.']);
        exit;
    }
    @touch($stamp);
    if (agent_down_reason()) {
        echo json_encode(['ok' => false, 'msg' => 'The broadcast is not reachable right now.']);
        exit;
    }
    $r = agent('POST', '/vote/cast', ['voter' => $ipId, 'n' => (int) $_POST['vote']], 5);
    $err = agent_error($r);
    echo json_encode(['ok' => !$err, 'msg' => $err ? ucfirst($err) . '.' : 'Thanks — your vote counts.']);
    exit;
}

/* ---- send ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    [$ok, $msg] = chat_web_send((string) ($_POST['name'] ?? ''), (string) ($_POST['text'] ?? ''),
                                (string) ($_POST['t'] ?? ''), (string) ($_POST['website'] ?? ''));
    echo json_encode(['ok' => $ok, 'msg' => $msg]);
    exit;
}

$channel = cam_twitch();
$player  = chat_twitch_player($channel);
send_page_headers();
?><!DOCTYPE html>
<html lang="en">
<head>
<?php head_common('Watch'); ?>
<script src="<?= asset('assets/panel.js') ?>"></script>
<style>
body.watch { min-height: 100vh; display: flex; flex-direction: column; }
.wtop { display: flex; align-items: center; gap: 14px; padding: 10px 18px; border-bottom: 1px solid var(--line); background: rgba(13,15,18,.92); }
.wtop img { height: 34px; display: block; }
.wtop .live { font: 700 11px var(--mono, monospace); letter-spacing: .12em; color: #fff; background: var(--live, #ff4a3d); border-radius: 4px; padding: 2px 7px; }
.wtop .sp { flex: 1; }
.wtop a.panel { color: var(--dim); font-size: 13px; text-decoration: none; }
.wtop a.panel:hover { color: var(--ink); }
.wgrid { flex: 1; display: grid; grid-template-columns: 1fr 360px; gap: 0; min-height: 0; }
.wplayer { background: #000; display: flex; align-items: center; justify-content: center; padding: 14px; }
.wplayer .frame { width: 100%; max-width: 1600px; aspect-ratio: 16 / 9; position: relative; }
.wplayer iframe { position: absolute; inset: 0; width: 100%; height: 100%; border: 0; border-radius: 6px; }
.wplayer .none { color: var(--dim); text-align: center; }
.wchat { display: flex; flex-direction: column; border-left: 1px solid var(--line); background: var(--card, #151a22); min-height: 0; height: calc(100vh - 55px); }
.wchat h2 { margin: 0; padding: 12px 14px; font-size: 13px; letter-spacing: .1em; text-transform: uppercase; border-bottom: 1px solid var(--line); display: flex; gap: 8px; align-items: center; }
.wchat h2 .st { margin-left: auto; font: 500 11px var(--mono, monospace); color: var(--dim); text-transform: none; letter-spacing: 0; }
#msgs { flex: 1; overflow-y: auto; padding: 8px 12px; font-size: 14px; line-height: 1.45; }
.m { padding: 3px 0; word-wrap: break-word; }
.m .src { display: inline-block; min-width: 46px; font: 700 10px var(--mono, monospace); letter-spacing: .05em; border-radius: 3px; padding: 1px 4px; margin-right: 6px; text-align: center; vertical-align: 1px; }
.m .src.et { background: #3a2a12; color: #e8b53f; }
.m .src.web { background: #12283a; color: #4a9fd5; }
.m .src.twitch { background: #2a1846; color: #b98cff; }
.m .nm { font-weight: 700; }
.m .bd { font: 600 9px var(--mono, monospace); color: var(--dim); border: 1px solid var(--line); border-radius: 3px; padding: 0 3px; margin-right: 4px; text-transform: uppercase; vertical-align: 1px; }
.m .ingame { color: var(--dim); font-size: 11px; margin-left: 4px; }
.m.empty { color: var(--dim); text-align: center; padding: 30px 0; }
#form { border-top: 1px solid var(--line); padding: 10px 12px; display: grid; gap: 6px; }
#form input { width: 100%; }
#form .row { display: flex; gap: 6px; }
#form .row input { flex: 1; }
#form .hint { font-size: 11px; color: var(--dim); min-height: 14px; }
#form .hint.err { color: var(--live, #ff4a3d); }
#form .off { font-size: 12px; color: var(--warn, #e5a83b); background: rgba(229,168,59,.08); border: 1px solid rgba(229,168,59,.35); border-radius: 6px; padding: 7px 9px; }
#vote { border-bottom: 1px solid var(--line); padding: 10px 12px; font-size: 13px; }
#vote .vt { font-weight: 700; display: flex; gap: 8px; align-items: center; margin-bottom: 6px; }
#vote .vt .left { margin-left: auto; font: 500 11px var(--mono, monospace); color: var(--dim); }
#vote button.opt { display: block; width: 100%; text-align: left; position: relative; overflow: hidden; margin: 4px 0; padding: 6px 8px;
  background: var(--bg, #0d0f12); border: 1px solid var(--line); color: var(--ink); border-radius: 6px; cursor: pointer; font-size: 12px; }
#vote button.opt .bar { position: absolute; inset: 0 auto 0 0; background: rgba(255,74,61,.18); z-index: 0; transition: width .4s; }
#vote button.opt span { position: relative; z-index: 1; }
#vote button.opt .n { float: right; font-family: var(--mono, monospace); color: var(--dim); }
#vote button.opt.mine { border-color: var(--live, #ff4a3d); }
#vote button.opt.win { border-color: #3fb950; }
#vote .vh { font-size: 11px; color: var(--dim); }
.hp { position: absolute; left: -9999px; width: 1px; height: 1px; overflow: hidden; }
.wtop .tagline { font-size: 13px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; min-width: 0; }
@media (min-width: 1800px) {
  .wgrid { grid-template-columns: 1fr 420px; }
}
/* phone / tablet: player on top, stays in view; the chat fills the rest of the screen */
@media (max-width: 900px) {
  .wgrid { grid-template-columns: 1fr; display: flex; flex-direction: column; }
  .wplayer { padding: 0; position: sticky; top: 0; z-index: 2; }
  .wplayer iframe { border-radius: 0; }
  .wchat { flex: 1; height: auto; min-height: 50vh; border-left: 0; border-top: 1px solid var(--line); }
  #form input, #form button { font-size: 16px; }   /* no iOS zoom on focus */
  #vote button.opt { padding: 10px 10px; font-size: 14px; }
}
@media (max-width: 560px) {
  .wtop { padding: 8px 12px; gap: 10px; }
  .wtop img { height: 28px; width: auto; }
  .wtop .tagline { display: none; }
}
</style>
</head>
<body class="watch">
<header class="wtop">
  <img src="<?= asset('assets/img/badge.png') ?>" alt="WolfTV" width="136" height="34">
  <span class="live">LIVE</span>
  <span class="dim tagline">24/7 Wolfenstein: Enemy Territory</span>
  <span class="sp"></span>
  <a class="panel" href="index.php">Panel</a>
</header>
<div class="wgrid">
  <div class="wplayer">
    <?php if ($player !== ''): ?>
      <div class="frame"><iframe src="<?= h($player) ?>" allowfullscreen title="Twitch stream"></iframe></div>
    <?php else: ?>
      <div class="none">The stream player appears here once a Twitch channel is set in the panel.</div>
    <?php endif; ?>
  </div>
  <aside class="wchat">
    <div id="vote" hidden></div>
    <h2>Chat <span class="st" id="st">connecting…</span></h2>
    <div id="msgs"><div class="m empty">No messages yet.</div></div>
    <form id="form" autocomplete="off" hidden>
      <input id="name" maxlength="<?= CHAT_NAME_MAX ?>" placeholder="Your name" aria-label="Your name">
      <div class="row">
        <input id="text" maxlength="200" placeholder="Say something in the game…" aria-label="Message">
        <button type="submit" id="send">Send</button>
      </div>
      <input class="hp" id="website" tabindex="-1" aria-hidden="true">
      <div class="hint" id="hint">Messages appear in the game as <b>[Web] name: text</b>. Be nice.</div>
      <div class="off" id="off" hidden>Chat into the game is switched off on this server — you can still read along.</div>
    </form>
  </aside>
</div>
<script>
const WATCH = <?= json_encode('watch.php' . cam_param()) ?>;
const TOKEN = <?= json_encode(chat_form_token()) ?>;
const msgs = document.getElementById('msgs'), st = document.getElementById('st');
const form = document.getElementById('form'), hint = document.getElementById('hint');
const nameEl = document.getElementById('name'), textEl = document.getElementById('text');
let seq = 0, first = true;
nameEl.value = localStorage.getItem('wtv-chat-name') || '';

function fmtTime(ms) { const d = new Date(ms); return d.toLocaleTimeString([], {hour: '2-digit', minute: '2-digit'}); }

function addMsg(m) {
  const empty = msgs.querySelector('.empty'); if (empty) empty.remove();
  const atBottom = msgs.scrollHeight - msgs.scrollTop - msgs.clientHeight < 40;
  const d = document.createElement('div');
  d.className = 'm';
  d.title = fmtTime(m.time);
  const label = {et: 'GAME', web: 'WEB', twitch: 'TWITCH'}[m.source] || m.source;
  // name/text arrive as escaped HTML from the panel (et colour spans only)
  d.innerHTML = '<span class="src ' + esc(m.source) + '">' + label + '</span>'
    + (m.badge ? '<span class="bd">' + esc(m.badge) + '</span>' : '')
    + '<span class="nm">' + m.name + '</span>: ' + m.text
    + (m.to_et ? '<span class="ingame" title="said in the game">↗ in game</span>' : '');
  msgs.appendChild(d);
  while (msgs.children.length > 250) msgs.firstChild.remove();
  if (atBottom || first) msgs.scrollTop = msgs.scrollHeight;
}

async function load() {
  const r = await getJSON(WATCH + (WATCH.includes('?') ? '&' : '?') + 'chat=1&since=' + seq);
  if (!r.ok) { st.textContent = 'chat offline'; form.hidden = true; return; }
  if (r.reset && seq !== 0) { msgs.innerHTML = ''; }
  (r.messages || []).forEach(addMsg);
  seq = r.seq;
  first = false;
  st.textContent = !r.can_send ? 'read only' : (r.server_chat ? 'live' : 'chat off on this server');
  form.hidden = !r.can_send;
  const off = !r.server_chat;
  document.getElementById('off').hidden = !off;
  hint.hidden = off;
  nameEl.disabled = textEl.disabled = document.getElementById('send').disabled = off;
  if (r.max_len) textEl.maxLength = Math.min(200, r.max_len);
}
poll(load, 3000);

/* viewer vote */
const voteEl = document.getElementById('vote');
let myVote = JSON.parse(localStorage.getItem('wtv-vote') || '{}');
function fmtLeft(s) { return s >= 60 ? Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0') : s + ' s'; }
async function loadVote() {
  let v;
  try { v = await getJSON(WATCH + (WATCH.includes('?') ? '&' : '?') + 'vote=1'); } catch (e) { return; }
  if (!v.options || (!v.open && v.closed_ago > 300)) { voteEl.hidden = true; return; }
  voteEl.hidden = false;
  const total = Math.max(1, v.total);
  const mine = myVote.id === v.id ? myVote.n : 0;
  voteEl.innerHTML = '<div class="vt">🗳️ ' + esc(v.title) + '<span class="left">' + (v.open ? fmtLeft(v.ends_in_sec) + ' left' : 'vote over') + '</span></div>'
    + v.options.map(o => '<button class="opt' + (o.n === mine ? ' mine' : '') + (o.n === v.winner ? ' win' : '') + '" data-n="' + o.n + '"' + (v.open ? '' : ' disabled') + '>'
      + '<i class="bar" style="width:' + Math.round(o.votes / total * 100) + '%"></i><span>' + o.n + ') ' + esc(o.label) + '</span><span class="n">' + o.votes + '</span></button>').join('')
    + '<div class="vh" id="vh">' + (v.open ? 'Click to vote — or type <b>!vote ' + v.options[0].n + '</b> in the Twitch chat. ' + v.total + ' votes so far.' : v.total + ' votes — the stream switches to the winner.') + '</div>';
  voteEl.querySelectorAll('button.opt').forEach(b => b.addEventListener('click', () => castVote(v.id, +b.dataset.n)));
}
async function castVote(id, n) {
  const fd = new FormData(); fd.append('vote', n); fd.append('t', TOKEN);
  let r;
  try { r = await (await fetch(WATCH, {method: 'POST', body: fd})).json(); } catch (e) { r = {ok: false, msg: 'network error'}; }
  if (r.ok) { myVote = {id: id, n: n}; localStorage.setItem('wtv-vote', JSON.stringify(myVote)); }
  await loadVote();
  const vh = document.getElementById('vh'); if (vh) { vh.textContent = r.msg || ''; vh.style.color = r.ok ? '' : 'var(--live, #ff4a3d)'; }
}
poll(loadVote, 4000);

form.addEventListener('submit', async e => {
  e.preventDefault();
  const name = nameEl.value.trim(), text = textEl.value.trim();
  if (!name) { nameEl.focus(); return; }
  if (!text) return;
  localStorage.setItem('wtv-chat-name', name);
  const btn = document.getElementById('send');
  btn.disabled = true;
  const fd = new FormData();
  fd.append('name', name); fd.append('text', text); fd.append('t', TOKEN);
  fd.append('website', document.getElementById('website').value);
  let r;
  try { r = await (await fetch(WATCH, {method: 'POST', body: fd})).json(); } catch (e) { r = {ok: false, msg: 'network error'}; }
  btn.disabled = false;
  hint.className = 'hint' + (r.ok ? '' : ' err');
  hint.textContent = r.msg || '';
  if (r.ok) { textEl.value = ''; load(); }
});
</script>
</body>
</html>
