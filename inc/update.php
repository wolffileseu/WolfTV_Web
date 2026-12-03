<?php
/**
 * WolfTV Panel — self-update from GitHub releases.
 *
 * check:   GET releases/latest of `update.repo` (default wolffileseu/WolfTV_Web),
 *          compare its tag with WOLFTV_PANEL_VERSION, remember the result.
 * install: download the release zip + SHA256SUMS, verify the checksum, unpack
 *          into a temp dir, sanity-check it, back up every file it replaces
 *          (data/backups/<version>-<time>/), copy the new files over and roll
 *          back from the backup if anything fails.
 *
 * Never touched: config.php, data/, install/ (an installed panel must not get
 * its installer back). Schema migrations run on the next request.
 *
 * A private repository needs `update.github_token` (Settings): a fine-grained
 * token with read access to the repository's contents.
 */
declare(strict_types=1);

const UPDATE_DEFAULT_REPO = 'wolffileseu/WolfTV_Web';
const UPDATE_CHECK_EVERY  = 6 * 3600;       // cron re-check interval
const UPDATE_KEEP_PATHS   = ['config.php', 'data', 'install'];
const UPDATE_KEEP_BACKUPS = 3;

function update_repo(): string
{
    $r = trim((string) cfg('update.repo', UPDATE_DEFAULT_REPO));
    return preg_match('#^[\w.\-]+/[\w.\-]+$#', $r) ? $r : UPDATE_DEFAULT_REPO;
}

/** "v1.2.0" -> "1.2.0" */
function update_norm(string $tag): string
{
    return ltrim(trim($tag), 'vV');
}

/** GitHub API / download request. Returns [code, body, error]. */
function update_http(string $url, string $accept = 'application/vnd.github+json', int $timeout = 20): array
{
    $h = ['Accept: ' . $accept, 'User-Agent: WolfTV-Panel/' . WOLFTV_PANEL_VERSION,
          'X-GitHub-Api-Version: 2022-11-28'];
    $tok = trim((string) cfg('update.github_token', ''));
    if ($tok !== '') {
        $h[] = 'Authorization: Bearer ' . $tok;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER     => $h,
        // asset downloads redirect to a signed storage URL; curl drops the
        // Authorization header when the host changes (no UNRESTRICTED_AUTH)
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
    ]);
    $body = curl_exec($ch);
    $err  = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$code, $body === false ? '' : (string) $body, $body === false ? ($err ?: 'request failed') : ''];
}

/** Stored state of the last check. */
function update_state(): array
{
    $j = json_decode((string) setting_get('update.state', ''), true);
    return is_array($j) ? $j : [];
}

/** True if the last check found a newer release than the running panel. */
function update_available(): ?array
{
    $s = update_state();
    if (empty($s['latest']) || version_compare(update_norm($s['latest']), WOLFTV_PANEL_VERSION, '<=')) {
        return null;
    }
    return $s;
}

/**
 * Ask GitHub for the latest release and store the result. Returns the state
 * (with `error` on failure). $ifDue: only if the last check is old enough.
 */
function update_check(bool $ifDue = false): array
{
    $prev = update_state();
    if ($ifDue && time() - (int) ($prev['checked_at'] ?? 0) < UPDATE_CHECK_EVERY) {
        return $prev;
    }
    $st = ['checked_at' => time(), 'current' => WOLFTV_PANEL_VERSION] + array_intersect_key($prev, ['latest' => 1, 'url' => 1, 'notes' => 1, 'zip' => 1, 'sums' => 1]);
    [$code, $body, $err] = update_http('https://api.github.com/repos/' . update_repo() . '/releases/latest');
    $j = json_decode($body, true);
    if ($err !== '') {
        $st['error'] = $err;
    } elseif ($code === 404) {
        $st['error'] = trim((string) cfg('update.github_token', '')) === ''
            ? 'no release found — the repository is private: set a GitHub token under Settings'
            : 'no release found (or the token has no access to ' . update_repo() . ')';
    } elseif ($code === 401 || $code === 403) {
        $st['error'] = 'GitHub refused the request (HTTP ' . $code . ') — check the token' . (stripos($body, 'rate limit') !== false ? ' (rate limited)' : '');
    } elseif (!is_array($j) || empty($j['tag_name'])) {
        $st['error'] = 'unexpected answer from GitHub (HTTP ' . $code . ')';
    } else {
        $st['latest'] = (string) $j['tag_name'];
        $st['url']    = (string) ($j['html_url'] ?? '');
        $st['notes']  = mb_substr((string) ($j['body'] ?? ''), 0, 4000);
        $st['zip'] = $st['sums'] = null;
        foreach ((array) ($j['assets'] ?? []) as $a) {
            $name = (string) ($a['name'] ?? '');
            if (preg_match('/^wolftv-panel-.*\.zip$/', $name)) {
                $st['zip'] = ['name' => $name, 'url' => (string) $a['url']];
            } elseif ($name === 'SHA256SUMS') {
                $st['sums'] = ['name' => $name, 'url' => (string) $a['url']];
            }
        }
        unset($st['error']);
    }
    $wasNew = update_available();
    setting_set('update.state', json_encode($st, JSON_UNESCAPED_SLASHES));
    if (!$wasNew && ($n = update_available())) {
        activity('panel update available: ' . $n['latest'] . ' (running ' . WOLFTV_PANEL_VERSION . ')');
    }
    return $st;
}

