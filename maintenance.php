<?php
/**
 * WolfTV Panel — agent maintenance (admin): version + self-update, restart,
 * config reload, Discord alert test, Twitch link, liveness and crash info.
 */
require __DIR__ . '/inc/bootstrap.php';
require_login();
require_role('admin');

if (($_GET['ajax'] ?? '') === 'status') {
    $st = agent('GET', '/status');
    if (isset($st['_error'])) {
        json_out(['error' => $st['_error']]);
    }
    json_out([
        'status' => agent_clean($st),
        'twitch' => agent_clean(agent('GET', '/twitch/status')),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = (string) ($_POST['do'] ?? '');
    switch ($do) {
        case 'update_check':
            $res = agent('GET', '/update?check=1', null, 20);
            if ($err = agent_error($res)) {
                flash('error', "Update check failed: $err");
            } elseif (!empty($res['available'])) {
                flash('warn', 'Update available: ' . ($res['latest'] ?? '?') . ' (running ' . ($res['current'] ?? '?') . ').');
            } else {
                flash('ok', 'Agent is up to date (' . ($res['current'] ?? '?') . ').');
            }
            break;
        case 'update_install':
            $res = agent_long('POST', '/update/install', []);
            if ($err = agent_error($res)) {
                flash('error', "Update install failed: $err");
                activity('agent update install failed: ' . $err, 'error');
            } else {
                flash('ok', 'Installed ' . ($res['installed'] ?? 'the update') . ' — the agent is restarting, ET keeps running.');
                activity('agent update ' . ($res['installed'] ?? '') . ' installed by ' . actor());
            }
            break;
        case 'restart':
            $res = agent('POST', '/restart', []);
            if ($err = agent_error($res)) {
                flash('error', "Restart refused: $err");
            } else {
                flash('ok', 'Agent restarting — ET and the stream keep running. Back in a few seconds.');
                activity('agent restart by ' . actor());
            }
            break;
        case 'reload':
            $res = agent('POST', '/reload', []);
            if ($err = agent_error($res)) {
                flash('error', "Reload failed: $err");
            } else {
                $ch = array_map('strval', (array) ($res['changed'] ?? []));
                $nr = array_map('strval', (array) ($res['needs_restart'] ?? []));
                $msg = 'Config reloaded' . ($ch ? ': ' . implode(', ', $ch) : ' — nothing changed') . '.';
                if ($nr) {
                    $msg .= ' Needs an agent restart: ' . implode(', ', $nr) . '.';
                }
                flash('ok', $msg);
                activity('agent config reloaded by ' . actor());
            }
            break;
        case 'alert_test':
            $res = agent('POST', '/alerts/test', [], 30);
            if ($err = agent_error($res)) {
                flash('error', "Alert test failed: $err");
            } else {
                flash('ok', 'Test alert sent — check the Discord channel.');
            }
            break;
        default:
            flash('error', 'Unknown action.');
    }
    redirect('maintenance.php');
}

$status = agent('GET', '/status');
$down   = isset($status['_error']);
$upd    = is_array($status['update'] ?? null) ? $status['update'] : [];
$alerts = is_array($status['alerts'] ?? null) ? $status['alerts'] : [];

/** One POST button. */
function mbtn(string $do, string $label, string $class = 'sec', string $confirm = ''): string
{
    $on = $confirm !== '' ? ' onsubmit="return confirm(' . h(json_encode($confirm)) . ')"' : '';
    return '<form method="post"' . $on . '>' . csrf_field()
         . '<input type="hidden" name="do" value="' . h($do) . '">'
         . '<button class="' . h($class) . '">' . h($label) . '</button></form>';
}

page_head('Agent');
?>
<div class="card">
  <h2>Agent</h2>
  <?php if ($down): ?>
    <p class="err">Agent unreachable: <?= h($status['_error']) ?></p>
    <p class="dim">URL: <span class="mono"><?= h((string) cfg('agent.url')) ?></span> — check it under Settings.</p>
  <?php else: ?>
  <table class="kv"><tbody>
    <tr><th>Version</th><td class="mono"><?= h((string)($status['agent_version'] ?? '?')) ?>
      <?php if (!empty($upd['available'])): ?>
        <span class="badge warn">update <?= h((string)($upd['latest'] ?? '')) ?></span>
        <?php if (!empty($upd['url'])): ?><a href="<?= h((string)$upd['url']) ?>" target="_blank" rel="noopener">release notes</a><?php endif; ?>
      <?php elseif (!empty($upd['latest'])): ?>
        <span class="badge on">up to date</span>
      <?php endif; ?>
      <?php if (!empty($upd['installing'])): ?><span class="badge warn">installing…</span><?php endif; ?>
    </td></tr>
    <tr><th>Update mode</th><td class="mono"><?= h((string)($upd['mode'] ?? '-')) ?>
      <?php if (!empty($upd['checked_at'])): ?><span class="dim">· checked <?= h((string)$upd['checked_at']) ?></span><?php endif; ?>
      <?php if (!empty($upd['error'])): ?><span class="err">· <?= h((string)$upd['error']) ?></span><?php endif; ?>
    </td></tr>
    <tr><th>Client</th><td class="mono"><?= h((string)($status['client_version'] ?? '-')) ?></td></tr>
    <tr><th>Uptime</th><td class="mono"><?= h(fmt_duration((int)($status['uptime_sec'] ?? 0))) ?></td></tr>
    <tr><th>Discord alerts</th><td>
      <?php if (!empty($alerts['enabled'])): $c = $alerts['counters'] ?? []; ?>
        <span class="badge on">on</span>
        <span class="dim mono">sent <?= (int)($c['sent'] ?? 0) ?> · failed <?= (int)($c['failed'] ?? 0) ?> · dropped <?= (int)($c['dropped'] ?? 0) ?> </span>
        <?php $today = is_array($alerts['events_today'] ?? null) ? array_filter($alerts['events_today']) : []; ?>
        <?php if ($today): ?><div class="dim mono" style="font-size:12px;margin-top:4px">today: <?php
            $parts = []; foreach ($today as $k => $n) { $parts[] = h((string)$k) . ' ' . (int)$n; } echo implode(' · ', $parts); ?></div><?php endif; ?>
      <?php else: ?><span class="dim">off</span><?php endif; ?>
    </td></tr>
    <tr><th>Twitch</th><td id="twitch" class="dim">…</td></tr>
  </tbody></table>

  <div class="btnrow" style="margin-top:16px">
    <?= mbtn('update_check', 'Check for update') ?>
    <?php if (!empty($upd['available'])): ?>
      <?= mbtn('update_install', 'Install ' . ($upd['latest'] ?? 'update'), '', 'Download, verify and install the agent update? The agent restarts; ET and the stream keep running.') ?>
    <?php endif; ?>
    <?= mbtn('reload', 'Reload config') ?>
    <?= mbtn('restart', 'Restart agent', 'sec', 'Restart the agent? ET and the stream keep running.') ?>
    <?php if (!empty($alerts['enabled'])): ?><?= mbtn('alert_test', 'Send test alert') ?><?php endif; ?>
  </div>
  <?php endif; ?>
</div>

<?php if (!$down): ?>
<div class="card">
  <h2>Health</h2>
  <div class="statusgrid" id="live"></div>
  <div id="health"></div>
</div>

<script>
async function refresh(){
  const d = await getJSON('maintenance.php?ajax=status');
  const live = document.getElementById('live');
  if (d.error) { live.innerHTML = '<div class="stat"><div class="k">agent</div><div class="v err">'+esc(d.error)+'</div></div>'; return; }
  const s = d.status || {};
  // liveness: seconds since each core loop last ticked
  const lv = s.liveness || {};
  live.innerHTML = Object.keys(lv).sort().map(k => {
    const v = Number(lv[k]);
    const cls = v > 60 ? 'err' : (v > 15 ? 'warn' : 'ok');
    return '<div class="stat"><div class="k">'+esc(k)+'</div><div class="v mono '+cls+'">'+(isFinite(v)?v.toFixed(0)+'s':'—')+'</div></div>';
  }).join('') || '<div class="stat"><div class="k">liveness</div><div class="v dim">not reported</div></div>';

  let h = '<table class="kv" style="margin-top:14px"><tbody>';
  h += '<tr><th>Pipe hangs</th><td class="mono">'+esc(s.pipe_hung_count||0)+(s.last_hung?' <span class="dim">· last: '+esc(s.last_hung.time||'')+' — '+esc(s.last_hung.reason||'')+'</span>':'')+'</td></tr>';
  h += '<tr><th>Console dropped lines</th><td class="mono">'+esc(s.console_dropped_lines||0)+'</td></tr>';
  if (s.stale) h += '<tr><th>Snapshot</th><td class="warn">cached, '+esc(s.stale_sec||0)+'s old — the agent is busy</td></tr>';
  const c = s.last_crash;
  if (c && c.time) {
    h += '<tr><th>Last crash</th><td><span class="mono">'+esc(c.time)+'</span> · '+esc(c.subsystem||'?')+
         ' · restarts '+esc(c.restart_count||0)+'<pre class="box" style="margin-top:8px">'+esc(c.summary||'')+
         (c.report_file?'\n\nreport: '+esc(c.report_file):'')+'</pre></td></tr>';
  } else {
    h += '<tr><th>Last crash</th><td class="dim">none</td></tr>';
  }
  document.getElementById('health').innerHTML = h + '</tbody></table>';

  const t = d.twitch || {};
  const tw = document.getElementById('twitch');
  if (t.error) tw.innerHTML = '<span class="err">'+esc(t.error)+'</span>';
  else if (!t.enabled) tw.textContent = 'not configured';
  else if (t.busy) tw.textContent = 'busy…';
  else tw.innerHTML = (t.authorized ? '<span class="badge on">authorized</span>' : '<span class="badge err">not authorized</span>')+
    (t.current_title ? ' <span class="mono">'+esc(t.current_title)+'</span>' : '')+
    (t.last_marker_at ? ' <span class="dim">· last marker '+esc(fmtAgo(t.last_marker_at))+'</span>' : '');
}
poll(refresh, 5000);
</script>
<?php endif; ?>
<?php
page_foot();
