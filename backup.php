<?php
/**
 * WolfTV Panel — backup and restore (admin): the panel database and the
 * agent's settings in one zip; nightly backups; restore from a stored or an
 * uploaded file. See inc/backup.php.
 *
 * Also a shell tool (Docker: docker compose exec -u www-data panel php backup.php ...):
 *   php backup.php list
 *   php backup.php create [--no-agent]
 *   php backup.php restore <file.zip> [--no-db] [--no-agent] [--agent-config]
 */
require __DIR__ . '/inc/bootstrap.php';

if (PHP_SAPI === 'cli') {
    $a = array_slice($argv, 1);
    $cmd = $a[0] ?? 'help';
    $flag = fn(string $f) => in_array($f, $a, true);
    if ($cmd === 'list') {
        foreach (backup_list() as $b) {
            printf("%s  %8s  %s%s\n", $b['name'], backup_size($b['size']), date('Y-m-d H:i', $b['mtime']),
                !empty($b['manifest']['agent']) ? '  +agent' : '');
        }
        exit(0);
    }
    if ($cmd === 'create') {
        $r = backup_create(!$flag('--no-agent'), 'manual');
        if (!$r['ok']) {
            fwrite(STDERR, 'backup failed: ' . $r['error'] . PHP_EOL);
            exit(1);
        }
        echo backup_dir() . '/' . $r['file'] . ' (' . backup_size($r['size']) . ", {$r['rows']} rows"
            . ($r['agent'] ? ', agent settings' : '') . ")\n";
        if ($r['agent_error']) {
            fwrite(STDERR, 'without the agent part: ' . $r['agent_error'] . PHP_EOL);
        }
        activity('backup: ' . $r['file'] . ' made from the shell');
        exit(0);
    }
    if ($cmd === 'restore' && isset($a[1])) {
        $p = $a[1];
        if (!is_file($p) && is_file(backup_dir() . '/' . basename($p))) {
            $p = backup_dir() . '/' . basename($p);
        }
        if (!is_file($p)) {
            fwrite(STDERR, "no such file: $p\n");
            exit(1);
        }
        $r = backup_restore($p, !$flag('--no-db'), !$flag('--no-agent'), $flag('--agent-config'));
        echo $r['msg'] . PHP_EOL . implode(PHP_EOL, $r['log']) . PHP_EOL;
        activity('backup: ' . basename($p) . ' restored from the shell' . ($r['ok'] ? '' : ' (with errors)'), $r['ok'] ? 'info' : 'error');
        exit($r['ok'] ? 0 : 1);
    }
    fwrite(STDERR, "usage: php backup.php list | create [--no-agent] | restore <file.zip> [--no-db] [--no-agent] [--agent-config]\n");
    exit(2);
}

require_login();
require_role('admin');

if (isset($_GET['download'])) {
    $n = (string) $_GET['download'];
    $p = backup_dir() . '/' . $n;
    if (!backup_name_ok($n) || !is_file($p)) {
        http_response_code(404);
        exit('not found');
    }
    activity('backup: ' . $n . ' downloaded by ' . actor());
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $n . '"');
    header('Content-Length: ' . filesize($p));
    header('Cache-Control: no-store');
    readfile($p);
    exit;
}

