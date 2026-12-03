<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();
require_role('admin');

/* configuration edits */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['do'] ?? '') === 'cfg_save') {
    csrf_check();
    // Fields are posted as cfg[<dotted.key>]: PHP rewrites dots to underscores
    // in TOP-LEVEL field names, so a bare name="agent.url" would arrive as
    // $_POST['agent_url'] and never match. Array keys are left alone.
    $in = (array) ($_POST['cfg'] ?? []);
    foreach (cfg_editable() as $key => $f) {
        if (!array_key_exists($key, $in)) {
            continue;
        }
        $val = trim((string) $in[$key]);
        if ($f['type'] === 'secret' && $val === '') {
            continue;   // left blank = keep the stored value
        }
        if (isset($f['clean'])) {
            $val = $f['clean']($val);
        }
        if ($val === '') {
            cfg_set($key, null);            // cleared = back to config.php
        } elseif ($f['type'] === 'number') {
            cfg_set($key, max(0, (int) $val));
        } else {
            cfg_set($key, $val);
        }
    }
    activity('settings updated');
    header('Location: settings.php?saved=1');
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['do'] ?? '') === 'cfg_reset') {
    csrf_check();
    foreach (array_keys(cfg_editable()) as $key) {
        cfg_set($key, null);
    }
    activity('settings reset to config.php');
    header('Location: settings.php?saved=1');
    exit;
}

/* user management actions */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $act = $_POST['do'] ?? '';
    if ($act === 'user_add') {
        $u = trim((string)($_POST['username'] ?? ''));
        $p = (string)($_POST['password'] ?? '');
        $r = in_array($_POST['role'] ?? '', ['admin','operator','viewer'], true) ? $_POST['role'] : 'operator';
        if ($u !== '' && strlen($p) >= 6 && !q1('SELECT id FROM users WHERE username=?', [$u])) {
            create_user($u, $p, $r);
            activity('user created: ' . $u . ' (' . $r . ')');
        }
    }
    if ($act === 'user_del') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id !== (int)current_user()['id']) { // can't delete yourself
            $name = qv('SELECT username FROM users WHERE id=?', [$id]);
            q('DELETE FROM users WHERE id=?', [$id]);
            activity('user deleted: ' . $name);
        }
    }
    if ($act === 'user_pass') {
        $id = (int)($_POST['id'] ?? 0);
        $p  = (string)($_POST['password'] ?? '');
        if (strlen($p) >= 6) {
            q('UPDATE users SET password_hash=? WHERE id=?', [password_hash($p, PASSWORD_DEFAULT), $id]);
            activity('password changed for user #' . $id);
        }
    }
    header('Location: settings.php');
    exit;
}

/** Which config keys the panel may edit, and how to render them. */
function cfg_editable(): array
{
    return [
        'agent.url'                      => ['label' => 'Agent URL',        'type' => 'text',   'hint' => 'http://host:8788'],
        'agent.token'                    => ['label' => 'Agent token',      'type' => 'secret', 'hint' => 'leave blank to keep the current token'],
        'servers.endpoint'               => ['label' => 'Server endpoint',  'type' => 'text',   'hint' => 'JSON list of ET servers'],
        'twitch.channel'                 => [
            'label' => 'Twitch channel',
            'type'  => 'text',
            'hint'  => 'just the channel name (a full twitch.tv link is accepted too)',
            // Be forgiving: people paste the URL. Keep the last path segment.
            'clean' => function (string $v): string {
                $v = trim($v);
                if (stripos($v, 'twitch.tv') !== false) {
                    $path = parse_url($v, PHP_URL_PATH) ?: $v;
                    $parts = array_values(array_filter(explode('/', $path)));
                    $v = $parts ? end($parts) : $v;
                }
                return preg_replace('/[^A-Za-z0-9_]/', '', $v) ?? '';
            },
        ],
        'servers.overlay_template'       => ['label' => 'Overlay template', 'type' => 'text',   'hint' => '{id} is replaced by the server id'],
        'automation.rotation_hours'      => ['label' => 'Rotation',         'type' => 'number', 'hint' => 'hours on one server'],
        'automation.manual_hold_minutes' => ['label' => 'Manual hold',      'type' => 'number', 'hint' => 'minutes a manual pick holds'],
        'automation.event_pre_minutes'   => ['label' => 'Event pre',        'type' => 'number', 'hint' => 'join N min before an event'],
        'automation.event_post_minutes'  => ['label' => 'Event post',       'type' => 'number', 'hint' => 'leave N min after an event'],
        'automation.history_size'        => ['label' => 'History size',     'type' => 'number', 'hint' => "don't repeat the last N servers"],
        'automation.min_players'         => ['label' => 'Min players',      'type' => 'number', 'hint' => 'pool: minimum players on a server'],
    ];
}

