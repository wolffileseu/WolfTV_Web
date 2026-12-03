<?php
/**
 * WolfTV Panel — system (admin): the panel's own self-update, and agent
 * maintenance: version + self-update, restart, config reload, Discord alert
 * test, Twitch link, liveness and crash info.
 */
require __DIR__ . '/inc/bootstrap.php';
require_login();
require_role('admin');

if (($_GET['ajax'] ?? '') === 'status') {
    $st = agent('GET', '/status');
    if ($err = agent_error($st)) {
        json_out(['error' => $err]);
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
        case 'panel_check':
            $r = update_check();
            if (!empty($r['error'])) {
                flash('error', 'Panel update check failed: ' . $r['error']);
            } elseif ($n = update_available()) {
                flash('warn', 'Panel update available: ' . $n['latest'] . '.');
            } else {
                flash('ok', 'Panel is up to date (' . WOLFTV_PANEL_VERSION . ').');
            }
            redirect('maintenance.php#panel');
        case 'panel_install':
            $r = update_install();
            flash($r['ok'] ? 'ok' : 'error', $r['msg'] . ($r['log'] ? ' (' . implode('; ', $r['log']) . ')' : ''));
            redirect('maintenance.php#panel');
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
$downErr = agent_error($status);
$down   = $downErr !== null;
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

page_head('System');
$pst   = update_state();
$pnew  = update_available();
$pfl   = update_preflight();
$baks  = glob(WOLFTV_ROOT . '/data/backups/*', GLOB_ONLYDIR) ?: [];
rsort($baks);
?>
<div class="card" id="panel">
  <h2>Panel</h2>
  <table class="kv"><tbody>
    <tr><th>Version</th><td class="mono"><?= h(WOLFTV_PANEL_VERSION) ?>
      <?php if ($pnew): ?><span class="badge warn">update <?= h((string) $pnew['latest']) ?></span>
      <?php elseif (!empty($pst['latest'])): ?><span class="badge on">up to date</span><?php endif; ?>
      <?php if (!empty($pst['url'])): ?><a href="<?= h((string) $pst['url']) ?>" target="_blank" rel="noopener">release</a><?php endif; ?>
    </td></tr>
    <tr><th>Releases from</th><td class="mono"><?= h(update_repo()) ?>
      <span class="dim">· <?= trim((string) cfg('update.github_token', '')) !== '' ? 'with token' : 'no token' ?></span></td></tr>
    <tr><th>Last check</th><td class="mono"><?= !empty($pst['checked_at']) ? h(date('Y-m-d H:i', (int) $pst['checked_at'])) : 'never' ?>
      <span class="dim">· the cron checks every 6 h</span>
      <?php if (!empty($pst['error'])): ?><div class="err" style="margin-top:4px"><?= h((string) $pst['error']) ?></div><?php endif; ?>
    </td></tr>
    <?php if ($baks): ?>
    <tr><th>Backups</th><td class="mono dim"><?= h(implode(', ', array_map('basename', $baks))) ?>
      <div style="font-size:11px">in data/backups/ — the files replaced by an update, newest <?= UPDATE_KEEP_BACKUPS ?> kept</div></td></tr>
    <?php endif; ?>
  </tbody></table>
  <?php if ($pnew && !empty($pnew['notes'])): ?>
    <details style="margin-top:10px"><summary class="dim">What's new in <?= h((string) $pnew['latest']) ?></summary>
      <pre class="box" style="margin-top:8px"><?= h((string) $pnew['notes']) ?></pre></details>
  <?php endif; ?>
  <?php if ($pnew && $pfl): ?>
    <p class="warn" style="margin-top:12px">Can't update from here: <?= h(implode(' ', $pfl)) ?></p>
  <?php endif; ?>
  <div class="btnrow" style="margin-top:14px">
    <?= mbtn('panel_check', 'Check for panel update') ?>
    <?php if ($pnew && !$pfl): ?>
      <?= mbtn('panel_install', 'Install panel ' . $pnew['latest'], '', 'Download, verify and install panel ' . $pnew['latest'] . '? config.php, data/ and install/ stay untouched; replaced files are backed up first.') ?>
    <?php endif; ?>
  </div>
  <p class="dim" style="font-size:12px;margin:10px 0 0">From a shell: <code>sudo -u www-data php <?= h(WOLFTV_ROOT) ?>/update.php --install</code></p>
</div>

<?php
$twRedirect = (is_https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost')
            . rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/twitch-connect.php';
$twSt = $down ? [] : agent_clean(agent('GET', '/twitch/status', null, 6));
?>
<div class="card" id="twitch-card">
  <h2>Twitch</h2>
  <?php if ($down): ?>
    <p class="dim">The agent is offline.</p>
  <?php else: ?>
  <table class="kv"><tbody>
    <tr><th>Connection</th><td class="mono"><?php
      if (!empty($twSt['login'])) {
          echo '<span class="badge on">' . h((string) $twSt['login']) . '</span> ';
      }
      echo !empty($twSt['authorized']) ? 'authorized' : (!empty($twSt['token_set']) ? 'token stored, not authorized yet' : '<span class="dim">not connected</span>');
      $sc = (array) ($twSt['scopes'] ?? []);
      if ($sc) {
          echo ' <span class="dim">· ' . h(implode(' ', $sc)) . '</span>';
          if (!in_array('chat:edit', $sc, true)) {
              echo ' <span class="warn">· no chat posting — connect again</span>';
          }
      }
    ?></td></tr>
    <tr><th>Twitch app</th><td class="mono"><?= !empty($twSt['client_id_set'])
        ? 'client ID ' . h(substr((string) ($twSt['client_id'] ?? ''), 0, 6)) . '… set' : '<span class="warn">no client ID / secret yet</span>' ?>
      <?php if (!empty($twSt['token_set'])): ?><span class="dim">· token stored in <?= h((string) ($twSt['token_source'] ?? 'config.json')) ?></span><?php endif; ?></td></tr>
  </tbody></table>

  <form method="post" action="twitch-connect.php" style="margin-top:14px">
    <?= csrf_field() ?><input type="hidden" name="do" value="start">
    <button type="submit"<?= empty($twSt['client_id_set']) ? ' disabled' : '' ?>>Connect with Twitch</button>
    <span class="dim" style="font-size:12px;margin-left:8px">log in as the <b>channel</b> account, click <i>Authorize</i> — that's all</span>
  </form>

  <details style="margin-top:14px"<?= empty($twSt['client_id_set']) ? ' open' : '' ?>>
    <summary class="dim">Twitch app (client ID / secret) — once</summary>
    <ol class="dim" style="font-size:13px;margin:10px 0">
      <li>Open <a href="https://dev.twitch.tv/console/apps" target="_blank" rel="noopener">dev.twitch.tv/console/apps</a> → <i>Register Your Application</i> (or <i>Manage</i> your existing one).</li>
      <li>Add these <b>OAuth Redirect URLs</b>: <code><?= h($twRedirect) ?></code> and <code>http://localhost:3000</code>. Category: <i>Broadcaster Suite</i>. Twitch only accepts <code>https://</code> here (or localhost).</li>
      <li>Copy the <b>Client ID</b>, create a <b>Client Secret</b>, paste both below.</li>
    </ol>
    <form method="post" action="twitch-connect.php" class="btnrow" style="flex-wrap:wrap">
      <?= csrf_field() ?><input type="hidden" name="do" value="app">
      <input name="client_id" placeholder="Client ID" autocomplete="off" style="min-width:240px">
      <input name="client_secret" type="password" placeholder="Client Secret" autocomplete="new-password" style="min-width:240px">
      <button class="sec" type="submit">Save in the agent</button>
    </form>
  </details>
  <p class="dim" style="font-size:12px;margin:12px 0 0">Alternative on the stream PC: type <code>twitch login</code> in the agent window.</p>
  <?php endif; ?>
</div>

<div class="card" id="agent">
  <h2>Agent</h2>
  <?php if ($down): ?>
    <p class="err">Agent: <?= h($downErr) ?></p>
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
