<?php
require __DIR__ . '/inc/bootstrap.php';
require_role('operator');

/*
 * Chat bridge: settings (admin), moderation and the merged chat (operator).
 * Agent-side settings live in the agent's chat.json (POST /chat/config);
 * panel-side ones (public page, cooldown, bans) in the settings table.
 */

/* ---- live chat for this page (all messages, incl. team chat) ---- */
if (($_GET['ajax'] ?? '') === 'feed') {
    $f = chat_agent_feed();
    if (isset($f['error'])) {
        json_out(['error' => $f['error']]);
    }
    $out = [];
    foreach (array_slice((array) ($f['messages'] ?? []), -120) as $m) {
        $et = ($m['source'] ?? '') === 'et';
        $out[] = [
            'time' => (int) ($m['time'] ?? 0), 'source' => (string) ($m['source'] ?? ''),
            'name' => $et ? et_color((string) ($m['name'] ?? '')) : h((string) ($m['name'] ?? '')),
            'text' => $et || !empty($m['to_et']) ? et_color((string) ($m['text'] ?? '')) : h((string) ($m['text'] ?? '')),
            'team' => !empty($m['team']), 'to_et' => !empty($m['to_et']), 'badge' => h((string) ($m['badge'] ?? '')),
            'server' => h((string) ($m['server'] ?? '')),
        ];
    }
    json_out(['messages' => $out, 'twitch' => $f['twitch'] ?? null, 'enabled' => !empty($f['enabled']),
              'server' => (string) ($f['server'] ?? ''), 'server_chat' => !isset($f['server_chat']) || !empty($f['server_chat'])]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = (string) ($_POST['do'] ?? '');
    $bans = chat_bans();
    switch ($do) {
        case 'save':
            require_role('admin');
            $ws = [
                'page'        => !empty($_POST['page']),
                'send'        => !empty($_POST['send']),
                'cooldown'    => max(0, min(3600, (int) ($_POST['cooldown'] ?? 20))),
                'show_twitch' => !empty($_POST['show_twitch']),
            ];
            setting_set('chat.web', json_encode($ws));
            $words = array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', (string) ($_POST['blocked_words'] ?? '')) ?: [])));
            $say = (string) ($_POST['twitch_say'] ?? 'mods');
            $agentCfg = [
                'enabled'             => !empty($_POST['enabled']),
                'web_to_et'           => !empty($_POST['web_to_et']),
                'twitch_channel'      => strtolower(trim((string) ($_POST['twitch_channel'] ?? ''))),
                'twitch_say'          => in_array($say, ['off', 'mods', 'vips', 'subs', 'everyone'], true) ? $say : 'mods',
                'twitch_command'      => trim((string) ($_POST['twitch_command'] ?? '!say')),
                'twitch_cooldown_sec' => (int) ($_POST['twitch_cooldown_sec'] ?? 30),
                'et_to_twitch'        => !empty($_POST['et_to_twitch']),
                'et_server_to_twitch' => !empty($_POST['et_server_to_twitch']),
                'say_interval_ms'     => (int) round(((float) ($_POST['say_interval'] ?? 2.5)) * 1000),
                'max_len'             => (int) ($_POST['max_len'] ?? 100),
                'blocked_words'       => $words,
            ];
            $rules = chat_server_rules();
            $rules['default'] = ($_POST['server_default'] ?? 'allow') === 'block' ? 'block' : 'allow';
            setting_set('chat.servers', json_encode($rules));
            $agentCfg += ['server_default' => $rules['default'], 'allowed_servers' => $rules['allow'], 'blocked_servers' => $rules['block']];
            $r = agent('POST', '/chat/config', $agentCfg, 10);
            if ($err = agent_error($r)) {
                flash('warn', 'Panel settings saved, but the agent did not take its part: '
                    . ((int) ($r['_code'] ?? 0) === 404 ? 'agent too old (needs 1.3+)' : $err));
            } else {
                flash('ok', 'Chat settings saved.');
                activity('chat settings changed by ' . actor());
            }
            redirect('chat.php');
        case 'say':
            $text = trim((string) ($_POST['text'] ?? ''));
            if ($text !== '') {
                $r = agent('POST', '/chat/say', ['source' => 'web', 'name' => current_user()['username'], 'text' => $text], 8);
                $err = agent_error($r);
                flash($err ? 'error' : 'ok', $err ? 'Not sent: ' . $err : 'Sent into the game.');
                @unlink(cache_dir() . '/' . md5('chat-feed') . '.json');
            }
            redirect('chat.php');
        case 'ban_ip':
        case 'ban_name':
            $row = q1('SELECT name, ip_id FROM chat_web WHERE id = ? AND camera = ?', [(int) ($_POST['id'] ?? 0), cam_id()]);
            if ($row) {
                if ($do === 'ban_ip') {
                    $bans['ips'][] = $row['ip_id'];
                    $bans['names'][] = mb_strtolower($row['name']);
                } else {
                    $bans['names'][] = mb_strtolower($row['name']);
                }
                chat_bans_save($bans);
                activity('chat: ' . ($do === 'ban_ip' ? 'sender' : 'name') . ' "' . $row['name'] . '" banned by ' . actor(), 'warn');
                flash('ok', ($do === 'ban_ip' ? 'Sender' : 'Name') . ' "' . $row['name'] . '" banned.');
            }
            redirect('chat.php#moderation');
        case 'unban':
            $v = (string) ($_POST['v'] ?? '');
            $bans['names'] = array_values(array_diff($bans['names'], [$v]));
            $bans['ips']   = array_values(array_diff($bans['ips'], [$v]));
            chat_bans_save($bans);
            flash('ok', 'Ban lifted.');
            redirect('chat.php#moderation');
        case 'ban_add':
            $n = mb_strtolower(trim((string) ($_POST['name'] ?? '')));
            if ($n !== '') {
                $bans['names'][] = mb_substr($n, 0, 32);
                chat_bans_save($bans);
                flash('ok', 'Name "' . $n . '" banned.');
            }
            redirect('chat.php#moderation');
    }
    redirect('chat.php');
}

$ws   = chat_web_settings();
$ac   = agent('GET', '/chat/config', null, 6);
$acErr = agent_error($ac);
$ac   = $acErr ? [] : agent_clean($ac);
$bans = chat_bans();
$log  = [];
try {
    $log = qa('SELECT id, created_at, name, text, ip_id, result FROM chat_web WHERE camera = ? ORDER BY id DESC LIMIT 60', [cam_id()]);
} catch (Throwable $e) {
}
$chan = (string) ($ac['twitch_channel'] ?? '') !== '' ? (string) $ac['twitch_channel'] : cam_twitch();
$isAdmin = role_at_least('admin');
$dis = $isAdmin ? '' : ' disabled';
$chk = fn($v) => $v ? ' checked' : '';

page_head('Chat');
?>
<div class="card">
  <h2>Chat bridge</h2>
  <p class="dim">Game chat, this panel's <a href="watch.php<?= cam_param() ?>" target="_blank">public watch page</a> and the
     Twitch chat in one place. Viewers write into the game as <code>[Web] name: text</code>, Twitch users with
     <code><?= h((string) ($ac['twitch_command'] ?? '!say')) ?> text</code>. Needs WolfTV client 1.4+ and agent 1.3+.</p>
  <?php if ($acErr): ?>
    <p class="err">Agent: <?= h((int) ($ac['_code'] ?? 0) === 404 ? 'too old for the chat bridge (needs 1.3+)' : $acErr) ?></p>
  <?php endif; ?>
  <table class="kv"><tbody>
    <tr><th>Bridge</th><td id="bstate" class="mono">…</td></tr>
    <tr><th>Current server</th><td id="sstate" class="mono">…</td></tr>
    <tr><th>Twitch chat</th><td id="tstate" class="mono">…</td></tr>
  </tbody></table>
</div>

<div class="card">
  <h2>Live chat</h2>
  <div id="feed" class="chatfeed mono"><span class="dim">loading…</span></div>
  <form method="post" class="btnrow" style="margin-top:10px">
    <?= csrf_field() ?><input type="hidden" name="do" value="say">
    <input name="text" maxlength="120" placeholder="Say in the game as [Web] <?= h(current_user()['username']) ?>…" style="flex:1;min-width:240px">
    <button type="submit">Send</button>
  </form>
</div>

<form method="post" class="card">
  <h2>Settings</h2>
  <?= csrf_field() ?><input type="hidden" name="do" value="save">
  <?php if (!$isAdmin): ?><p class="dim">Only admins can change these.</p><?php endif; ?>
  <div class="grid2">
    <div>
      <h3>Into the game</h3>
      <label><input type="checkbox" name="enabled"<?= $chk(!empty($ac['enabled'])) . $dis ?>> Bridge on (anything said into the game)</label>
      <label><input type="checkbox" name="web_to_et"<?= $chk($ac['web_to_et'] ?? true) . $dis ?>> Messages from the web into the game</label>
      <label>Gap between two messages in the game (seconds)
        <input type="number" name="say_interval" min="1" max="60" step="0.5" value="<?= h((string) (((int) ($ac['say_interval_ms'] ?? 2500)) / 1000)) ?>"<?= $dis ?>></label>
      <label>Max message length
        <input type="number" name="max_len" min="10" max="120" value="<?= (int) ($ac['max_len'] ?? 100) ?>"<?= $dis ?>></label>
      <label>Servers without their own setting <span class="dim">(switch per server on the <a href="rotation.php">Rotation</a> page)</span>
        <select name="server_default"<?= $dis ?>>
          <option value="allow"<?= chat_server_rules()['default'] === 'allow' ? ' selected' : '' ?>>chat allowed</option>
          <option value="block"<?= chat_server_rules()['default'] === 'block' ? ' selected' : '' ?>>chat blocked (only servers switched on)</option>
        </select></label>
      <label>Blocked words <span class="dim">(one per line; a message containing one is dropped)</span>
        <textarea name="blocked_words" rows="4"<?= $dis ?>><?= h(implode("\n", (array) ($ac['blocked_words'] ?? []))) ?></textarea></label>
    </div>
    <div>
      <h3>Public watch page</h3>
      <label><input type="checkbox" name="page"<?= $chk($ws['page']) . $dis ?>> Page on (<code>watch.php</code>, linked from the login)</label>
      <label><input type="checkbox" name="send"<?= $chk($ws['send']) . $dis ?>> Visitors may write (with a name)</label>
      <label>Cooldown per visitor (seconds)
        <input type="number" name="cooldown" min="0" max="3600" value="<?= (int) $ws['cooldown'] ?>"<?= $dis ?>></label>
      <label><input type="checkbox" name="show_twitch"<?= $chk($ws['show_twitch']) . $dis ?>> Show the Twitch chat on the page</label>
      <h3>Twitch</h3>
      <label>Channel <span class="dim">(login name)</span>
        <input name="twitch_channel" value="<?= h($chan) ?>" placeholder="wolffiles" maxlength="25"<?= $dis ?>></label>
      <label>Who may use the command
        <select name="twitch_say"<?= $dis ?>>
          <?php foreach (['off' => 'nobody (off)', 'mods' => 'moderators + broadcaster', 'vips' => 'VIPs, moderators', 'subs' => 'subscribers, VIPs, moderators', 'everyone' => 'everyone'] as $k => $l): ?>
            <option value="<?= $k ?>"<?= ($ac['twitch_say'] ?? 'mods') === $k ? ' selected' : '' ?>><?= h($l) ?></option>
          <?php endforeach; ?>
        </select></label>
      <div class="grid2">
        <label>Command <input name="twitch_command" value="<?= h((string) ($ac['twitch_command'] ?? '!say')) ?>" maxlength="20"<?= $dis ?>></label>
        <label>Cooldown per user (s) <input type="number" name="twitch_cooldown_sec" min="0" max="3600" value="<?= (int) ($ac['twitch_cooldown_sec'] ?? 30) ?>"<?= $dis ?>></label>
      </div>
      <label><input type="checkbox" name="et_to_twitch"<?= $chk(!empty($ac['et_to_twitch'])) . $dis ?>> Post the game chat into the Twitch chat
        <span class="dim">(needs the agent's Twitch token with <code>chat:read chat:edit</code>)</span></label>
      <label><input type="checkbox" name="et_server_to_twitch"<?= $chk(!isset($ac['et_server_to_twitch']) || !empty($ac['et_server_to_twitch'])) . $dis ?>> &hellip; also server messages (records, banners), shown as <code>📢 [Server] &hellip;</code>
        <span class="dim">(players appear as <code>🎮 name: text</code>)</span></label>
    </div>
  </div>
  <?php if ($isAdmin): ?><div class="btnrow" style="margin-top:12px"><button type="submit">Save</button></div><?php endif; ?>
</form>

<div class="card" id="moderation">
  <h2>Web messages</h2>
  <p class="dim">What visitors of the watch page sent (kept <?= CHAT_KEEP_DAYS ?> days). <i>Ban sender</i> blocks the
     visitor's connection and name; IP addresses are only stored as an anonymous id.</p>
  <?php if (!$log): ?>
    <p class="dim">Nothing yet.</p>
  <?php else: ?>
  <div style="overflow-x:auto"><table>
    <thead><tr><th>Time</th><th>Name</th><th>Message</th><th>Result</th><th>Sender</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($log as $r):
        $banned = in_array($r['ip_id'], $bans['ips'], true) || in_array(mb_strtolower($r['name']), $bans['names'], true); ?>
      <tr>
        <td class="mono dim"><?= h(substr((string) $r['created_at'], 5, 11)) ?></td>
        <td><?= h($r['name']) ?></td>
        <td><?= h($r['text']) ?></td>
        <td class="mono <?= $r['result'] === 'ok' ? 'dim' : 'warn' ?>"><?= h($r['result']) ?></td>
        <td class="mono dim"><?= h(substr($r['ip_id'], 0, 8)) ?></td>
        <td style="white-space:nowrap">
          <?php if ($banned): ?><span class="badge warn">banned</span><?php else: ?>
          <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
            <button class="sec" name="do" value="ban_name" title="Block this name">Ban name</button>
            <button class="danger" name="do" value="ban_ip" title="Block this visitor and name">Ban sender</button></form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>

  <h3 style="margin-top:18px">Bans</h3>
  <form method="post" class="btnrow"><?= csrf_field() ?><input type="hidden" name="do" value="ban_add">
    <input name="name" placeholder="Ban a name" maxlength="32"><button class="sec" type="submit">Ban name</button></form>
  <?php if ($bans['names'] || $bans['ips']): ?>
  <div class="btnrow" style="margin-top:10px;flex-wrap:wrap">
    <?php foreach ($bans['names'] as $n): ?>
      <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="do" value="unban"><input type="hidden" name="v" value="<?= h($n) ?>">
        <button class="sec" title="Lift ban">name: <?= h($n) ?> ✕</button></form>
    <?php endforeach; ?>
    <?php foreach ($bans['ips'] as $n): ?>
      <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="do" value="unban"><input type="hidden" name="v" value="<?= h($n) ?>">
        <button class="sec" title="Lift ban">sender: <?= h(substr($n, 0, 8)) ?> ✕</button></form>
    <?php endforeach; ?>
  </div>
  <?php else: ?><p class="dim">No bans.</p><?php endif; ?>
</div>

<style>
.chatfeed { max-height: 420px; overflow-y: auto; font-size: 13px; line-height: 1.5; background: var(--bg2, #0d1016); border: 1px solid var(--line); border-radius: 8px; padding: 8px 10px; }
.chatfeed .src { display: inline-block; width: 52px; font-size: 10px; font-weight: 700; }
.chatfeed .src.et { color: #e8b53f; } .chatfeed .src.web { color: #4a9fd5; } .chatfeed .src.twitch { color: #b98cff; }
.chatfeed .t { color: var(--dim); margin-right: 6px; }
.grid2 { display: grid; grid-template-columns: minmax(0,1fr) minmax(0,1fr); gap: 0 28px; }
.grid2 > * { min-width: 0; }
.grid2 input:not([type=checkbox]), .grid2 select { max-width: 100%; }
.grid2 label { display: block; margin-bottom: 10px; }
.grid2 h3 { margin: 6px 0 10px; font-size: 13px; text-transform: uppercase; letter-spacing: .08em; color: var(--dim); }
@media (max-width: 800px) { .grid2 { grid-template-columns: minmax(0,1fr); } }
</style>
<script>
const feed = document.getElementById('feed');
const bstate = document.getElementById('bstate'), tstate = document.getElementById('tstate');
async function loadFeed() {
  const r = await getJSON('chat.php?ajax=feed');
  if (r.error) { feed.innerHTML = '<span class="err">' + esc(r.error) + '</span>'; bstate.textContent = '—'; tstate.textContent = '—'; return; }
  bstate.innerHTML = r.enabled ? '<span class="badge on">on</span>' : '<span class="badge">off</span> nothing is said into the game';
  document.getElementById('sstate').innerHTML = !r.server ? '<span class="dim">not on a server</span>'
    : esc(r.server) + ' ' + (r.server_chat ? '<span class="badge on">chat on</span>' : '<span class="badge warn">chat off</span>')
      + ' <a href="rotation.php" class="dim">switch per server</a>';
  const t = r.twitch || {};
  tstate.innerHTML = t.connected
    ? '<span class="badge on">#' + esc(t.channel) + '</span> as ' + esc(t.nick) + (t.can_write ? ' · can post' : ' · read only') + (t.note ? ' <span class="dim">— ' + esc(t.note) + '</span>' : '')
    : '<span class="badge">not connected</span>' + (t.note ? ' <span class="dim">' + esc(t.note) + '</span>' : '');
  const atBottom = feed.scrollHeight - feed.scrollTop - feed.clientHeight < 40;
  feed.innerHTML = r.messages.length ? r.messages.map(m =>
    '<div><span class="t">' + new Date(m.time).toLocaleTimeString([], {hour: '2-digit', minute: '2-digit'}) + '</span>'
    + '<span class="src ' + esc(m.source) + '">' + esc(m.source.toUpperCase()) + '</span>'
    + (m.team ? '<span class="dim">(team) </span>' : '') + (m.badge ? '<span class="dim">[' + m.badge + '] </span>' : '')
    + '<b>' + m.name + '</b>: ' + m.text + (m.to_et ? ' <span class="dim">↗ game</span>' : '') + '</div>').join('')
    : '<span class="dim">No messages yet.</span>';
  if (atBottom) feed.scrollTop = feed.scrollHeight;
}
poll(loadFeed, 3000);
</script>
<?php page_foot();