page_head('Settings');
?>
<div class="card">
  <h2>Users</h2>
  <table><thead><tr><th>User</th><th>Role</th><th>Last login</th><th>Password</th><th></th></tr></thead><tbody>
  <?php foreach (qa('SELECT id,username,role,last_login FROM users ORDER BY username') as $u): ?>
    <tr>
      <td><?= h($u['username']) ?><?= $u['id']==current_user()['id'] ? ' <span class="badge on">you</span>' : '' ?></td>
      <td class="mono"><?= h($u['role']) ?></td>
      <td class="mono dim"><?= h($u['last_login'] ?? 'never') ?></td>
      <td>
        <form method="post" class="btnrow" style="gap:6px">
          <?= csrf_field() ?><input type="hidden" name="do" value="user_pass">
          <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
          <input type="password" name="password" placeholder="new password" style="width:130px">
          <button class="sec">Set</button>
        </form>
      </td>
      <td>
        <?php if ($u['id'] != current_user()['id']): ?>
        <form method="post" onsubmit="return confirm('Delete this user?')">
          <?= csrf_field() ?><input type="hidden" name="do" value="user_del">
          <input type="hidden" name="id" value="<?= (int)$u['id'] ?>"><button class="sec">Delete</button>
        </form>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody></table>

  <h3>Add user</h3>
  <form method="post" class="btnrow">
    <?= csrf_field() ?><input type="hidden" name="do" value="user_add">
    <input name="username" placeholder="username" required>
    <input type="password" name="password" placeholder="password (min 6)" required>
    <select name="role"><option value="viewer">viewer</option><option value="operator" selected>operator</option><option value="admin">admin</option></select>
    <button>Create user</button>
  </form>
  <p class="dim" style="margin-top:10px">Roles — <b>viewer</b>: read-only (control, feed, log). <b>operator</b>: switch servers, follow, events. <b>admin</b>: everything incl. users.</p>
</div>

<div class="card">
  <h2>Configuration</h2>
  <p class="dim">Saved in the database. Clear a field to fall back to the value
     in <code>config.php</code>. Database credentials stay in that file.</p>
  <?php if (isset($_GET['saved'])): ?>
    <p class="dim" style="color:var(--ok)">Saved.</p>
  <?php endif; ?>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="do" value="cfg_save">
    <table><tbody>
    <?php foreach (cfg_editable() as $key => $f):
        $isOv = cfg_is_override($key);
        $val  = $f['type'] === 'secret' ? '' : (string) cfg($key, ''); ?>
      <tr>
        <th style="width:200px"><?= h($f['label']) ?>
          <?php if ($isOv): ?><span class="badge">db</span><?php endif; ?>
        </th>
        <td>
          <input class="mono" style="width:100%;max-width:560px"
                 type="<?= $f['type'] === 'secret' ? 'password' : ($f['type'] === 'number' ? 'number' : 'text') ?>"
                 name="cfg[<?= h($key) ?>]" value="<?= h($val) ?>"
                 <?= $f['type'] === 'secret' && $isOv ? 'placeholder="unchanged"' : '' ?>>
          <div class="dim" style="font-size:11px;margin-top:3px"><?= h($f['hint']) ?></div>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody></table>
    <div class="btnrow" style="margin-top:12px">
      <button type="submit">Save</button>
    </div>
  </form>
  <form method="post" style="margin-top:8px"
        onsubmit="return confirm('Discard all database values and use config.php?')">
    <?= csrf_field() ?><input type="hidden" name="do" value="cfg_reset">
    <button class="sec" type="submit">Reset to config.php</button>
  </form>
</div>

<div class="card">
  <h2>Automation cron</h2>
  <p class="dim">Runs events, hold expiry and the rotation. Add to crontab:</p>
  <pre>* * * * * php <?= h(WOLFTV_ROOT) ?>/tick.php</pre>
</div>
<?php
page_foot();