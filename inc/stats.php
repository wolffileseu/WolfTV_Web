<?php
/**
 * WolfTV Panel — statistics and viewer votes.
 *
 * tick.php calls stats_record() every minute: one row in stats_samples (on
 * air, Twitch live + viewers, server, map, players, followed player), the
 * agent's new kills (stats_kills, per day and player) and highlights
 * (stats_highlights). stats.php reads them. Kept 180 days (kills 365).
 *
 * Votes: before a rotation is due, tick.php lets the viewers choose the next
 * server (Twitch "!vote 2", or the public watch page); see vote_tick().
 */

/** Plain text of an ET name / hostname (colour codes removed). */
function et_plain(string $s): string
{
    return trim((string) preg_replace('/\^[^\^]/u', '', $s));
}

function stats_record(int $now): void
{
    $status = agent('GET', '/status', null, 8);
    if (agent_error($status)) {
        $status = [];
    }
    $tw = $status ? agent('GET', '/twitch/status', null, 6) : [];
    $t  = is_array($status['telemetry'] ?? null) ? $status['telemetry'] : [];
    $addr = (string) ($status['server'] ?? '');
    $row = $addr !== '' ? resolve_server($addr) : null;
    $live = isset($tw['live']) && !empty($tw['enabled']) ? (int) (bool) $tw['live'] : null;
    $following = (string) (($status['following'] ?? '') ?: ($t['following'] ?? ''));

    db()->prepare('INSERT IGNORE INTO stats_samples (camera, ts, on_air, twitch_live, viewers, server_addr, hostname, map, players, following)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([
            cam_id(),
            date('Y-m-d H:i:00', $now),
            (int) (!empty($status['watchdog']) && !empty($status['streaming'])),
            $live,
            $live ? (int) ($tw['viewers'] ?? 0) : null,
            mb_substr($addr, 0, 120),
            mb_substr((string) ($row['hostname'] ?? ($t['hostname'] ?? '')), 0, 160),
            mb_substr((string) ($t['map'] ?? ($row['current_map'] ?? '')), 0, 64),
            $row ? (int) ($row['current_players'] ?? 0) : null,
            mb_substr(et_plain($following), 0, 64),
        ]);
    if ($status) {
        stats_events();
    }
}

/** New kills and highlights from the agent's event feed. */
function stats_events(): void
{
    $since = (int) setting_get('stats.seq', '0');
    $res = agent('GET', '/events?since=' . $since, null, 8);
    if (agent_error($res)) {
        return;
    }
    $seq = (int) ($res['seq'] ?? 0);
    if ($seq < $since) {        // agent restarted: its sequence starts over
        setting_set('stats.seq', '0');
        return;
    }
    $kills = [];
    foreach ((array) ($res['events'] ?? []) as $e) {
        if (($e['kind'] ?? '') === 'kill' && ($e['attacker'] ?? '') !== '') {
            $p = mb_substr(et_plain((string) $e['attacker']), 0, 64);
            if ($p !== '') {
                $kills[$p] = ($kills[$p] ?? 0) + 1;
            }
        }
    }
    if ($kills) {
        $st = db()->prepare('INSERT INTO stats_kills (camera, day, player, kills) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE kills = kills + VALUES(kills)');
        foreach ($kills as $p => $n) {
            $st->execute([cam_id(), date('Y-m-d'), $p, $n]);
        }
    }
    $hl = db()->prepare('INSERT IGNORE INTO stats_highlights (camera, at, recv, kind, player, score, label, map, server_addr) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ((array) ($res['highlights'] ?? []) as $h) {
        $recv = (int) ($h['recv'] ?? 0);
        if ($recv <= 0) {
            continue;
        }
        $sec = $recv > 100000000000 ? intdiv($recv, 1000) : $recv;   // ms or s
        if ($sec < time() - 86400) {
            continue;
        }
        $hl->execute([cam_id(), date('Y-m-d H:i:s', $sec), $recv, mb_substr((string) ($h['kind'] ?? ''), 0, 24),
            mb_substr(et_plain((string) ($h['player'] ?? '')), 0, 64), (int) ($h['score'] ?? 0),
            mb_substr(stats_highlight_label($h), 0, 160), mb_substr((string) ($h['map'] ?? ''), 0, 64),
            mb_substr((string) ($h['server'] ?? ''), 0, 120)]);
    }
    setting_set('stats.seq', (string) $seq);
}

function stats_highlight_label(array $h): string
{
    $who = et_plain((string) ($h['player'] ?? ''));
    switch ($h['kind'] ?? '') {
        case 'multikill':
            $n = (int) ($h['count'] ?? 0);
            $name = [2 => 'Double kill', 3 => 'Triple kill', 4 => 'Quad kill'][$n] ?? ($n >= 5 ? "$n-kill" : 'Multikill');
            return $who !== '' ? "$name by $who" : $name;
        case 'dynamite':
            return 'Dynamite' . ($who !== '' ? " by $who" : '');
        case 'objective':
            return et_plain((string) ($h['text'] ?? '')) ?: 'Objective';
    }
    return ucfirst((string) ($h['kind'] ?? 'highlight')) . ($who !== '' ? " by $who" : '');
}

