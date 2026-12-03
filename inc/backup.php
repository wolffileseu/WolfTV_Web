<?php
/**
 * WolfTV Panel — backup and restore.
 *
 * A backup is one zip:
 *   manifest.json                 panel version, schema, time, tables, agent part
 *   db/<table>.ndjson             every row of every panel table, one JSON object a line
 *   agent/wolftv-agent-backup.tar.gz   the agent's settings (GET /backup), optional
 *   agent/cam-N.tar.gz                 the same for camera N (several cameras)
 *
 * Stored in data/panel-backups/ (the Docker package mounts it to ./backups on the
 * host); the tick makes one every night when switched on and keeps the last N.
 * Restore: the database tables in the backup replace the current rows (tables
 * the backup does not have stay as they are; the schema version stays), and
 * the agent part goes to POST /backup/restore (the agent keeps its token and
 * listen address and restarts; ET keeps running).
 *
 * The archive holds secrets (users' password hashes, the agent token, Twitch
 * and stream keys): admins only, the folder is denied to the web.
 */
declare(strict_types=1);

const BACKUP_KIND = 'wolftv-panel-backup';

function backup_dir(): string
{
    $d = WOLFTV_ROOT . '/data/panel-backups';
    if (!is_dir($d)) {
        @mkdir($d, 0770, true);
    }
    return $d;
}

/** Valid backup file name (no paths). */
function backup_name_ok(string $n): bool
{
    return (bool) preg_match('/^wolftv-backup-[A-Za-z0-9_.-]{1,80}\.zip$/', $n) && strpos($n, '..') === false;
}

function backup_settings(): array
{
    $d = ['on' => false, 'keep' => 7, 'agent' => true];
    $j = json_decode((string) setting_get('backup.cfg', ''), true);
    $v = is_array($j) ? array_merge($d, array_intersect_key($j, $d)) : $d;
    $v['on'] = (bool) $v['on'];
    $v['agent'] = (bool) $v['agent'];
    $v['keep'] = max(1, min(90, (int) $v['keep']));
    return $v;
}

/** The panel's tables (as the database has them). */
function backup_tables(): array
{
    return array_map(fn($r) => (string) array_values($r)[0], qa('SHOW TABLES'));
}

