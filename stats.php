<?php
/**
 * WolfTV Panel — statistics: air time, Twitch viewers, servers, maps, players
 * (camera time, kills, highlights), automatic Twitch clips and viewer votes.
 * Data: stats_* tables (tick.php, one sample a minute) and the agent's
 * /twitch/clips.
 */
require __DIR__ . '/inc/bootstrap.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    require_role('operator');
    if (($_POST['do'] ?? '') === 'clips') {
        $body = [
            'enabled'          => isset($_POST['enabled']),
            'min_score'        => (int) ($_POST['min_score'] ?? 9),
            'min_interval_sec' => (int) ($_POST['min_interval'] ?? 2) * 60,
            'to_chat'          => isset($_POST['to_chat']),
        ];
        $res = agent('POST', '/twitch/clips', $body, 10);
        if ((int) ($res['_code'] ?? 0) === 404) {
            flash('error', 'This needs agent v1.9.0 or newer (System → install the agent update).');
        } elseif ($err = agent_error($res)) {
            flash('error', "Clip settings refused: $err");
        } else {
            flash('ok', 'Clip settings saved.');
            activity(sprintf('auto clips %s (score ≥ %d, every %d min) by %s', $body['enabled'] ? 'ON' : 'OFF',
                $body['min_score'], $body['min_interval_sec'] / 60, actor()));
        }
    }
    redirect('stats.php#clips');
}

$periods = ['1' => '24 hours', '7' => '7 days', '30' => '30 days', '90' => '90 days'];
$days = (string) ($_GET['days'] ?? '7');
if (!isset($periods[$days])) {
    $days = '7';
}
$d = (int) $days;
$since = date('Y-m-d H:i:s', time() - $d * 86400);