/* ---------------------------------------------------------------- install */

/** Relative path of every file under $dir (forward slashes). */
function update_list_files(string $dir): array
{
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile()) {
            $out[] = str_replace('\\', '/', substr($f->getPathname(), strlen($dir) + 1));
        }
    }
    sort($out);
    return $out;
}

function update_is_kept(string $rel): bool
{
    foreach (UPDATE_KEEP_PATHS as $k) {
        if ($rel === $k || str_starts_with($rel, $k . '/')) {
            return true;
        }
    }
    return false;
}

function update_rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                                        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}

/** Things that would stop an install, as messages (empty = fine). */
function update_preflight(): array
{
    $p = [];
    if (!class_exists('ZipArchive')) {
        $p[] = 'PHP extension zip is missing (needed to unpack the release).';
    }
    if (!function_exists('curl_init')) {
        $p[] = 'PHP extension curl is missing.';
    }
    if (!is_writable(WOLFTV_ROOT)) {
        $p[] = 'The panel directory is not writable by PHP (' . WOLFTV_ROOT . ').';
    }
    $data = WOLFTV_ROOT . '/data';
    if (!is_dir($data) && !@mkdir($data, 0750, true) || !is_writable($data)) {
        $p[] = 'data/ is not writable (backups go there).';
    }
    return $p;
}

/**
 * Download, verify and install the latest release. Returns
 * ['ok' => bool, 'msg' => string, 'log' => string[]].
 */
