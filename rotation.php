<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();
require_role('operator');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['do'] ?? '') === 'save') {
        // normalise: strip blanks, keep one address per line
        $lines = preg_split('/\r?\n/', (string) ($_POST['whitelist'] ?? ''));
        $clean = [];
        $bad   = [];
        foreach ($lines as $l) {
            $l = trim($l);
            if ($l === '') {
                continue;
            }
            if ($l[0] !== '#' && !valid_addr($l)) {
                $bad[] = $l;
                $l = '# invalid: ' . $l;     // keep it visible, but out of the pool
            }
            $clean[] = $l;
        }
        setting_set('rotation.whitelist', implode("\n", array_values(array_unique($clean))));
        setting_set('rotation.whitelist_on', isset($_POST['on']) ? '1' : '0');
        $n = count(whitelist_addrs());
        activity('rotation whitelist updated by ' . actor() . " ($n servers, " .
                 (isset($_POST['on']) ? 'on' : 'off') . ')');
        flash($bad ? 'warn' : 'ok', $bad
            ? 'Saved. Not valid ip:port, commented out: ' . implode(', ', $bad)
            : "Saved — $n servers on the whitelist.");
        if (isset($_POST['on']) && $n === 0) {
            flash('warn', 'The whitelist is on but empty: the rotation has nothing to pick from.');
        }
        redirect('rotation.php');
    }
    if (($_POST['do'] ?? '') === 'chat_toggle') {
        $addr = trim((string) ($_POST['addr'] ?? ''));
        if (valid_addr($addr)) {
            [$now, $err] = chat_server_toggle($addr);
            activity('chat into the game ' . ($now ? 'ON' : 'OFF') . " for $addr by " . actor());
            flash($err ? 'warn' : 'ok', "Chat on $addr: " . ($now ? 'on' : 'off')
                . ($err ? ' (saved in the panel; agent: ' . $err . ')' : '.'));
        }
        redirect('rotation.php');
    }
    if (($_POST['do'] ?? '') === 'vote_save') {
        $vs = ['on' => isset($_POST['vote_on']), 'minutes' => (int) ($_POST['minutes'] ?? 3), 'options' => (int) ($_POST['options'] ?? 3)];
        setting_set('vote.cfg', json_encode($vs));
        $vs = vote_settings();
        activity(sprintf('viewer vote %s (%d min, %d choices) by %s', $vs['on'] ? 'ON' : 'OFF', $vs['minutes'], $vs['options'], actor()));
        flash('ok', 'Vote settings saved.');
        redirect('rotation.php#vote');
    }
    if (($_POST['do'] ?? '') === 'pw_set') {
        $addr = trim((string) ($_POST['addr'] ?? ''));
        $pw   = (string) ($_POST['server_password'] ?? '');
        if (!valid_addr($addr)) {
            flash('error', 'Not a valid server address (ip:port).');
        } elseif ($pw === '') {
            flash('error', 'Enter the password (Remove forgets one).');
        } elseif ($e = server_password_error($pw)) {
            flash('error', "Password: $e.");
        } else {
            server_password_set($addr, $pw);
            activity("server password stored for $addr by " . actor());
            flash('ok', "Password stored for $addr. It is sent with the next switch to that server.");
        }
        redirect('rotation.php#passwords');
    }
    if (($_POST['do'] ?? '') === 'pw_del') {
        $addr = trim((string) ($_POST['addr'] ?? ''));
        if (server_password($addr) !== '') {
            server_password_set($addr, '');
            activity("server password removed for $addr by " . actor());
            flash('ok', "Password for $addr removed.");
        }
        redirect('rotation.php#passwords');
    }
    if (($_POST['do'] ?? '') === 'vote_now') {
        // move the rotation timer so that the next rotation is due in N minutes:
        // the next tick starts the vote, the one after the end switches
        $st = state_get();
        $vs = vote_settings();
        if ($st['mode'] !== 'rotation') {
            flash('warn', 'A vote needs rotation mode (now: ' . $st['mode'] . ').');
        } elseif (!$vs['on']) {
            flash('warn', 'Switch the viewer vote on first.');
        } else {
            $st['last_switch'] = time() + $vs['minutes'] * 60 + 30 - (int) cfg('automation.rotation_hours', 12) * 3600;
            state_set($st);
            activity('viewer vote brought forward by ' . actor());
            flash('ok', 'The vote starts within a minute; the stream switches to the winner after ' . $vs['minutes'] . ' minutes.');
        }
        redirect('rotation.php#vote');
    }
    if (($_POST['do'] ?? '') === 'add_current') {
        // convenience: append whatever is on air right now
        $st = state_get();
        $addr = (string) ($st['server_addr'] ?? '');
        if ($addr === '') {
            flash('warn', 'Nothing is on air right now.');
        } elseif (in_array($addr, whitelist_addrs(), true)) {
            flash('ok', "$addr is already on the whitelist.");
        } else {
            // append to the raw text so comments survive
            $raw = rtrim((string) setting_get('rotation.whitelist', ''));
            setting_set('rotation.whitelist', ltrim($raw . "\n" . $addr));
            activity('rotation whitelist += ' . $addr . ' by ' . actor());
            flash('ok', "$addr added to the whitelist.");
        }
        redirect('rotation.php');
    }
}

