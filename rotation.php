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
