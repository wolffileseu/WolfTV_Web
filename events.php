<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();
require_role('operator');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['do'] ?? '') === 'add') {
        $addr = trim((string)($_POST['addr'] ?? ''));
        $title = trim((string)($_POST['title'] ?? ''));
        $s = strtotime((string)($_POST['starts_at'] ?? ''));
        $e = strtotime((string)($_POST['ends_at'] ?? ''));
        $sid   = (int)($_POST['server_id'] ?? 0) ?: null;
        $pw    = (string)($_POST['server_password'] ?? '');
        if (!valid_addr($addr)) {
            flash('error', 'Not a valid server address (ip:port).');
        } elseif ($pw !== '' && ($pwErr = server_password_error($pw))) {
            flash('error', "Server password: $pwErr.");
        } elseif ($title === '') {
            flash('error', 'The event needs a title.');
        } elseif (!$s || !$e || $e <= $s) {
            flash('error', 'The end must be after the start.');
        } else {
            if (!$sid) {
                // look up the tracker id so the event gets the server's overlay
                $row = resolve_server($addr);
                $sid = $row && isset($row['id']) ? (int)$row['id'] : null;
            }
            db_insert('events', [
                'camera'    => cam_id(),
                'title'     => mb_substr($title, 0, 160),
                'addr'      => $addr,
                'server_id' => $sid,
                'starts_at' => date('Y-m-d H:i:s', $s),
                'ends_at'   => date('Y-m-d H:i:s', $e),
            ]);
            if ($pw !== '') {
                server_password_set($addr, $pw);
                activity("server password stored for $addr by " . actor());
            }
            activity('event added by ' . actor() . ': ' . $title);
            flash('ok', 'Event “' . $title . '” scheduled.');
        }
    }
    if (($_POST['do'] ?? '') === 'del') {
        $id = (int)($_POST['id'] ?? 0);
        $t  = qv('SELECT title FROM events WHERE id = ? AND camera = ?', [$id, cam_id()]);
        q('DELETE FROM events WHERE id = ? AND camera = ?', [$id, cam_id()]);
        activity('event deleted by ' . actor() . ': ' . ($t ?? "#$id"));
    }
    redirect('events.php');
}

page_head('Events');
$now = time();
?>
<div class="card">
  <h2>Schedule an event</h2>
  <p class="dim">The broadcast joins the event server <?= (int) cfg('automation.event_pre_minutes',15) ?> min before
     the start and returns to rotation <?= (int) cfg('automation.event_post_minutes',15) ?> min after the end.</p>
  <form method="post" class="btnrow">
    <?= csrf_field() ?>
    <input type="hidden" name="do" value="add">
    <input name="title" placeholder="Event title" required maxlength="160" style="flex:2;min-width:180px">
    <input name="addr" placeholder="ip:port" required pattern="[A-Za-z0-9.\-]+:[0-9]{1,5}" style="flex:1;min-width:120px">
    <input name="server_password" type="password" autocomplete="new-password" maxlength="64" placeholder="password (if any)" style="flex:1;min-width:120px">
    <input type="datetime-local" name="starts_at" required>
    <input type="datetime-local" name="ends_at" required>
    <button>Add event</button>
  </form>
</div>

<div class="card">
  <h2>Upcoming</h2>
  <p class="dim" style="font-size:12px">Times are server time (<?= h(date_default_timezone_get()) ?>, now <?= h(date('Y-m-d H:i')) ?>). Past events are hidden after 7 days.</p>
  <?php $events = events_upcoming(7); if (!$events): ?>
    <p class="dim">No events scheduled.</p>
  <?php else: ?>
    <table><thead><tr><th>Title</th><th>Server</th><th>Start</th><th>End</th><th>Status</th><th></th></tr></thead><tbody>
    <?php foreach ($events as $e):
        $from = strtotime($e['starts_at']) - (int) cfg('automation.event_pre_minutes',15)*60;
        $to   = strtotime($e['ends_at'])   + (int) cfg('automation.event_post_minutes',15)*60;
        $live = ($now >= $from && $now <= $to);
        $past = ($now > $to);
    ?>
      <tr>
        <td><?= h($e['title']) ?></td>
        <td class="mono"><?= h($e['addr']) ?></td>
        <td class="mono dim"><?= h($e['starts_at']) ?></td>
        <td class="mono dim"><?= h($e['ends_at']) ?></td>
        <td><?= $live ? '<span class="onair live" style="padding:2px 8px">LIVE</span>'
                 : ($past ? '<span class="dim">past</span>' : '<span class="badge">scheduled</span>') ?></td>
        <td><form method="post" onsubmit="return confirm('Delete this event?')"><?= csrf_field() ?>
          <input type="hidden" name="do" value="del"><input type="hidden" name="id" value="<?= (int)$e['id'] ?>">
          <button class="sec">Delete</button></form></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table>
  <?php endif; ?>
</div>
<?php
page_foot();