$on   = whitelist_enabled();
$list = whitelist_addrs();
$raw  = (string) setting_get('rotation.whitelist', '');

// annotate each whitelisted addr with its live tracker row, if any
$live = [];
foreach (fetch_servers() as $s) {
    $live[$s['addr']] = $s;
}
$trackerErr = servers_error();
$chatRules  = chat_server_rules();
$onAir      = (string) (state_get()['server_addr'] ?? '');

/** Chat on/off badge + toggle button for one server. */
function chat_toggle_cell(string $addr, array $rules): string
{
    $on = chat_server_allowed($addr, $rules);
    return '<form method="post" style="display:inline">' . csrf_field()
         . '<input type="hidden" name="do" value="chat_toggle"><input type="hidden" name="addr" value="' . h($addr) . '">'
         . '<button class="' . ($on ? 'sec' : 'danger') . '" title="Chat into the game on this server — click to switch">'
          . ($on ? 'chat on' : 'chat off') . '</button></form>';
}

page_head('Rotation');
?>
<div class="card">
  <h2>Rotation whitelist</h2>
  <p class="dim">When enabled, the automatic rotation only cycles through the
     servers listed here — picked at random, skipping the ones most recently
     shown, on the <?= (int) cfg('automation.rotation_hours', 12) ?>-hour timer.
     A listed server is still skipped while it's empty or offline. When
     disabled, rotation uses every populated public server the tracker sees.</p>

  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="do" value="save">
    <label class="btnrow" style="margin-bottom:12px;cursor:pointer">
      <input type="checkbox" name="on" value="1" <?= $on ? 'checked' : '' ?>>
      <b>Use whitelist for rotation</b>
    </label>
    <p class="dim" style="font-size:12px;margin-bottom:6px">
      One <span class="mono">ip:port</span> per line. Lines starting with
      <span class="mono">#</span> are ignored.
    </p>
    <textarea name="whitelist" spellcheck="false" style="max-width:560px;height:220px"
    ><?= h($raw) ?></textarea>
    <div class="btnrow" style="margin-top:12px"><button type="submit">Save</button></div>
  </form>
</div>

