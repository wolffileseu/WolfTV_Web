<?php
/**
 * WolfTV Panel — system (admin): the panel's own self-update, and agent
 * maintenance: version + self-update, restart, config reload, Discord alert
 * test, Twitch link, stream target (service + key), stream quality
 * (resolution, fps, bitrate, encoder, GPU), liveness and crash info.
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
        case 'stream':
            $body = [
                'resolution'   => (string) ($_POST['resolution'] ?? ''),
                'fps'          => (int) ($_POST['fps'] ?? 0),
                'bitrate_kbps' => (int) ($_POST['bitrate_kbps'] ?? 0),
                'encoder'      => (string) ($_POST['encoder'] ?? ''),
                'preset'       => (string) ($_POST['preset'] ?? ''),
                'gpu_render'   => (string) ($_POST['gpu_render'] ?? ''),
            ];
            foreach (['overlay', 'logo'] as $k) {   // picture without OBS (agent 1.7+)
                if (in_array($_POST[$k] ?? '', ['on', 'off'], true)) {
                    $body[$k] = $_POST[$k];
                }
            }
            $res = agent('POST', '/stream/config', $body, 30);
            if ($err = agent_error($res)) {
                flash('error', "Stream settings refused: $err");
            } else {
                $notes = array_map('strval', (array) ($res['notes'] ?? []));
                flash('ok', 'Stream settings saved' . ($notes ? ': ' . implode('; ', $notes) : '') . '.');
                activity(sprintf('stream quality %s %d fps %d kbit/s, encoder %s by %s', $body['resolution'], $body['fps'],
                    $body['bitrate_kbps'], $body['encoder'], actor()));
            }
            redirect('maintenance.php#stream');
        case 'stream_target':   // agent 1.8+; the key is never echoed back or logged
            if (!empty($_POST['clear'])) {
                $body = ['clear' => true];
            } else {
                $body = [
                    'service' => (string) ($_POST['service'] ?? ''),
                    'server'  => trim((string) ($_POST['server'] ?? '')),
                    'key'     => trim((string) ($_POST['key'] ?? '')),
                ];
            }
            $res = agent('POST', '/stream/target', $body, 30);
            if ((int) ($res['_code'] ?? 0) === 404) {
                flash('error', 'This needs agent v1.8.0 or newer — install the agent update below.');
            } elseif ($err = agent_error($res)) {
                flash('error', "Stream target refused: $err");
            } else {
                $notes = array_map('strval', (array) ($res['notes'] ?? []));
                flash('ok', 'Stream target ' . (!empty($body['clear']) ? 'removed' : 'saved: ' . ($res['target'] ?? ''))
                    . ($notes ? ' — ' . implode('; ', $notes) : '') . '.');
                activity(!empty($body['clear']) ? 'stream target removed by ' . actor()
                    : sprintf('stream target set to %s (%s) by %s', $body['service'], (string) ($res['target'] ?? ''), actor()));
            }
            redirect('maintenance.php#target');
        case 'stream_hw':
            $res = agent_long('GET', '/stream/hw?refresh=1');
            if ($err = agent_error($res)) {
                flash('error', "Hardware detection failed: $err");
            } else {
                flash('ok', 'Hardware detected again: encoder ' . ($res['encoder_used'] ?? '?') . '.');
            }
            redirect('maintenance.php#stream');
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
$tg = $down ? [] : agent('GET', '/stream/target', null, 8);
$tgOld = !$down && (int) ($tg['_code'] ?? 0) === 404;
$tgErr = $down || $tgOld ? null : agent_error($tg);
$tgSvc = (array) ($tg['services'] ?? []);
$tgCur = (string) ($tg['service'] ?? 'twitch');
?>
<div class="card" id="target">
  <h2>Stream target</h2>
  <?php if ($down): ?>
    <p class="dim">The agent is offline.</p>
  <?php elseif ($tgOld): ?>
    <p class="dim">This needs agent v1.8.0 or newer — install the agent update below.</p>
  <?php elseif ($tgErr): ?>
    <p class="err"><?= h($tgErr) ?></p>
  <?php else: ?>
  <table class="kv"><tbody>
    <tr><th>Streams to</th><td class="mono"><?php
      $src = (string) ($tg['source'] ?? 'none');
      if ($src === 'none') {
          echo '<span class="warn">nowhere yet — set a service and stream key below</span>';
      } else {
          echo h((string) ($tg['target'] ?? '')) . ' <span class="dim">(' . ($src === 'panel' ? 'set here' : 'stream_url in the agent\'s config.json') . ')</span>';
      }
    ?></td></tr>
    <?php if (($tg['mode'] ?? '') === 'obs'): ?>
    <tr><th>OBS</th><td class="dim" style="font-size:13px">OBS streams: the target is written into OBS (Settings → Stream) and used from its next stream start.</td></tr>
    <?php endif; ?>
  </tbody></table>
  <style>
    #target .tgform{display:grid;gap:12px 18px;margin-top:16px}
    @media(min-width:760px){#target .tgform{grid-template-columns:1fr 2fr 2fr}}
    #target .tgform label{display:flex;flex-direction:column;gap:6px;font-size:13px;color:var(--dim)}
    #target .tgform select,#target .tgform input{width:100%}
  </style>
  <form method="post" class="tgform" autocomplete="off">
    <?= csrf_field() ?><input type="hidden" name="do" value="stream_target">
    <label>Service<select name="service" id="tg-svc"><?php foreach ($tgSvc as $sv): $id = (string) ($sv['id'] ?? ''); ?>
      <option value="<?= h($id) ?>" data-server="<?= h((string) ($sv['server'] ?? '')) ?>" data-hint="<?= h((string) ($sv['hint'] ?? '')) ?>"<?= $tgCur === $id ? ' selected' : '' ?>><?= h((string) ($sv['label'] ?? $id)) ?></option><?php endforeach; ?></select></label>
    <label><span>Server <small id="tg-srvhint"></small></span><input name="server" id="tg-srv" class="mono" placeholder="rtmp://…" value="<?= h($src === 'panel' ? (string) ($tg['server'] ?? '') : '') ?>"></label>
    <label><span>Stream key <small><?= !empty($tg['key_set']) ? '(stored — leave empty to keep it)' : '' ?></small></span>
      <input name="key" type="password" class="mono" autocomplete="new-password" placeholder="<?= !empty($tg['key_set']) ? '••••••••' : 'paste the stream key' ?>"></label>
    <div class="dim" id="tg-hint" style="grid-column:1/-1;font-size:12px"></div>
    <div class="btnrow" style="grid-column:1/-1"><button type="submit">Save target</button>
      <span class="dim" style="font-size:12px">the key stays on the agent (stream-target.json) and is never shown again; a running stream switches over in a few seconds</span></div>
  </form>
  <?php if ($src === 'panel'): ?>
  <form method="post" style="margin-top:10px" onsubmit="return confirm('Remove the target set here and go back to stream_url from the agent\'s config.json?')">
    <?= csrf_field() ?><input type="hidden" name="do" value="stream_target"><input type="hidden" name="clear" value="1">
    <button type="submit" class="sec">Remove (use config.json)</button>
  </form>
  <?php endif; ?>
  <script>
  (function () {
    var s = document.getElementById('tg-svc'), srv = document.getElementById('tg-srv'),
        sh = document.getElementById('tg-srvhint'), hint = document.getElementById('tg-hint');
    if (!s) return;
    function upd() {
      var o = s.options[s.selectedIndex], def = o.getAttribute('data-server');
      srv.placeholder = def || 'rtmp://… or rtmps://…';
      sh.textContent = def ? '(empty = ' + def + ')' : '(required)';
      hint.textContent = o.getAttribute('data-hint') || '';
    }
    var init = s.value, initSrv = srv.value;
    s.addEventListener('change', function () { srv.value = s.value === init ? initSrv : ''; upd(); });
    upd();
  })();
  </script>
  <?php endif; ?>
</div>

<?php
$sq = $down ? [] : agent('GET', '/stream/config', null, 8);
$sqOld = !$down && (int) ($sq['_code'] ?? 0) === 404;
$sqErr = $down || $sqOld ? null : agent_error($sq);
$eff = is_array($sq['effective'] ?? null) ? $sq['effective'] : [];
$hw  = is_array($sq['hw'] ?? null) ? $sq['hw'] : null;
$hasGPU = false;
foreach ((array) ($hw['gpus'] ?? []) as $g) {
    if (in_array($g['vendor'] ?? '', ['nvidia', 'intel', 'amd'], true)) {
        $hasGPU = true;
    }
}
$encLabel = ['auto' => 'auto (best available)', 'x264' => 'x264 — CPU', 'nvenc' => 'NVENC — NVIDIA',
             'vaapi' => 'VA-API — Intel/AMD (Linux)', 'qsv' => 'QuickSync — Intel (Windows)', 'amf' => 'AMF — AMD (Windows)'];
$bitrateHint = ['480p' => 1500, '540p' => 2000, '720p' => 3500, '900p' => 4500, '1080p' => 6000, '1440p' => 9000, '2160p' => 15000];
?>
<div class="card" id="stream">
  <h2>Stream quality</h2>
  <?php if ($down): ?>
    <p class="dim">The agent is offline.</p>
  <?php elseif ($sqOld): ?>
    <p class="dim">This needs agent v1.5.0 or newer — install the agent update below.</p>
  <?php elseif ($sqErr): ?>
    <p class="err"><?= h($sqErr) ?></p>
  <?php else: ?>
  <table class="kv"><tbody>
    <tr><th>Streaming</th><td class="mono"><?= h(['obs' => 'OBS', 'ffmpeg' => 'agent (ffmpeg, no OBS)', 'none' => 'nothing — no OBS and no stream URL'][$sq['mode'] ?? 'none'] ?? '-') ?></td></tr>
    <tr><th>Hardware</th><td class="mono"><?php
      if ($hw === null) {
          echo '<span class="dim">detecting…</span>';
      } else {
          $names = [];
          foreach ((array) ($hw['gpus'] ?? []) as $g) {
              $names[] = h((string) ($g['name'] ?? '?')) . ' <span class="dim">(' . h((string) ($g['vendor'] ?? '')) . ')</span>';
          }
          echo $names ? implode('<br>', $names) : '<span class="dim">no GPU</span>';
          echo '<div class="dim" style="font-size:12px;margin-top:4px">usable encoders: ' . h(implode(', ', (array) ($hw['encoders'] ?? []))) . '</div>';
      }
    ?></td></tr>
    <tr><th>In use</th><td class="mono"><?= h((string) ($eff['width'] ?? '?')) ?>×<?= h((string) ($eff['height'] ?? '?')) ?>
      · <?= (int) ($eff['fps'] ?? 0) ?> fps · <?= (int) ($eff['bitrate_kbps'] ?? 0) ?> kbit/s
      · encoder <b><?= h((string) ($sq['encoder_used'] ?? $eff['encoder'] ?? '?')) ?></b>
      <?php if (!empty($sq['encoder_note'])): ?><div class="warn" style="font-size:12px"><?= h((string) $sq['encoder_note']) ?></div><?php endif; ?>
      <div class="dim" style="font-size:12px">rendering: <?= h((string) ($sq['render'] ?? '-')) ?><?= !empty($sq['screen']) ? ' · virtual screen ' . h((string) $sq['screen']) : '' ?></div>
    </td></tr>
    <?php if (($sq['mode'] ?? '') === 'ffmpeg' && isset($sq['screen_control'])): $scc = (array) $sq['screen_control']; ?>
    <tr><th>On air</th><td class="mono"><?= h((string) ($scc['on_air'] ?? '-')) ?>
      <span class="dim" style="font-size:12px">(live / replay / standby picture — switched by the agent, no OBS needed)</span>
      <?php if (!empty($scc['error'])): ?><div class="warn" style="font-size:12px"><?= h((string) $scc['error']) ?></div><?php endif; ?>
    </td></tr>
    <?php endif; ?>
  </tbody></table>

  <?php if ($hw !== null && !$hasGPU && in_array($eff['resolution'] ?? '', ['900p', '1080p', '1440p', '2160p'], true)): ?>
    <p class="flash warn" style="margin-top:12px">No GPU: ET and the encoder run on the CPU. Above 720p that needs a strong CPU (8+ fast cores) — on 4 cores choose 720p.</p>
  <?php endif; ?>

  <style>
    #stream .sqform{display:grid;gap:12px 18px;margin-top:16px}
    @media(min-width:760px){#stream .sqform{grid-template-columns:repeat(3,1fr)}}
    #stream .sqform label{display:flex;flex-direction:column;gap:6px;font-size:13px;color:var(--dim)}
    #stream .sqform select,#stream .sqform input{width:100%}
  </style>
  <form method="post" class="sqform">
    <?= csrf_field() ?><input type="hidden" name="do" value="stream">
    <label>Resolution<select name="resolution" id="sq-res"><?php foreach ((array) ($sq['resolutions'] ?? []) as $r): ?>
      <option value="<?= h((string) $r) ?>"<?= ($eff['resolution'] ?? '') === $r ? ' selected' : '' ?> data-kbps="<?= (int) ($bitrateHint[$r] ?? 3500) ?>"><?= h((string) $r) ?></option><?php endforeach; ?></select></label>
    <label>Frames per second<select name="fps"><?php foreach ([24, 30, 48, 50, 60] as $f): ?>
      <option<?= (int) ($eff['fps'] ?? 30) === $f ? ' selected' : '' ?>><?= $f ?></option><?php endforeach; ?></select></label>
    <label>Bitrate (kbit/s)<input name="bitrate_kbps" id="sq-kbps" type="number" min="300" max="50000" step="100" value="<?= (int) ($eff['bitrate_kbps'] ?? 3500) ?>"></label>
    <label>Encoder<select name="encoder"><?php foreach ((array) ($sq['encoders'] ?? []) as $e):
        $usable = $e === 'auto' || $hw === null || in_array($e, (array) ($hw['encoders'] ?? []), true); ?>
      <option value="<?= h((string) $e) ?>"<?= ($eff['encoder'] ?? 'auto') === $e ? ' selected' : '' ?>><?= h($encLabel[$e] ?? $e) ?><?= $usable ? '' : ' — not available here' ?></option><?php endforeach; ?></select></label>
    <label><span>x264 preset <small>(CPU only)</small></span><select name="preset"><?php foreach ((array) ($sq['presets'] ?? []) as $p): ?>
      <option<?= ($eff['preset'] ?? 'veryfast') === $p ? ' selected' : '' ?>><?= h((string) $p) ?></option><?php endforeach; ?></select></label>
    <label><span>GPU rendering <small>(Linux)</small></span><select name="gpu_render"><?php foreach (['auto' => 'auto (GPU when there is one)', 'on' => 'on', 'off' => 'off (CPU, Mesa)'] as $k => $v): ?>
      <option value="<?= $k ?>"<?= ($eff['gpu_render'] ?? 'auto') === $k ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select></label>
    <?php if (($sq['mode'] ?? '') === 'ffmpeg' && isset($sq['screen_control'])): $sset = (array) ($sq['settings'] ?? []); ?>
    <label><span>Text overlay <small>(server, map, player)</small></span><select name="overlay"><?php foreach (['on' => 'on', 'off' => 'off'] as $k => $v): ?>
      <option value="<?= $k ?>"<?= (($sset['overlay'] ?? '') ?: 'on') === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
    <label><span>Logo <small>(top right; own: logo.png next to config.json)</small></span><select name="logo"><?php foreach (['on' => 'on', 'off' => 'off'] as $k => $v): ?>
      <option value="<?= $k ?>"<?= (($sset['logo'] ?? '') ?: 'on') === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
    <?php endif; ?>
    <div class="btnrow" style="grid-column:1/-1"><button type="submit">Apply</button>
      <span class="dim" style="font-size:12px">applies live: ET switches resolution, the stream restarts for a few seconds</span></div>
  </form>
  <div class="btnrow" style="margin-top:10px"><?= mbtn('stream_hw', 'Detect hardware again') ?>
    <span class="dim" style="font-size:12px">after adding a GPU or drivers (runs test encodes, takes a few seconds)</span></div>
  <script>
  (function () {
    var r = document.getElementById('sq-res'), k = document.getElementById('sq-kbps'), touched = false;
    if (!r || !k) return;
    k.addEventListener('input', function () { touched = true; });
    r.addEventListener('change', function () {
      if (!touched) k.value = r.options[r.selectedIndex].getAttribute('data-kbps');
    });
  })();
  </script>
  <?php endif; ?>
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
    <p class="dim">URL: <span class="mono"><?= h(cam()['url']) ?></span> — check it under Settings<?= cam_id() > 1 ? ' → Cameras' : '' ?>.</p>
  <?php else: ?>
  <table class="kv"><tbody>
    <tr><th>Version</th><td class="mono"><?= h((string)($status['agent_version'] ?? '?')) ?>
      <?php if (!empty($upd['available'])): ?>
        <span class="badge warn">update <?= h((string)($upd['latest'] ?? '')) ?></span>
        <?php if (ext_url((string) ($upd['url'] ?? '')) !== ''): ?><a href="<?= h(ext_url((string) $upd['url'])) ?>" target="_blank" rel="noopener">release notes</a><?php endif; ?>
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
