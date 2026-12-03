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
        if ($key === 'panel.timezone' && $val !== '' && !in_array($val, timezone_identifiers_list(), true)) {
            flash('error', "Time zone “{$val}” is unknown (use e.g. Europe/Luxembourg) — not saved.");
            continue;
        }
        if ($f['type'] === 'url' && $val !== '' && !preg_match('#^https?://[^\s]+$#i', $val)) {
            flash('error', $f['label'] . ': must be an http(s):// URL — not saved.');
            continue;
        }
        if ($val === '') {
            cfg_set($key, null);            // cleared = back to config.php
        } elseif ($f['type'] === 'number') {
            cfg_set($key, max($f['min'] ?? 0, (int) $val));
        } else {
            cfg_set($key, $val);
        }
    }
    activity('settings updated by ' . actor());
    flash('ok', 'Configuration saved.');
    redirect('settings.php');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['do'] ?? '') === 'cfg_reset') {
    csrf_check();
    foreach (array_keys(cfg_editable()) as $key) {
        cfg_set($key, null);
    }
    activity('settings reset to config.php by ' . actor());
    flash('ok', 'All overrides removed — config.php values are in effect.');
    redirect('settings.php');
}

/* user management actions */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $act = (string) ($_POST['do'] ?? '');
    $me  = (int) current_user()['id'];
    $id  = (int) ($_POST['id'] ?? 0);
    $adminCount = (int) qv("SELECT COUNT(*) FROM users WHERE role = 'admin'");

    if ($act === 'user_add') {
        $u = trim((string)($_POST['username'] ?? ''));
        $p = (string)($_POST['password'] ?? '');
        $r = in_array($_POST['role'] ?? '', ROLES, true) ? (string)$_POST['role'] : 'operator';
        if (!preg_match('/^[\w.\-@]{2,64}$/u', $u)) {
            flash('error', 'Username: 2–64 characters, letters, digits and . _ - @ only.');
        } elseif (strlen($p) < PASSWORD_MIN) {
            flash('error', 'Password must be at least ' . PASSWORD_MIN . ' characters.');
        } elseif (q1('SELECT id FROM users WHERE username = ?', [$u])) {
            flash('error', "User “{$u}” already exists.");
        } else {
            create_user($u, $p, $r);
            activity('user created by ' . actor() . ": $u ($r)");
            flash('ok', "User “{$u}” created as $r.");
        }
    }
    if ($act === 'user_del') {
        $name = qv('SELECT username FROM users WHERE id = ?', [$id]);
        if ($id === $me) {
            flash('error', "You can't delete your own account.");
        } elseif ($name !== null) {
            q('DELETE FROM users WHERE id = ?', [$id]);
            activity('user deleted by ' . actor() . ': ' . $name);
            flash('ok', "User “{$name}” deleted.");
        }
    }
    if ($act === 'user_role') {
        $r    = (string) ($_POST['role'] ?? '');
        $row  = q1('SELECT username, role FROM users WHERE id = ?', [$id]);
        if (!$row || !in_array($r, ROLES, true)) {
            flash('error', 'Unknown user or role.');
        } elseif ($id === $me) {
            flash('error', "You can't change your own role.");
        } elseif ($row['role'] === 'admin' && $r !== 'admin' && $adminCount <= 1) {
            flash('error', 'That is the last admin.');
        } elseif ($row['role'] !== $r) {
            q('UPDATE users SET role = ? WHERE id = ?', [$r, $id]);
            activity('role of ' . $row['username'] . ' set to ' . $r . ' by ' . actor());
            flash('ok', $row['username'] . " is now $r.");
        }
    }
    if ($act === 'user_pass') {
        $p    = (string)($_POST['password'] ?? '');
        $name = qv('SELECT username FROM users WHERE id = ?', [$id]);
        if ($name === null) {
            flash('error', 'Unknown user.');
        } elseif (strlen($p) < PASSWORD_MIN) {
            flash('error', 'Password must be at least ' . PASSWORD_MIN . ' characters.');
        } else {
            q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($p, PASSWORD_DEFAULT), $id]);
            activity('password changed for ' . $name . ' by ' . actor());
            flash('ok', "Password for “{$name}” changed.");
        }
    }
    redirect('settings.php');
}