$dbErr = null;
try {
    $tot = qa('SELECT COUNT(*) n, SUM(on_air) air, SUM(twitch_live = 1) live, AVG(CASE WHEN twitch_live = 1 THEN viewers END) avgv,
                     MAX(viewers) peak, SUM(CASE WHEN twitch_live = 1 THEN viewers ELSE 0 END) vmin, MIN(ts) first
              FROM stats_samples WHERE camera = ? AND ts >= ?', [cam_id(), $since])[0];
    $peakAt = qa('SELECT ts, hostname, map FROM stats_samples WHERE camera = ? AND ts >= ? AND viewers IS NOT NULL ORDER BY viewers DESC, ts DESC LIMIT 1', [cam_id(), $since])[0] ?? null;
    // chart buckets: hours for 24 h, days otherwise
    $fmt = $d <= 1 ? '%Y-%m-%d %H:00' : '%Y-%m-%d';
    $buckets = qa("SELECT DATE_FORMAT(ts, '$fmt') b, COUNT(*) n, SUM(on_air) air,
                         AVG(CASE WHEN twitch_live = 1 THEN viewers END) avgv, MAX(viewers) peak
                  FROM stats_samples WHERE camera = ? AND ts >= ? GROUP BY b ORDER BY b", [cam_id(), $since]);
    $servers = qa("SELECT server_addr, MAX(hostname) hostname, COUNT(*) mins, AVG(CASE WHEN twitch_live = 1 THEN viewers END) avgv, MAX(viewers) peak
                  FROM stats_samples WHERE camera = ? AND ts >= ? AND on_air = 1 AND server_addr <> '' GROUP BY server_addr ORDER BY mins DESC LIMIT 15", [cam_id(), $since]);
    $maps = qa("SELECT map, COUNT(*) mins, AVG(CASE WHEN twitch_live = 1 THEN viewers END) avgv
               FROM stats_samples WHERE camera = ? AND ts >= ? AND on_air = 1 AND map <> '' GROUP BY map ORDER BY mins DESC LIMIT 15", [cam_id(), $since]);
    $cam = qa("SELECT following p, COUNT(*) mins FROM stats_samples WHERE camera = ? AND ts >= ? AND on_air = 1 AND following <> ''
              AND following NOT REGEXP '^[0-9]+$'
              GROUP BY following ORDER BY mins DESC LIMIT 15", [cam_id(), $since]);
    $kills = qa('SELECT player p, SUM(kills) k FROM stats_kills WHERE camera = ? AND day >= ? GROUP BY player ORDER BY k DESC LIMIT 15',
               [cam_id(), date('Y-m-d', time() - $d * 86400)]);
    $hlTop = qa("SELECT player p, COUNT(*) n, SUM(kind = 'multikill') mk, MAX(score) best FROM stats_highlights
                WHERE camera = ? AND at >= ? AND player <> '' GROUP BY player ORDER BY n DESC, best DESC LIMIT 15", [cam_id(), $since]);
    $hlRecent = qa('SELECT at, kind, label, map, score FROM stats_highlights WHERE camera = ? AND at >= ? ORDER BY score DESC, at DESC LIMIT 15', [cam_id(), $since]);
    $votes = qa('SELECT started_at, total, winner_label, result FROM votes WHERE camera = ? AND started_at >= ? ORDER BY started_at DESC LIMIT 10', [cam_id(), $since]);
} catch (Throwable $e) {
    $dbErr = $e->getMessage();
}

$cl = agent('GET', '/twitch/clips', null, 6);
$clOld = (int) ($cl['_code'] ?? 0) === 404;
$clErr = $clOld ? null : agent_error($cl);

$hrs = fn($mins) => $mins >= 60 ? round($mins / 60, 1) . ' h' : (int) $mins . ' min';

/** Horizontal bar list. $rows: [label html, value, value text] */
function bars(array $rows): string
{
    if (!$rows) {
        return '<p class="dim">No data yet.</p>';
    }
    $max = max(1, max(array_map(fn($r) => (float) $r[1], $rows)));
    $o = '<div class="bars">';
    foreach ($rows as $r) {
        $o .= '<div class="br"><div class="bl">' . $r[0] . '</div><div class="bt"><i style="width:' . round($r[1] / $max * 100, 1)
            . '%"></i></div><div class="bv mono">' . $r[2] . '</div></div>';
    }
    return $o . '</div>';
}

page_head('Statistics');
?>
<style>
.bars{display:grid;gap:6px}
.br{display:grid;grid-template-columns:minmax(120px,38%) 1fr 92px;gap:10px;align-items:center;font-size:13px}
.bl{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.bt{height:8px;background:var(--line);border-radius:4px;overflow:hidden}
.bt i{display:block;height:100%;background:var(--live);border-radius:4px}
.bv{text-align:right;color:var(--dim);font-size:12px}
.chart{display:flex;align-items:flex-end;gap:2px;height:150px;border-bottom:1px solid var(--line);margin-top:8px}
.chart .c{flex:1;display:flex;flex-direction:column;justify-content:flex-end;height:100%;position:relative;min-width:2px}
.chart .c i{display:block;background:var(--live);border-radius:2px 2px 0 0;opacity:.85}
.chart .c b{display:block;background:rgba(75,207,122,.35);height:3px;margin-top:2px}
.chart .c:hover i{opacity:1}
.cx{display:flex;justify-content:space-between;font:500 10px var(--mono);color:var(--dim);margin-top:4px}
.twocol{display:grid;gap:18px}
@media(min-width:980px){.twocol{grid-template-columns:1fr 1fr}}
.clips{display:grid;gap:8px}
.clip{display:flex;gap:10px;align-items:center;font-size:13px;border:1px solid var(--line);border-radius:8px;padding:8px 10px}
.clip .when{font:500 11px var(--mono);color:var(--dim);min-width:120px}
</style>

<div class="card">
  <h2>Statistics</h2>
  <div class="btnrow">
    <?php foreach ($periods as $k => $l): ?>
      <a class="<?= $k === $days ? 'badge on' : 'badge' ?>" href="stats.php?days=<?= h($k) ?>" style="text-decoration:none"><?= h($l) ?></a>
    <?php endforeach; ?>
  </div>
  <?php if ($dbErr): ?>
    <p class="err" style="margin-top:12px">Statistics unavailable: <?= h($dbErr) ?></p>
  <?php elseif ((int) $tot['n'] === 0): ?>
    <p class="dim" style="margin-top:12px">No samples yet. The cron (<code>tick.php</code>) records one a minute — come back in a while.</p>
  <?php else: ?>
  <div class="statusgrid" style="margin-top:14px">
    <div class="stat"><div class="k">On air</div><div class="v"><?= h($hrs((int) $tot['air'])) ?></div></div>
    <div class="stat"><div class="k">Uptime</div><div class="v"><?= round((int) $tot['air'] / max(1, (int) $tot['n']) * 100) ?> %</div></div>
    <div class="stat"><div class="k">Live on Twitch</div><div class="v"><?= h($hrs((int) $tot['live'])) ?></div></div>
    <div class="stat"><div class="k">Avg viewers</div><div class="v"><?= $tot['avgv'] !== null ? round((float) $tot['avgv'], 1) : '–' ?></div></div>
    <div class="stat"><div class="k">Peak viewers</div><div class="v" title="<?= $peakAt ? h($peakAt['ts'] . ' · ' . et_plain((string) $peakAt['hostname']) . ' · ' . $peakAt['map']) : '' ?>"><?= $tot['peak'] !== null ? (int) $tot['peak'] : '–' ?></div></div>
    <div class="stat"><div class="k">Hours watched</div><div class="v"><?= round((int) $tot['vmin'] / 60, 1) ?></div></div>
  </div>
  <?php if ($peakAt && $tot['peak'] !== null): ?>
    <p class="dim" style="font-size:12px;margin-top:8px">Peak: <?= (int) $tot['peak'] ?> viewers at <?= h((string) $peakAt['ts']) ?> on <?= et_color((string) $peakAt['hostname']) ?> (<?= h((string) $peakAt['map']) ?>).</p>
  <?php endif; ?>

  <h3 style="margin-top:18px;font-size:13px" class="dim">Viewers per <?= $d <= 1 ? 'hour' : 'day' ?> <span style="font-weight:400">(red: average viewers · green line: share of the time on air)</span></h3>
  <?php $pk = max(1, max(array_map(fn($b) => (float) ($b['avgv'] ?? 0), $buckets ?: [['avgv' => 1]]))); ?>
  <div class="chart">
    <?php foreach ($buckets as $b): $air = (int) $b['air'] / max(1, (int) $b['n']); ?>
      <div class="c" title="<?= h($b['b']) ?> — avg <?= $b['avgv'] !== null ? round((float) $b['avgv'], 1) : 0 ?>, peak <?= (int) $b['peak'] ?> viewers, <?= round($air * 100) ?> % on air">
        <i style="height:<?= round((float) ($b['avgv'] ?? 0) / $pk * 100, 1) ?>%"></i><b style="opacity:<?= round(0.15 + $air * 0.85, 2) ?>"></b>
      </div>
    <?php endforeach; ?>
  </div>
  <div class="cx"><span><?= h((string) ($buckets[0]['b'] ?? '')) ?></span><span>max avg <?= round($pk, 1) ?></span><span><?= h((string) (end($buckets)['b'] ?? '')) ?></span></div>
  <?php endif; ?>
</div>

<?php if (!$dbErr && (int) ($tot['n'] ?? 0) > 0): ?>
<div class="twocol">
  <div class="card">
    <h2>Servers</h2>
    <?= bars(array_map(fn($r) => [et_color((string) ($r['hostname'] ?: $r['server_addr'])), (int) $r['mins'],
        $hrs((int) $r['mins']) . ($r['avgv'] !== null ? ' · ' . round((float) $r['avgv'], 1) . ' avg' : '')], $servers)) ?>
  </div>
  <div class="card">
    <h2>Maps</h2>
    <?= bars(array_map(fn($r) => ['<span class="mono">' . h((string) $r['map']) . '</span>', (int) $r['mins'],
        $hrs((int) $r['mins']) . ($r['avgv'] !== null ? ' · ' . round((float) $r['avgv'], 1) . ' avg' : '')], $maps)) ?>
  </div>
  <div class="card">
    <h2>On camera</h2>
    <p class="dim" style="font-size:12px;margin-top:-6px">Players the director followed the longest.</p>
    <?= bars(array_map(fn($r) => [h((string) $r['p']), (int) $r['mins'], $hrs((int) $r['mins'])], $cam)) ?>
  </div>
  <div class="card">
    <h2>Top fraggers</h2>
    <p class="dim" style="font-size:12px;margin-top:-6px">Kills seen by the camera on the servers it watched.</p>
    <?= bars(array_map(fn($r) => [h((string) $r['p']), (int) $r['k'], (int) $r['k'] . ' kills'], $kills)) ?>
  </div>
  <div class="card">
    <h2>Highlight makers</h2>
    <?= bars(array_map(fn($r) => [h((string) $r['p']), (int) $r['n'], (int) $r['n'] . ' · best ' . (int) $r['best']], $hlTop)) ?>
  </div>
  <div class="card">
    <h2>Best moments</h2>
    <?php if (!$hlRecent): ?><p class="dim">No highlights yet.</p><?php else: ?>
    <table><tbody><?php foreach ($hlRecent as $r): ?>
      <tr><td class="mono dim" style="white-space:nowrap"><?= h(substr((string) $r['at'], 5, 11)) ?></td><td><?= h((string) $r['label']) ?></td>
          <td class="mono dim"><?= h((string) $r['map']) ?></td><td class="mono"><?= (int) $r['score'] ?></td></tr>
    <?php endforeach; ?></tbody></table>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<div class="card" id="clips">
  <h2>Twitch clips</h2>
  <?php if ($clOld): ?>
    <p class="dim">Automatic clips need agent v1.9.0 or newer — install the agent update under System.</p>
  <?php elseif ($clErr): ?>
    <p class="err"><?= h($clErr) ?></p>
  <?php else: $cs = (array) ($cl['settings'] ?? []); ?>
    <p class="dim">The agent makes a Twitch clip of a big moment the camera was on — a few seconds after it, so the clip
       shows it — and can post the link in the Twitch chat.</p>
    <?php if (empty($cl['twitch'])): ?>
      <p class="warn">Twitch is not connected — <a href="maintenance.php#twitch-card">System → Connect with Twitch</a>.</p>
    <?php elseif (isset($cl['scope_ok']) && !$cl['scope_ok']): ?>
      <p class="warn">The Twitch token may not make clips yet: <a href="maintenance.php#twitch-card">System → Connect with Twitch</a> once more (adds the permission <code>clips:edit</code>).</p>
    <?php endif; ?>
    <?php if (!empty($cl['last_error'])): ?><p class="err" style="font-size:13px">Last attempt: <?= h((string) $cl['last_error']) ?></p><?php endif; ?>
    <?php if (role_at_least('operator')): ?>
    <form method="post" class="btnrow" style="flex-wrap:wrap;gap:14px;margin:10px 0 14px">
      <?= csrf_field() ?><input type="hidden" name="do" value="clips">
      <label style="cursor:pointer"><input type="checkbox" name="enabled" value="1"<?= !empty($cs['enabled']) ? ' checked' : '' ?>> <b>Make clips automatically</b></label>
      <label class="dim">from <select name="min_score"><?php foreach ([6 => 'double kill', 8 => 'dynamite', 9 => 'triple kill', 12 => 'quad kill', 15 => '5+ kills'] as $sc => $l): ?>
        <option value="<?= $sc ?>"<?= (int) ($cs['min_score'] ?? 9) === $sc ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></label>
      <label class="dim">at most one every <input type="number" name="min_interval" min="1" max="60" value="<?= max(1, (int) round(($cs['min_interval_sec'] ?? 120) / 60)) ?>" style="width:60px"> min</label>
      <label style="cursor:pointer" class="dim"><input type="checkbox" name="to_chat" value="1"<?= !empty($cs['to_chat']) ? ' checked' : '' ?>> post the link in the Twitch chat</label>
      <button type="submit">Save</button>
    </form>
    <?php endif; ?>
    <?php $list = array_slice((array) ($cl['clips'] ?? []), 0, 20); ?>
    <?php if (!$list): ?>
      <p class="dim">No clips yet.</p>
    <?php else: ?>
      <div class="clips"><?php foreach ($list as $c): ?>
        <div class="clip">
          <span class="when"><?= h(date('Y-m-d H:i', (int) ($c['at'] ?? 0))) ?></span>
          <span style="flex:1"><b><?= h((string) ($c['label'] ?? '')) ?></b> <span class="dim mono"><?= h((string) ($c['map'] ?? '')) ?></span>
            <?php if (($c['status'] ?? '') === 'failed'): ?><span class="err" style="font-size:12px"> · <?= h((string) ($c['error'] ?? 'failed')) ?></span><?php endif; ?>
            <?php if (($c['status'] ?? '') === 'pending'): ?><span class="dim" style="font-size:12px"> · processing…</span><?php endif; ?></span>
          <?php if (($c['status'] ?? '') === 'ok' && ext_url((string) ($c['url'] ?? '')) !== ''): ?>
            <a href="<?= h(ext_url((string) $c['url'])) ?>" target="_blank" rel="noopener">watch</a>
            <?php if (ext_url((string) ($c['edit_url'] ?? '')) !== '' && role_at_least('operator')): ?><a class="dim" href="<?= h(ext_url((string) $c['edit_url'])) ?>" target="_blank" rel="noopener">edit</a><?php endif; ?>
          <?php endif; ?>
        </div>
      <?php endforeach; ?></div>
    <?php endif; ?>
  <?php endif; ?>
</div>

<?php if (!empty($votes)): ?>
<div class="card">
  <h2>Viewer votes</h2>
  <table><tbody><?php foreach ($votes as $v): ?>
    <tr><td class="mono dim"><?= h((string) $v['started_at']) ?></td><td><?= h((string) $v['winner_label']) ?></td>
        <td class="mono"><?= (int) $v['total'] ?> votes</td><td class="dim"><?= h((string) $v['result']) ?></td></tr>
  <?php endforeach; ?></tbody></table>
</div>
<?php endif; ?>
<?php
page_foot();