/** Raw agent call (non-JSON body / answer). [code, body, error] */
function agent_raw(string $method, string $path, ?string $body = null, string $ctype = 'application/octet-stream', int $timeout = 60): array
{
    $ch = curl_init(rtrim(cam()['url'], '/') . $path);
    $h = ['Authorization: Bearer ' . cam()['token'], 'User-Agent: WolfTV-Panel/' . WOLFTV_PANEL_VERSION];
    if ($body !== null) {
        $h[] = 'Content-Type: ' . $ctype;
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER     => $h,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $res = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($res === false) {
        return [0, '', $err ?: 'request failed'];
    }
    return [$code, (string) $res, null];
}

/** Error text of a JSON error answer of the agent. */
function agent_raw_error(int $code, string $body): string
{
    $j = json_decode($body, true);
    if (is_array($j) && !empty($j['error'])) {
        return (string) $j['error'];
    }
    if ($code === 404) {
        return 'the agent has no backup support (needs agent v1.10+)';
    }
    if ($code === 401 || $code === 403) {
        return "the agent rejected the panel's token (HTTP $code)";
    }
    return "HTTP $code";
}

/**
 * Make a backup. Returns ['ok', 'file', 'size', 'tables', 'rows', 'agent', 'agent_error'].
 * The database part never depends on the agent: an unreachable agent only
 * leaves its part out (agent_error says why).
 */
/** Zip entry of a camera's agent archive (camera 1 keeps the pre-1.9 name). */
function backup_agent_entry(int $cam): string
{
    return $cam === 1 ? 'agent/wolftv-agent-backup.tar.gz' : "agent/cam-$cam.tar.gz";
}

function backup_create(bool $withAgent, string $why): array
{
    if (!class_exists('ZipArchive')) {
        return ['ok' => false, 'error' => 'PHP zip extension missing (php-zip)'];
    }
    $dir = backup_dir();
    if (!is_dir($dir) || !is_writable($dir)) {
        return ['ok' => false, 'error' => "backup folder $dir is not writable"];
    }
    $suffix = ['auto' => '-auto', 'pre-restore' => '-pre-restore'][$why] ?? '';
    $file = 'wolftv-backup-' . date('Ymd-His') . $suffix . '.zip';
    $path = "$dir/$file";
    $tmpFiles = [];
    $zip = new ZipArchive();
    if ($zip->open($path . '.part', ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        return ['ok' => false, 'error' => 'cannot create the zip'];
    }
    $pdo = db();
    $tables = [];
    $rows = 0;
    try {
        foreach (backup_tables() as $t) {
            $tmp = tempnam(sys_get_temp_dir(), 'wtvbk');
            $tmpFiles[] = $tmp;
            $fh = fopen($tmp, 'wb');
            $n = 0;
            // unbuffered: big statistics tables do not have to fit in memory
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
            $st = $pdo->query('SELECT * FROM `' . str_replace('`', '', $t) . '`');
            while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
                fwrite($fh, json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
                $n++;
            }
            $st->closeCursor();
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
            fclose($fh);
            $zip->addFile($tmp, "db/$t.ndjson");
            $tables[$t] = $n;
            $rows += $n;
        }
    } catch (Throwable $e) {
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        $zip->close();
        @unlink($path . '.part');
        array_map('unlink', array_filter($tmpFiles, 'is_file'));
        return ['ok' => false, 'error' => 'database: ' . $e->getMessage()];
    }

    // every camera's agent: camera 1 -> agent/wolftv-agent-backup.tar.gz, camera N -> agent/cam-N.tar.gz
    $agentOk = false;
    $agentErr = null;
    $agentCams = [];
    if ($withAgent) {
        $keep = cam_id();
        foreach (cam_list() as $c) {
            if (!$c['enabled']) {
                continue;
            }
            cam_set($c['id']);
            [$code, $body, $err] = agent_raw('GET', '/backup', null, '', 60);
            $label = cam_multi() ? $c['name'] . ': ' : '';
            if ($err !== null) {
                $agentErr = ($agentErr ? "$agentErr; " : '') . $label . $err;
            } elseif ($code !== 200 || substr($body, 0, 2) !== "\x1f\x8b") {
                $agentErr = ($agentErr ? "$agentErr; " : '') . $label . agent_raw_error($code, $body);
            } else {
                $zip->addFromString(backup_agent_entry($c['id']), $body);
                $agentCams[] = $c['id'];
                $agentOk = $agentOk || $c['id'] === 1;
            }
        }
        cam_set($keep);
        $agentOk = $agentOk || $agentCams !== [];
    }
    $manifest = [
        'kind' => BACKUP_KIND, 'panel' => WOLFTV_PANEL_VERSION, 'schema' => db_schema_latest(),
        'created' => date('c'), 'why' => $why, 'tables' => $tables, 'agent' => $agentOk,
        'agent_url' => (string) cfg('agent.url'), 'agent_cameras' => $agentCams,
    ];
    $zip->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    $ok = $zip->close();
    array_map('unlink', array_filter($tmpFiles, 'is_file'));
    if (!$ok || !rename($path . '.part', $path)) {
        @unlink($path . '.part');
        return ['ok' => false, 'error' => 'writing the zip failed (disk full?)'];
    }
    @chmod($path, 0640);
    return ['ok' => true, 'file' => $file, 'size' => filesize($path), 'tables' => count($tables), 'rows' => $rows,
            'agent' => $agentOk, 'agent_error' => $agentErr];
}

/** Stored backups, newest first: name, size, time, manifest (if readable). */
function backup_list(): array
{
    $out = [];
    foreach (glob(backup_dir() . '/wolftv-backup-*.zip') ?: [] as $p) {
        $n = basename($p);
        if (!backup_name_ok($n)) {
            continue;
        }
        $out[] = ['name' => $n, 'size' => (int) filesize($p), 'mtime' => (int) filemtime($p), 'manifest' => backup_manifest($p)];
    }
    usort($out, fn($a, $b) => $b['mtime'] <=> $a['mtime']);
    return $out;
}

function backup_manifest(string $path): ?array
{
    if (!class_exists('ZipArchive')) {
        return null;
    }
    $z = new ZipArchive();
    if ($z->open($path, ZipArchive::RDONLY) !== true) {
        return null;
    }
    $m = json_decode((string) $z->getFromName('manifest.json'), true);
    $z->close();
    return is_array($m) && ($m['kind'] ?? '') === BACKUP_KIND ? $m : null;
}

/**
 * Keep the newest $keep nightly backups and the newest 5 made before a
 * restore. Backups made by hand or uploaded are never deleted.
 */
function backup_prune(int $keep): int
{
    $gone = 0;
    foreach (['-auto.zip' => $keep, '-pre-restore.zip' => 5] as $suffix => $n) {
        $set = array_values(array_filter(backup_list(), fn($b) => str_ends_with($b['name'], $suffix)));
        foreach (array_slice($set, $n) as $b) {
            if (@unlink(backup_dir() . '/' . $b['name'])) {
                $gone++;
            }
        }
    }
    return $gone;
}

/** Nightly backup from tick.php (once a day at 04:27, if switched on). */
function backup_tick(): void
{
    $s = backup_settings();
    // from 04:27 on (a tick busy with a switch may miss the exact minute)
    if (!$s['on'] || (int) date('G') !== 4 || (int) date('i') < 27 || setting_get('backup.last_auto', '') === date('Y-m-d')) {
        return;
    }
    setting_set('backup.last_auto', date('Y-m-d'));
    $r = backup_create($s['agent'], 'auto');
    if (!$r['ok']) {
        activity('backup: nightly backup failed: ' . $r['error'], 'error');
        return;
    }
    $gone = backup_prune($s['keep']);
    activity(sprintf('backup: nightly %s (%s)%s%s', $r['file'], backup_size($r['size']),
        $r['agent_error'] ? ' — without the agent part: ' . $r['agent_error'] : '',
        $gone ? ", $gone old removed" : ''), $r['agent_error'] ? 'warn' : 'info');
}

function backup_size(int $b): string
{
    return $b >= 1048576 ? sprintf('%.1f MB', $b / 1048576) : sprintf('%d KB', max(1, (int) round($b / 1024)));
}

/**
 * Restore a backup file. $db: the panel tables; $agent: the agent's settings;
 * $agentConfig: including the agent's config.json (paths, OBS -- only on the
 * same kind of machine). Returns ['ok', 'msg', 'log' => [...]].
 */
function backup_restore(string $path, bool $db, bool $agent, bool $agentConfig): array
{
    $log = [];
    $m = backup_manifest($path);
    if (!$m) {
        return ['ok' => false, 'msg' => 'not a WolfTV panel backup (no manifest)', 'log' => []];
    }
    if ((int) ($m['schema'] ?? 0) > db_schema_latest()) {
        return ['ok' => false, 'msg' => 'the backup comes from a newer panel (' . ($m['panel'] ?? '?') . '): update this panel first', 'log' => []];
    }
    $z = new ZipArchive();
    if ($z->open($path, ZipArchive::RDONLY) !== true) {
        return ['ok' => false, 'msg' => 'cannot open the zip', 'log' => []];
    }
    if ($db) {
        // the current database first, in case this was the wrong backup
        $pre = backup_create(false, 'pre-restore');
        if (!$pre['ok']) {
            $z->close();
            return ['ok' => false, 'msg' => 'could not save the current database first: ' . $pre['error'], 'log' => []];
        }
        $log[] = 'current database saved as ' . $pre['file'];
        backup_prune(backup_settings()['keep']);
    }
    $ok = true;
    if ($db) {
        try {
            $n = backup_restore_db($z, $log);
            $log[] = "database: $n rows restored";
        } catch (Throwable $e) {
            $ok = false;
            $log[] = 'database: ' . $e->getMessage() . ' — nothing changed';
        }
    }
    if ($agent) {
        $any = false;
        $keep = cam_id();
        cam_list(true);     // the restored database may have other cameras
        foreach (cam_list() as $c) {
            $tgz = $z->getFromName(backup_agent_entry($c['id']));
            if ($tgz === false) {
                continue;
            }
            $any = true;
            $label = cam_multi() ? 'agent ' . $c['name'] : 'agent';
            cam_set($c['id']);
            [$code, $body, $err] = agent_raw('POST', '/backup/restore' . ($agentConfig ? '' : '?config=0'), $tgz, 'application/gzip', 60);
            $j = json_decode($body, true);
            if ($err === null && is_array($j) && str_contains((string) ($j['error'] ?? ''), 'nothing to restore')) {
                $log[] = "$label: nothing to restore (that agent had only its config.json)";
            } elseif ($err !== null || $code !== 200 || !is_array($j) || empty($j['ok'])) {
                $ok = false;
                $log[] = "$label: " . ($err ?? agent_raw_error($code, $body));
            } else {
                $log[] = "$label: restored " . implode(', ', (array) ($j['restored'] ?? [])) . ' — '
                    . (!empty($j['restarting']) ? 'the agent restarts (ET keeps running)' : (string) ($j['note'] ?? ''));
            }
        }
        cam_set($keep);
        if (!$any) {
            $log[] = 'agent: the backup has no agent part';
        }
    }
    $z->close();
    return ['ok' => $ok, 'msg' => $ok ? 'Backup restored.' : 'Restore finished with errors.', 'log' => $log];
}

/** Replace the rows of every table the backup has, in one transaction. */
function backup_restore_db(ZipArchive $z, array &$log): int
{
    $pdo = db();
    $have = array_flip(backup_tables());
    $plan = [];
    for ($i = 0; $i < $z->numFiles; $i++) {
        $name = (string) $z->getNameIndex($i);
        if (!preg_match('#^db/([A-Za-z0-9_]+)\.ndjson$#', $name, $mm)) {
            continue;
        }
        if (!isset($have[$mm[1]])) {
            $log[] = "database: table {$mm[1]} does not exist here — skipped";
            continue;
        }
        $plan[$mm[1]] = $name;
    }
    if (!$plan) {
        throw new RuntimeException('no tables in the backup');
    }
    $total = 0;
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $pdo->beginTransaction();
    try {
        foreach ($plan as $t => $name) {
            $cols = array_column(qa("SHOW COLUMNS FROM `$t`"), 'Field');
            $colSet = array_flip($cols);
            $pdo->exec("DELETE FROM `$t`");
            $fh = $z->getStream($name);
            if (!$fh) {
                throw new RuntimeException("cannot read $name");
            }
            $batch = [];
            $useCols = null;
            $flush = function () use (&$batch, &$useCols, $pdo, $t, &$total) {
                if (!$batch) {
                    return;
                }
                $ph = '(' . implode(',', array_fill(0, count($useCols), '?')) . ')';
                $sql = "INSERT INTO `$t` (`" . implode('`,`', $useCols) . '`) VALUES ' . implode(',', array_fill(0, count($batch), $ph));
                $vals = [];
                foreach ($batch as $r) {
                    foreach ($useCols as $c) {
                        $vals[] = $r[$c] ?? null;
                    }
                }
                $pdo->prepare($sql)->execute($vals);
                $total += count($batch);
                $batch = [];
            };
            while (($line = fgets($fh)) !== false) {
                $r = json_decode($line, true);
                if (!is_array($r)) {
                    continue;
                }
                if ($t === 'settings' && ($r['k'] ?? '') === 'schema_version') {
                    continue;   // this database's schema stays
                }
                $r = array_intersect_key($r, $colSet);
                $keys = array_keys($r);
                if ($useCols !== null && $keys !== $useCols) {
                    $flush();
                }
                $useCols = $keys;
                $batch[] = $r;
                if (count($batch) >= 300) {
                    $flush();
                }
            }
            $flush();
            fclose($fh);
        }
        // the schema version row of this database (deleted with settings)
        if (isset($plan['settings'])) {
            $pdo->prepare("INSERT INTO settings (k, v) VALUES ('schema_version', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")
                ->execute([(string) db_schema_latest()]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        throw $e;
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    cfg_overrides(true);
    return $total;
}