/** Which config keys the panel may edit, and how to render them. */
function cfg_editable(): array
{
    return [
        'panel.timezone'                 => ['label' => 'Time zone',        'type' => 'text',   'hint' => 'for event times and logs, e.g. Europe/Luxembourg (blank = server default ' . ini_get('date.timezone') . ')'],
        'update.github_token'            => ['label' => 'GitHub token',     'type' => 'secret', 'hint' => 'only for panel updates from a private repository: fine-grained token, read access to contents (blank = keep)'],
        'update.repo'                    => ['label' => 'Update repository', 'type' => 'text',  'hint' => 'owner/name of the panel releases (default wolffileseu/WolfTV_Web)'],
        'agent.url'                      => ['label' => 'Agent URL',        'type' => 'url',    'hint' => 'http://host:8788'],
        'agent.token'                    => ['label' => 'Agent token',      'type' => 'secret', 'hint' => 'leave blank to keep the current token'],
        'servers.endpoint'               => ['label' => 'Server endpoint',  'type' => 'url',    'hint' => 'JSON list of ET servers'],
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
        'servers.overlay_template'       => ['label' => 'Overlay template', 'type' => 'url',    'hint' => '{id} is replaced by the server id'],
        'automation.rotation_hours'      => ['label' => 'Rotation',         'type' => 'number', 'min' => 1, 'hint' => 'hours on one server'],
        'automation.manual_hold_minutes' => ['label' => 'Manual hold',      'type' => 'number', 'min' => 1, 'hint' => 'minutes a manual pick holds'],
        'automation.event_pre_minutes'   => ['label' => 'Event pre',        'type' => 'number', 'hint' => 'join N min before an event'],
        'automation.event_post_minutes'  => ['label' => 'Event post',       'type' => 'number', 'hint' => 'leave N min after an event'],
        'automation.history_size'        => ['label' => 'History size',     'type' => 'number', 'min' => 1, 'hint' => "don't repeat the last N servers"],
        'automation.min_players'         => ['label' => 'Min players',      'type' => 'number', 'hint' => 'pool: minimum players on a server'],
        'wolffiles.api'                  => ['label' => 'Wolffiles API',    'type' => 'url',    'hint' => 'base URL for server lookup + online stats (default https://wolffiles.eu)'],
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
      <td>
        <?php if ($u['id'] == current_user()['id']): ?>
          <span class="mono"><?= h($u['role']) ?></span>
        <?php else: ?>
        <form method="post" class="btnrow" style="gap:6px">
          <?= csrf_field() ?><input type="hidden" name="do" value="user_role">
          <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
          <select name="role" onchange="this.form.submit()">
            <?php foreach (ROLES as $r): ?><option value="<?= h($r) ?>"<?= $u['role'] === $r ? ' selected' : '' ?>><?= h($r) ?></option><?php endforeach; ?>
          </select>
        </form>
        <?php endif; ?>
      </td>
      <td class="mono dim"><?= h($u['last_login'] ?? 'never') ?></td>
      <td>
        <form method="post" class="btnrow" style="gap:6px">
          <?= csrf_field() ?><input type="hidden" name="do" value="user_pass">
          <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
          <input type="password" name="password" placeholder="new password" minlength="<?= PASSWORD_MIN ?>" autocomplete="new-password" style="width:140px">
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
    <input name="username" placeholder="username" required maxlength="64" autocomplete="off">
    <input type="password" name="password" placeholder="password (min <?= PASSWORD_MIN ?>)" minlength="<?= PASSWORD_MIN ?>" required autocomplete="new-password">
    <select name="role"><option value="viewer">viewer</option><option value="operator" selected>operator</option><option value="admin">admin</option></select>
    <button>Create user</button>
  </form>
  <p class="dim" style="margin-top:10px">Roles — <b>viewer</b>: read-only (control, feed, log). <b>operator</b>: switch servers, follow, events. <b>admin</b>: everything incl. users.</p>
</div>

<div class="card">
  <h2>Configuration</h2>
  <p class="dim">Saved in the database. Clear a field to fall back to the value
     in <code>config.php</code>. Database credentials stay in that file.</p>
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