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
        if (preg_match('/^[\w.\-]+:\d{2,5}$/', $addr) && $title !== '' && $s && $e && $e > $s) {
            db_insert('events', [
                'title'     => $title,
                'addr'      => $addr,
                'server_id' => (int)($_POST['server_id'] ?? 0) ?: null,
                'starts_at' => date('Y-m-d H:i:s', $s),
                'ends_at'   => date('Y-m-d H:i:s', $e),
            ]);
            activity('event added: ' . $title);
        }
    }
    if (($_POST['do'] ?? '') === 'del') {
        q('DELETE FROM events WHERE id = ?', [(int)($_POST['id'] ?? 0)]);
        activity('event deleted #' . (int)($_POST['id'] ?? 0));
    }
    header('Location: events.php');
    exit;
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
    <input name="title" placeholder="Event title" required style="flex:2;min-width:180px">
    <input name="addr" placeholder="ip:port" required style="flex:1;min-width:120px">
    <input type="datetime-local" name="starts_at" required>
    <input type="datetime-local" name="ends_at" required>
    <button>Add event</button>
  </form>
</div>

<div class="card">
  <h2>Upcoming</h2>
  <?php $events = events_all(); if (!$events): ?>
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