function update_install(): array
{
    $log = [];
    $fail = fn(string $m) => ['ok' => false, 'msg' => $m, 'log' => $log];

    if ($pf = update_preflight()) {
        return $fail(implode(' ', $pf));
    }
    $lock = fopen(cache_dir() . '/update.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        return $fail('Another update is running.');
    }
    ignore_user_abort(true);
    @set_time_limit(300);

    $st = update_check();
    if (!empty($st['error'])) {
        return $fail('Update check failed: ' . $st['error']);
    }
    if (!update_available()) {
        return $fail('Already up to date (' . WOLFTV_PANEL_VERSION . ').');
    }
    if (empty($st['zip']) || empty($st['sums'])) {
        return $fail('Release ' . $st['latest'] . ' has no panel zip / SHA256SUMS asset.');
    }
    $tag = (string) $st['latest'];

    // 1. download + verify
    [$c1, $zipData, $e1] = update_http($st['zip']['url'], 'application/octet-stream', 120);
    [$c2, $sums, $e2]    = update_http($st['sums']['url'], 'application/octet-stream', 30);
    if ($e1 !== '' || $c1 !== 200 || $zipData === '') {
        return $fail("Download of {$st['zip']['name']} failed: " . ($e1 ?: "HTTP $c1"));
    }
    if ($e2 !== '' || $c2 !== 200) {
        return $fail('Download of SHA256SUMS failed: ' . ($e2 ?: "HTTP $c2"));
    }
    $want = null;
    foreach (preg_split('/\r?\n/', $sums) as $line) {
        if (preg_match('/^([0-9a-f]{64})\s+\*?(\S+)$/i', trim($line), $m) && $m[2] === $st['zip']['name']) {
            $want = strtolower($m[1]);
        }
    }
    $have = hash('sha256', $zipData);
    if ($want === null || !hash_equals($want, $have)) {
        return $fail('Checksum mismatch for ' . $st['zip']['name'] . ' — not installed.');
    }
    $log[] = "downloaded {$st['zip']['name']} (" . round(strlen($zipData) / 1024) . ' KiB), sha256 ok';

    // 2. unpack into a temp dir and check it is a panel of the announced version
    $work = cache_dir() . '/update-' . bin2hex(random_bytes(4));
    @mkdir($work, 0700, true);
    $zipFile = $work . '/release.zip';
    file_put_contents($zipFile, $zipData);
    unset($zipData);
    $zip = new ZipArchive();
    if ($zip->open($zipFile) !== true) {
        update_rrmdir($work);
        return $fail('The release zip cannot be opened.');
    }
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $n = (string) $zip->getNameIndex($i);
        if (str_contains($n, '..') || str_starts_with($n, '/') || str_contains($n, '\\')) {
            $zip->close();
            update_rrmdir($work);
            return $fail('The release zip contains an unsafe path: ' . $n);
        }
    }
    $zip->extractTo($work . '/x');
    $zip->close();
    $src = $work . '/x/wolftv-panel';
    $boot = @file_get_contents($src . '/inc/bootstrap.php');
    if ($boot === false || !preg_match("/WOLFTV_PANEL_VERSION', '([^']+)'/", $boot, $vm)) {
        update_rrmdir($work);
        return $fail('The release zip does not look like a WolfTV Panel.');
    }
    if (update_norm($vm[1]) !== update_norm($tag)) {
        update_rrmdir($work);
        return $fail("The zip says version {$vm[1]}, the release is $tag — not installed.");
    }
    foreach (update_list_files($src) as $rel) {
        if (!str_ends_with($rel, '.php')) {
            continue;
        }
        $code = (string) file_get_contents("$src/$rel");
        if (function_exists('token_get_all')) {
            try {
                token_get_all($code, TOKEN_PARSE);   // syntax check without executing
            } catch (Throwable $e) {
                update_rrmdir($work);
                return $fail("Syntax error in the new $rel — not installed.");
            }
        }
    }

    // 3. everything to copy, and is it writable?
    $files = array_values(array_filter(update_list_files($src), fn($r) => !update_is_kept($r)));
    $blocked = [];
    foreach ($files as $rel) {
        $dst = WOLFTV_ROOT . '/' . $rel;
        $dir = dirname($dst);
        // the new file is written next to the old one and renamed over it,
        // so the directory must be writable too, not just the file
        $parent = $dir;
        while (!is_dir($parent) && $parent !== WOLFTV_ROOT && $parent !== dirname($parent)) {
            $parent = dirname($parent);
        }
        if ((is_file($dst) && !is_writable($dst)) || !is_writable($parent)) {
            $blocked[] = $rel;
        }
    }
    if ($blocked) {
        update_rrmdir($work);
        return $fail('Not writable by PHP: ' . implode(', ', array_slice($blocked, 0, 8))
                   . (count($blocked) > 8 ? ' …' : '') . ' — fix the file owner (e.g. chown -R www-data).');
    }

    // 4. back up what gets replaced
    $bak = WOLFTV_ROOT . '/data/backups/' . WOLFTV_PANEL_VERSION . '-' . date('Ymd-His');
    @mkdir($bak, 0750, true);
    $replaced = [];
    $created  = [];
    foreach ($files as $rel) {
        $dst = WOLFTV_ROOT . '/' . $rel;
        if (is_file($dst)) {
            @mkdir(dirname("$bak/$rel"), 0750, true);
            if (!@copy($dst, "$bak/$rel")) {
                update_rrmdir($work);
                return $fail("Backup of $rel failed — nothing was changed.");
            }
            $replaced[] = $rel;
        } else {
            $created[] = $rel;
        }
    }
    $log[] = count($replaced) . ' files backed up to data/backups/' . basename($bak);

    // 5. copy, roll back on the first failure
    $done = [];
    foreach ($files as $rel) {
        $dst = WOLFTV_ROOT . '/' . $rel;
        if (!is_dir(dirname($dst))) {
            @mkdir(dirname($dst), 0755, true);
        }
        $tmp = $dst . '.wtvnew';
        if (!@copy("$src/$rel", $tmp) || !@rename($tmp, $dst)) {
            @unlink($tmp);
            foreach ($done as $d) {
                in_array($d, $created, true)
                    ? @unlink(WOLFTV_ROOT . '/' . $d)
                    : @copy("$bak/$d", WOLFTV_ROOT . '/' . $d);
            }
            update_rrmdir($work);
            activity("panel update to $tag failed at $rel — rolled back", 'error');
            return $fail("Copying $rel failed — rolled back to " . WOLFTV_PANEL_VERSION . '.');
        }
        $done[] = $rel;
    }
    update_rrmdir($work);
    if (function_exists('opcache_reset')) {
        @opcache_reset();
    }
    $log[] = count($files) . ' files installed (' . count($created) . ' new)';

    // 6. keep only the newest backups
    $all = glob(WOLFTV_ROOT . '/data/backups/*', GLOB_ONLYDIR) ?: [];
    usort($all, fn($a, $b) => filemtime($b) <=> filemtime($a));
    foreach (array_slice($all, UPDATE_KEEP_BACKUPS) as $old) {
        update_rrmdir($old);
    }

    $st['installed_at'] = time();
    setting_set('update.state', json_encode($st, JSON_UNESCAPED_SLASHES));
    activity('panel updated ' . WOLFTV_PANEL_VERSION . " -> $tag by " . actor());
    return ['ok' => true, 'msg' => 'Panel updated to ' . $tag . '. Database changes apply on the next page load.', 'log' => $log];
}