<div class="card">
  <h2>Currently listed</h2>
  <?php if (!$list): ?>
    <p class="dim">Nothing whitelisted yet. Add servers above, or use
       “add current” below while a good server is on air.</p>
  <?php else: ?>
    <table>
      <thead><tr><th>Server</th><th>Address</th><th>Map</th><th>Players</th><th>State</th><th title="chat bridge: messages from the web / Twitch into the game">Chat</th></tr></thead>
      <tbody>
      <?php foreach ($list as $addr):
          $s = $live[$addr] ?? null; ?>
        <tr>
          <td><?php if ($s): ?><?= server_name_html($s) ?><?php else: ?><span class="dim">—</span><?php endif; ?></td>
          <td class="mono"><?= h($addr) ?></td>
          <td class="mono dim"><?= $s ? h((string)($s['current_map'] ?? '')) : '' ?></td>
          <td class="mono"><?= $s ? (int)($s['current_players'] ?? 0) . '/' . (int)($s['max_players'] ?? 0) : '' ?></td>
          <td><?php
              $minP = (int) cfg('automation.min_players', 1);
              if (!$s) { echo '<span class="dim">' . ($trackerErr ? 'tracker unavailable' : 'not seen') . '</span>'; }
              elseif (empty($s['is_online'])) { echo '<span class="dim">offline</span>'; }
              elseif (!empty($s['needs_password'])) { echo '<span class="badge warn">password</span>'; }
              elseif ((int)($s['current_players'] ?? 0) < $minP) { echo '<span class="badge">too empty</span>'; }
              else { echo '<span class="badge on">in pool</span>'; }
          ?></td>
          <td><?= chat_toggle_cell($addr, $chatRules) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>

  <form method="post" style="margin-top:12px">
    <?= csrf_field() ?><input type="hidden" name="do" value="add_current">
    <button class="sec" type="submit">Add current server</button>
  </form>
</div>

<?php
$vs  = vote_settings();
$vst = agent('GET', '/vote', null, 6);
$vOld = (int) ($vst['_code'] ?? 0) === 404;
$vErr = $vOld ? null : agent_error($vst);
$past = [];
try {
    $past = qa('SELECT started_at, total, winner_label, result FROM votes WHERE camera = ? ORDER BY started_at DESC LIMIT 5', [cam_id()]);
} catch (Throwable $e) {
}
?>
<div class="card" id="vote">
  <h2>Viewer vote</h2>
  <p class="dim">Before the rotation is due, the viewers choose the next server: the agent posts the choices in the
     Twitch chat, viewers answer with <code>!vote 2</code> (or click on the public <a href="watch.php<?= cam_param() ?>">watch page</a>),
     and the stream switches to the winner. Choices: the fullest servers of the rotation pool, recently shown ones last.
     A tie goes to the fuller server; no votes = the first choice. Needs the chat bridge with a Twitch channel
     (<a href="chat.php">Chat</a>) and agent v1.9+.</p>
  <form method="post" class="btnrow" style="flex-wrap:wrap;gap:14px">
    <?= csrf_field() ?><input type="hidden" name="do" value="vote_save">
    <label style="cursor:pointer"><input type="checkbox" name="vote_on" value="1"<?= $vs['on'] ? ' checked' : '' ?>> <b>Let the viewers vote</b></label>
    <label class="dim">vote runs <input type="number" name="minutes" min="1" max="30" value="<?= (int) $vs['minutes'] ?>" style="width:64px"> min before the switch</label>
    <label class="dim">choices <input type="number" name="options" min="2" max="6" value="<?= (int) $vs['options'] ?>" style="width:56px"></label>
    <button type="submit">Save</button>
  </form>
  <form method="post" style="margin-top:10px">
    <?= csrf_field() ?><input type="hidden" name="do" value="vote_now">
    <button class="sec" type="submit"<?= $vs['on'] ? '' : ' disabled' ?>>Vote now</button>
    <span class="dim" style="font-size:12px">starts a vote within a minute; the stream switches when it ends (instead of at the <?= (int) cfg('automation.rotation_hours', 12) ?>-hour mark)</span>
  </form>
  <?php if ($vOld): ?>
    <p class="dim" style="margin-top:10px">The agent does not know votes yet — install agent v1.9.0 or newer (System).</p>
  <?php elseif ($vErr): ?>
    <p class="err" style="margin-top:10px"><?= h($vErr) ?></p>
  <?php elseif (!empty($vst['id'])): ?>
    <table style="margin-top:12px"><thead><tr><th>#</th><th><?= h((string) ($vst['title'] ?? '')) ?>
      <?= !empty($vst['open']) ? '<span class="badge on">open · ' . h(fmt_duration((int) ($vst['ends_in_sec'] ?? 0))) . ' left</span>' : '<span class="badge">closed</span>' ?></th><th>Votes</th></tr></thead><tbody>
    <?php foreach ((array) ($vst['options'] ?? []) as $o): $win = (int) ($vst['winner']['n'] ?? 0) === (int) $o['n']; ?>
      <tr<?= $win ? ' class="hl"' : '' ?>><td class="mono"><?= (int) $o['n'] ?></td><td><?= h((string) $o['label']) ?> <span class="dim mono"><?= h((string) $o['key']) ?></span></td><td class="mono"><?= (int) $o['votes'] ?></td></tr>
    <?php endforeach; ?>
    </tbody></table>
  <?php endif; ?>
  <?php if ($past): ?>
    <p class="dim" style="margin:12px 0 4px">Last votes</p>
    <table><tbody><?php foreach ($past as $p): ?>
      <tr><td class="mono dim"><?= h((string) $p['started_at']) ?></td><td><?= h((string) $p['winner_label']) ?></td><td class="mono"><?= (int) $p['total'] ?> votes</td><td class="dim"><?= h((string) $p['result']) ?></td></tr>
    <?php endforeach; ?></tbody></table>
  <?php endif; ?>
