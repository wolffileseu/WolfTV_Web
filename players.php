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
    json_out(agent_clean(agent('POST', '/follow', ['slot' => $slot])));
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
const CSRF = <?= json_encode(csrf_token()) ?>;
const esc = s => (s||'').replace(/[&<>]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;'}[c]));
function etColor(s){
  if(!s) return '';
  const c={'0':'#000','1':'#e0685a','2':'#4bcf7a','3':'#e8b53f','4':'#4a9fd5',
           '5':'#4ad5d5','6':'#b98cff','7':'#e8e6dd','8':'#e08a3c','9':'#9c987f'};
  let o='',i=0; s=esc(s);
  while(i<s.length){
    if(s[i]==='^'&&i+1<s.length){o+='</span><span style="color:'+(c[s[i+1]]||'#e8e6dd')+'">';i+=2;}
    else o+=s[i++];
  }
  return '<span>'+o+'</span>';
}
async function follow(slot){
  const fd=new FormData();
  fd.append('ajax','follow'); fd.append('slot',slot); fd.append('csrf',CSRF);
  await fetch('players.php',{method:'POST',body:fd});
  load();
}
async function load(){
  try{
    const r=await fetch('players.php?ajax=players');
    const d=await r.json();
    document.getElementById('srv').textContent=d.server||'–';
    const tb=document.querySelector('#players tbody'); tb.innerHTML='';
    if(d.error){ tb.innerHTML='<tr><td colspan="5" class="dim">'+esc(d.error)+'</td></tr>'; }
    else{
      (d.players||[]).sort((a,b)=>a.slot-b.slot).forEach(p=>{
        const tr=document.createElement('tr');
        if(p.current) tr.style.background='rgba(232,181,63,.10)';
        const btn = CAN_FOLLOW
          ? '<button class="sec" onclick="follow('+p.slot+')">'+(p.current?'▶ following':'Follow')+'</button>'
          : '';
        tr.innerHTML='<td class="mono dim">'+p.slot+'</td>'+
          '<td class="t-'+esc(p.team)+' mono">'+esc(p.team)+'</td>'+
          '<td>'+etColor(p.name)+(p.bot?'<span class="tag-bot">BOT</span>':'')+'</td>'+
          '<td class="mono dim">'+(p.ping||0)+'</td><td>'+btn+'</td>';
        tb.appendChild(tr);
      });
      if(!(d.players||[]).length)
        tb.innerHTML='<tr><td colspan="5" class="dim">No players / client not linked</td></tr>';
    }
  }catch(e){}
  setTimeout(load, 3000);
}
load();
</script>
<?php
page_foot();
