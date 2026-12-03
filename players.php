<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();

if (($_GET['ajax'] ?? '') === 'players') {
    json_out(agent_clean(agent('GET', '/players')));
}
if (($_POST['ajax'] ?? '') === 'follow') {
    require_role('operator');
    csrf_check();
    $slot = (int)($_POST['slot'] ?? -1);
    if ($slot < 0 || $slot > 63) {
        json_out(['error' => 'invalid slot'], 400);
    }
    $res = agent('POST', '/follow', ['slot' => $slot]);
    if (!agent_error($res)) {
        activity('follow slot ' . $slot . ' by ' . actor());
    }
    json_out(agent_clean($res));
}

page_head('Players');
$canFollow = role_at_least('operator');
?>
<div class="card">
  <h2>Players</h2>
  <p class="dim">Live roster from the client.<?= $canFollow ? ' Click Follow to point the camera at a player (pauses the auto-director for a hold window).' : '' ?></p>
  <p><span class="dim mono">SERVER</span> <b id="srv" class="mono">–</b></p>
  <table id="players">
    <thead><tr><th>Slot</th><th>Team</th><th>Player</th><th>Ping</th><th></th></tr></thead>
    <tbody></tbody>
  </table>
</div>

<script>
const CAN_FOLLOW = <?= $canFollow ? 'true' : 'false' ?>;
async function follow(slot){
  const res = await postForm('players.php', {ajax:'follow', slot});
  if (res.error) alert('Follow failed: ' + res.error);
  load();
}
async function load(){
  const d = await getJSON('players.php?ajax=players');
  document.getElementById('srv').textContent = d.server || '–';
  const tb = document.querySelector('#players tbody');
  if (d.error) { tb.innerHTML = '<tr><td colspan="5" class="dim">'+esc(d.error)+'</td></tr>'; return; }
  const players = (d.players||[]).slice().sort((a,b)=>a.slot-b.slot);
  if (!players.length) { tb.innerHTML = '<tr><td colspan="5" class="dim">No players / client not linked</td></tr>'; return; }
  tb.innerHTML = players.map(p => {
    const btn = CAN_FOLLOW
      ? '<button class="sec" data-slot="'+(parseInt(p.slot,10)||0)+'">'+(p.current?'▶ following':'Follow')+'</button>'
      : '';
    return '<tr'+(p.current?' class="hl"':'')+'><td class="mono dim">'+esc(p.slot)+'</td>'+
      '<td class="t-'+esc(p.team)+' mono">'+esc(p.team)+'</td>'+
      '<td>'+etColor(p.name)+(p.bot?'<span class="tag-bot">BOT</span>':'')+'</td>'+
      '<td class="mono dim">'+esc(p.ping||0)+'</td><td>'+btn+'</td></tr>';
  }).join('');
}
document.querySelector('#players tbody').addEventListener('click', e => {
  const b = e.target.closest('button[data-slot]');
  if (b) follow(b.dataset.slot);
});
poll(load, 3000);
</script>
<?php
page_foot();