</div>

<div class="card" id="passwords">
  <h2>Server passwords</h2>
  <p class="dim">For password-protected game servers and TV servers (ETTV). The camera joins with the stored password —
     manual switch, events, rotation and viewer vote alike; the rotation also uses a locked server from the tracker
     once its password is stored here. A password is never shown again; to change it, store it anew. The agent
     never puts it on the ET command line.</p>
  <?php $pws = server_passwords(); if ($pws): ?>
    <table class="kv"><tbody>
      <?php foreach (array_keys($pws) as $a): ?>
        <tr><th class="mono"><?= h($a) ?></th>
          <td><span class="badge on">stored</span>
            <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="do" value="pw_del">
              <input type="hidden" name="addr" value="<?= h($a) ?>"><button class="sec">Remove</button></form></td></tr>
      <?php endforeach; ?>
    </tbody></table>
  <?php else: ?>
    <p class="dim">No passwords stored.</p>
  <?php endif; ?>
  <form method="post" class="btnrow" style="margin-top:12px">
    <?= csrf_field() ?>
    <input type="hidden" name="do" value="pw_set">
    <input name="addr" placeholder="ip:port" required pattern="[A-Za-z0-9.\-]+:[0-9]{1,5}" style="flex:1;min-width:140px">
    <input name="server_password" type="password" autocomplete="new-password" required maxlength="64" placeholder="password" style="flex:1;min-width:140px">
    <button>Store</button>
  </form>
</div>

<div class="card">
  <h2>Chat per server</h2>
  <p class="dim">Whether web visitors and Twitch (<code>!say</code>) may write into the game while the camera is on a
     server. Switch it per server in the table above or here for the server on air. Servers you never switched follow
     the default on the <a href="chat.php">Chat</a> page (now: <b><?= $chatRules['default'] === 'allow' ? 'allowed' : 'blocked' ?></b>).
     When it is off, the watch page says so and Twitch users get a short reply.</p>
  <?php if ($onAir !== ''): ?>
    <p>On air: <span class="mono"><?= h($onAir) ?></span> &nbsp; <?= chat_toggle_cell($onAir, $chatRules) ?></p>
  <?php else: ?>
    <p class="dim">Nothing on air right now.</p>
  <?php endif; ?>
  <?php $extra = array_diff(array_merge($chatRules['allow'], $chatRules['block']), $list, [$onAir]); if ($extra): ?>
    <p class="dim" style="margin-top:10px">Other servers with their own setting:</p>
    <div class="btnrow" style="flex-wrap:wrap">
      <?php foreach ($extra as $a): ?><span class="mono"><?= h($a) ?></span> <?= chat_toggle_cell($a, $chatRules) ?> &nbsp;<?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>
<?php
page_foot();
