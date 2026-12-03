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
        foreach ($lines as $l) {
            $l = trim($l);
            if ($l !== '') {
                $clean[] = $l;
            }
        }
        setting_set('rotation.whitelist', implode("\n", $clean));
        setting_set('rotation.whitelist_on', isset($_POST['on']) ? '1' : '0');
        activity('rotation whitelist updated (' . count($clean) . ' servers, ' .
                 (isset($_POST['on']) ? 'on' : 'off') . ')');
        header('Location: rotation.php?saved=1');
        exit;
    }
    if (($_POST['do'] ?? '') === 'add_current') {
        // convenience: append whatever is on air right now
        $st = state_get();
        $addr = $st['server_addr'] ?? '';
        if ($addr) {
            $cur = whitelist_addrs();
            if (!in_array($addr, $cur, true)) {
                $cur[] = $addr;
                setting_set('rotation.whitelist', implode("\n", $cur));
                activity('rotation whitelist += ' . $addr);
            }
        }
        header('Location: rotation.php');
        exit;
    }
}

$on   = whitelist_enabled();
$list = whitelist_addrs();

// annotate each whitelisted addr with its live tracker row, if any
$live = [];
foreach (fetch_servers() as $s) {
    $live[$s['addr']] = $s;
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

  <?php if (isset($_GET['saved'])): ?>
    <p class="dim" style="color:var(--ok)">Saved.</p>
  <?php endif; ?>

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
    <textarea name="whitelist" spellcheck="false"
      style="width:100%;max-width:560px;height:220px;background:#0d1118;color:var(--fg);
             border:1px solid var(--line);border-radius:8px;padding:10px;font-family:monospace;font-size:13px"
    ><?= h(implode("\n", $list)) ?></textarea>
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
      <thead><tr><th>Server</th><th>Address</th><th>Map</th><th>Players</th><th>State</th></tr></thead>
      <tbody>
      <?php foreach ($list as $addr):
          $s = $live[$addr] ?? null; ?>
        <tr>
          <td><?php if ($s): ?><?= et_color($s['name'] ?? '') ?><?php else: ?><span class="dim">—</span><?php endif; ?></td>
          <td class="mono"><?= h($addr) ?></td>
          <td class="mono dim"><?= $s ? h($s['map'] ?? '') : '' ?></td>
          <td class="mono"><?= $s ? (int)($s['current_players'] ?? 0) . '/' . (int)($s['max_players'] ?? 0) : '' ?></td>
          <td><?php
              if (!$s) { echo '<span class="dim">not seen</span>'; }
              elseif (empty($s['is_online'])) { echo '<span class="dim">offline</span>'; }
              else { echo '<span class="badge on">online</span>'; }
          ?></td>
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
page_foot();