$restoreLog = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = (string) ($_POST['do'] ?? '');
    @set_time_limit(600);
    ignore_user_abort(true);
    switch ($do) {
        case 'create':
            $r = backup_create(!empty($_POST['agent']), 'manual');
            if (!$r['ok']) {
                flash('error', 'Backup failed: ' . $r['error']);
            } else {
                flash($r['agent_error'] ? 'warn' : 'ok', 'Backup ' . $r['file'] . ' made (' . backup_size($r['size']) . ', ' . $r['rows'] . ' rows'
                    . ($r['agent'] ? ', agent settings' : '') . ').' . ($r['agent_error'] ? ' Without the agent part: ' . $r['agent_error'] : ''));
                activity('backup: ' . $r['file'] . ' made by ' . actor());
            }
            redirect('backup.php');
        case 'settings':
            setting_set('backup.cfg', json_encode(['on' => !empty($_POST['on']), 'keep' => (int) ($_POST['keep'] ?? 7), 'agent' => !empty($_POST['agent'])]));
            flash('ok', 'Backup settings saved.');
            redirect('backup.php');
        case 'delete':
            $n = (string) ($_POST['name'] ?? '');
            if (backup_name_ok($n) && @unlink(backup_dir() . '/' . $n)) {
                flash('ok', "Deleted $n.");
                activity("backup: $n deleted by " . actor());
            } else {
                flash('error', 'Could not delete it.');
            }
            redirect('backup.php');
        case 'upload':
            $f = $_FILES['file'] ?? null;
            if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                $code = (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE);
                flash('error', $code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE
                    ? 'The file is bigger than PHP allows (upload_max_filesize ' . ini_get('upload_max_filesize') . '). Copy it into ' . backup_dir() . ' instead.'
                    : 'No file received.');
                redirect('backup.php');
            }
            if (!backup_manifest((string) $f['tmp_name'])) {
                flash('error', 'That is not a WolfTV panel backup.');
                redirect('backup.php');
            }
            $n = 'wolftv-backup-' . date('Ymd-His') . '-uploaded.zip';
            if (!move_uploaded_file((string) $f['tmp_name'], backup_dir() . '/' . $n)) {
                flash('error', 'Could not store the file in ' . backup_dir() . '.');
                redirect('backup.php');
            }
            flash('ok', "Uploaded as $n — restore it from the list below.");
            activity("backup: $n uploaded by " . actor());
            redirect('backup.php');
        case 'restore':
            $n = (string) ($_POST['name'] ?? '');
            if (!backup_name_ok($n) || !is_file(backup_dir() . '/' . $n)) {
                flash('error', 'No such backup.');
                redirect('backup.php');
            }
            if (strtoupper(trim((string) ($_POST['confirm'] ?? ''))) !== 'RESTORE') {
                flash('error', 'Type RESTORE to confirm.');
                redirect('backup.php');
            }
            $r = backup_restore(backup_dir() . '/' . $n, !empty($_POST['db']), !empty($_POST['agent']), !empty($_POST['agent_config']));
            activity("backup: $n restored by " . actor() . ($r['ok'] ? '' : ' (with errors)') . ' — ' . implode('; ', $r['log']), $r['ok'] ? 'info' : 'error');
            flash($r['ok'] ? 'ok' : 'error', $r['msg'] . ' ' . implode(' · ', $r['log']) . '.'
                . (!empty($_POST['db']) ? ' If you are logged out, log in with the users of the backup.' : ''));
            redirect('backup.php');
    }
    redirect('backup.php');
}

$s = backup_settings();
$list = backup_list();
$dir = backup_dir();
$writable = is_dir($dir) && is_writable($dir);
page_head('Backup');
?>
<div class="card">
  <h2>Backup</h2>
  <p class="dim">One zip with the panel's database (servers, events, users, settings, chat, statistics) and the agent's
    settings (config.json, stream target and quality, chat, Twitch link, clips, own logo / standby picture). It holds
    secrets — keep it safe. Stored in <code><?= h($dir) ?></code><?= $writable ? '' : ' — <b class="err">not writable</b>' ?>.</p>
  <form method="post" class="btnrow">
    <?= csrf_field() ?><input type="hidden" name="do" value="create">
    <label><input type="checkbox" name="agent" value="1" checked> include the agent's settings</label>
    <button<?= $writable ? '' : ' disabled' ?>>Make a backup now</button>
  </form>
</div>

<div class="card">
  <h2>Nightly backup</h2>
  <form method="post" class="btnrow">
    <?= csrf_field() ?><input type="hidden" name="do" value="settings">
    <label><input type="checkbox" name="on" value="1"<?= $s['on'] ? ' checked' : '' ?>> <b>every night at 04:27</b></label>
    <label>keep the last <input type="number" name="keep" min="1" max="90" value="<?= (int) $s['keep'] ?>" style="width:70px"></label>
    <label><input type="checkbox" name="agent" value="1"<?= $s['agent'] ? ' checked' : '' ?>> with the agent's settings</label>
    <button>Save</button>
  </form>
  <p class="dim">Made by the cron (<code>tick.php</code>). Backups you make yourself or upload are never deleted automatically; of the copies saved before a restore the last 5 are kept.
    Docker package: the folder is <code>./backups</code> next to <code>docker-compose.yml</code>.</p>
</div>