function stats_prune(): void
{
    db()->exec('DELETE FROM stats_samples WHERE ts < NOW() - INTERVAL 180 DAY');
    db()->exec('DELETE FROM stats_highlights WHERE at < NOW() - INTERVAL 180 DAY');
    db()->exec('DELETE FROM stats_kills WHERE day < CURDATE() - INTERVAL 365 DAY');
    db()->exec('DELETE FROM votes WHERE started_at < NOW() - INTERVAL 365 DAY');
}

/* ------------------------------- votes ----------------------------------- */

function vote_settings(): array
{
    $d = ['on' => false, 'minutes' => 3, 'options' => 3];
    $j = json_decode((string) setting_get('vote.cfg', ''), true);
    $v = is_array($j) ? array_merge($d, array_intersect_key($j, $d)) : $d;
    $v['on'] = (bool) $v['on'];
    $v['minutes'] = max(1, min(30, (int) $v['minutes']));
    $v['options'] = max(2, min(6, (int) $v['options']));
    return $v;
}

/** Vote choices: the fullest pool servers, not on air and not recently shown. */
function vote_candidates(array $st, int $n): array
{
    $pool = array_values(array_filter(pool_servers(), fn($s) => $s['addr'] !== ($st['server_addr'] ?? '')));
    $hist = (array) ($st['history'] ?? []);
    usort($pool, function ($a, $b) use ($hist) {
        $ha = in_array($a['addr'], $hist, true) ? 1 : 0;
        $hb = in_array($b['addr'], $hist, true) ? 1 : 0;
        return [$ha, -(int) ($a['current_players'] ?? 0)] <=> [$hb, -(int) ($b['current_players'] ?? 0)];
    });
    return array_slice($pool, 0, $n);
}

function vote_label(array $s): string
{
    $name = et_plain((string) ($s['hostname'] ?? $s['name'] ?? $s['addr']));
    if (mb_strlen($name) > 40) {
        $name = mb_substr($name, 0, 39) . '…';
    }
    $map = (string) ($s['current_map'] ?? '');
    return $name . ($map !== '' ? " | $map" : '') . ' | ' . (int) ($s['current_players'] ?? 0) . ' players';
}

/**
 * Called by tick.php in rotation mode. Starts the vote $minutes before the
 * rotation is due; when it is due, ends it and switches to the winner.
 * true = it handled this tick (switched or started a vote).
 */
function vote_tick(array $st, int $now, int $due): bool
{
    $vs  = vote_settings();
    $cur = json_decode((string) setting_get('vote.current', ''), true);
    $mine = is_array($cur) && (int) ($cur['due'] ?? 0) === $due;

    if ($now >= $due) {
        if (!$mine) {
            return false;                       // no vote for this rotation: normal pick
        }
        setting_set('vote.current', '');
        if ((int) ($cur['id'] ?? 0) === 0) {
            return false;                       // no vote could be started
        }
        $res = agent('POST', '/vote/end', [], 10);
        if (agent_error($res) || (int) ($res['id'] ?? 0) !== (int) $cur['id'] || empty($res['winner']['key'])) {
            return false;                       // agent restarted / another vote: normal pick
        }
        $w = $res['winner'];
        $addr = (string) $w['key'];
        $total = (int) ($res['total'] ?? 0);
        $still = null;
        foreach (pool_servers() as $s) {
            if ($s['addr'] === $addr) {
                $still = $s;
            }
        }
        db()->prepare('REPLACE INTO votes (camera, id, started_at, title, options, total, winner_label, winner_addr, result) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([cam_id(), (int) ($res['id'] ?? 0), date('Y-m-d H:i:s', (int) ($res['started'] ?? $now)), mb_substr((string) ($res['title'] ?? ''), 0, 120),
                json_encode($res['options'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $total,
                mb_substr((string) ($w['label'] ?? ''), 0, 160), mb_substr($addr, 0, 120), $still ? 'switched' : 'winner offline']);
        if (!$still) {
            activity("vote: winner $addr is no longer eligible — normal rotation", 'warn');
            return false;
        }
        activity(sprintf('tick: rotation due -> vote winner %s (%d of %d votes)', $addr, (int) ($w['votes'] ?? 0), $total));
        do_switch($addr, isset($still['id']) ? (int) $still['id'] : null, 'rotation');
        return true;
    }

    if (!$vs['on'] || $mine || $now < $due - $vs['minutes'] * 60) {
        return false;
    }
    $cand = vote_candidates($st, $vs['options']);
    if (count($cand) < 2) {
        activity('vote: fewer than 2 other servers in the rotation pool — no vote this time', 'warn');
        setting_set('vote.current', json_encode(['due' => $due, 'id' => 0]));   // not enough choices: no vote this time
        return false;
    }
    $opts = array_map(fn($s) => ['label' => vote_label($s), 'key' => $s['addr']], $cand);
    $res = agent('POST', '/vote', ['title' => 'Next server', 'options' => $opts, 'seconds' => max(30, $due - $now)], 10);
    if ($err = agent_error($res)) {
        activity("vote: could not start: $err", 'warn');
        setting_set('vote.current', json_encode(['due' => $due, 'id' => 0]));
        return false;
    }
    setting_set('vote.current', json_encode(['due' => $due, 'id' => (int) ($res['id'] ?? 0)]));
    activity('vote: started for the next server (' . count($opts) . ' choices, ' . round(($due - $now) / 60) . ' min)');
    return true;
}