<div class="card">
  <h2>Stored backups</h2>
  <?php if (!$list): ?>
    <p class="dim">None yet.</p>
  <?php else: ?>
  <table class="bklist">
    <thead><tr><th>File</th><th>Size</th><th>Made</th><th>Contents</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($list as $b): $m = $b['manifest']; ?>
      <tr>
        <td class="mono"><?= h($b['name']) ?></td>
        <td class="mono bk-meta"><?= h(backup_size($b['size'])) ?></td>
        <td class="mono bk-meta"><?= h(date('Y-m-d H:i', $b['mtime'])) ?></td>
        <td class="dim"><?php if ($m): ?>panel <?= h((string) ($m['panel'] ?? '?')) ?> · <?= count((array) ($m['tables'] ?? [])) ?> tables<?= !empty($m['agent']) ? ' · agent' : '' ?><?php else: ?><span class="err">not readable</span><?php endif; ?></td>
        <td><div class="btnrow">
          <a class="btn sec" href="backup.php?download=<?= h(rawurlencode($b['name'])) ?>">Download</a>
          <?php if ($m): ?><button type="button" class="sec" onclick="openRestore(<?= h(json_encode($b['name'])) ?>, <?= !empty($m['agent']) ? 'true' : 'false' ?>)">Restore…</button><?php endif; ?>
          <form method="post" onsubmit="return confirm('Delete <?= h($b['name']) ?>?')"><?= csrf_field() ?><input type="hidden" name="do" value="delete"><input type="hidden" name="name" value="<?= h($b['name']) ?>"><button class="danger">Delete</button></form>
        </div></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
  <h3>Upload a backup</h3>
  <form method="post" enctype="multipart/form-data" class="btnrow">
    <?= csrf_field() ?><input type="hidden" name="do" value="upload">
    <input type="file" name="file" accept=".zip,application/zip">
    <button class="sec"<?= $writable ? '' : ' disabled' ?>>Upload</button>
    <span class="dim">max <?= h((string) ini_get('upload_max_filesize')) ?> (bigger: copy the file into the folder above)</span>
  </form>
</div>

<div class="card" id="restore" style="display:none">
  <h2>Restore</h2>
  <form method="post" onsubmit="return confirm('Restore now? The current data is replaced.')">
    <?= csrf_field() ?><input type="hidden" name="do" value="restore"><input type="hidden" name="name" id="r-name">
    <p>Backup <b class="mono" id="r-show"></b></p>
    <p><label><input type="checkbox" name="db" value="1" checked> <b>the panel database</b> — replaces servers, events, users,
      settings, chat and statistics (the current database is saved first as a <code>-pre-restore</code> backup)</label></p>
    <p id="r-agent-row"><label><input type="checkbox" name="agent" value="1" id="r-agent" checked> <b>the agent's settings</b> — the agent keeps its
      token and listen address and restarts; ET keeps running</label><br>
      <label style="margin-left:24px"><input type="checkbox" name="agent_config" value="1"> including the agent's <code>config.json</code>
      (paths, OBS, alerts) — only when it is the same kind of machine (Windows ↔ Linux / Docker paths differ)</label></p>
    <p>Type <b>RESTORE</b>: <input name="confirm" autocomplete="off" style="width:120px"></p>
    <div class="btnrow"><button class="danger">Restore</button><button type="button" class="sec" onclick="document.getElementById('restore').style.display='none'">Cancel</button></div>
  </form>
</div>
<style>
/* phone: every backup as a small card (name, size + time + contents, buttons) */
@media (max-width: 720px) {
  .card table.bklist, .card table.bklist tbody { display: block; white-space: normal; }
  table.bklist thead { display: none; }
  table.bklist tr { display: flex; flex-wrap: wrap; gap: 2px 10px; padding: 10px 0; border-bottom: 1px solid var(--line); }
  table.bklist td { display: block; border: 0; padding: 0; min-width: 0; }
  .card table.bklist td:first-child { flex: 1 1 100%; overflow-wrap: anywhere; white-space: normal; }
  table.bklist td.bk-meta { font-size: 12px; color: var(--dim); }
  table.bklist td:nth-child(4) { flex: 1 1 100%; font-size: 13px; }
  table.bklist td:last-child { flex: 1 1 100%; margin-top: 6px; }
}
</style>
<script>
function openRestore(name, hasAgent) {
  document.getElementById('r-name').value = name;
  document.getElementById('r-show').textContent = name;
  document.getElementById('r-agent-row').style.display = hasAgent ? '' : 'none';
  document.getElementById('r-agent').checked = hasAgent;
  const c = document.getElementById('restore');
  c.style.display = '';
  c.scrollIntoView({behavior: 'smooth'});
}
</script>
<?php page_foot();
