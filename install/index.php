<?php
/**
 * WolfTV Panel — web installer.
 *
 * One page with everything the panel needs: requirements check, MySQL /
 * MariaDB (optionally creates the database and user with an admin account),
 * agent connection, server source, panel options, automation and the first
 * admin. Every connection can be tested before installing. It writes
 * config.php, creates the schema and the admin, and can delete itself.
 *
 * Refuses to run once config.php exists (delete it to re-run), so it can't be
 * abused after setup.
 */
declare(strict_types=1);

define('WOLFTV_ROOT', dirname(__DIR__));
require WOLFTV_ROOT . '/inc/db.php';   // db_migrations(), db_schema_latest()

session_name('wolftv_install');
session_start();

const MIN_PHP        = '8.1.0';
const PASS_MIN       = 8;
const TOKEN_MIN      = 16;     // the agent refuses shorter tokens
const DEFAULT_TZ     = 'Europe/Luxembourg';
const DEF_ENDPOINT   = 'https://wolffiles.eu/api/v1/tracker/servers?limit=100&game=etl';
const DEF_OVERLAY    = 'https://events.wolffiles.eu/overlay.html?server={id}&poll=10';
const DEF_WOLFFILES  = 'https://wolffiles.eu';

$cfgFile = WOLFTV_ROOT . '/config.php';

/* ------------------------------------------------------------------ helpers */

function h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

function json_reply(array $d, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function csrf(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function csrf_ok(): bool
{
    return isset($_POST['csrf']) && hash_equals($_SESSION['csrf'] ?? '', (string) $_POST['csrf']);
}

/** Posted value (trimmed), or the default. */
function in(string $k, string $default = ''): string
{
    return array_key_exists($k, $_POST) ? trim((string) $_POST[$k]) : $default;
}

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

/** GET a URL (http/https only). Returns [code, body, error]. */
function http_get(string $url, array $headers = [], int $timeout = 8): array
{
    if (!preg_match('#^https?://#i', $url) || !function_exists('curl_init')) {
        return [0, '', 'not an http(s) URL'];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_HTTPHEADER     => array_merge(['Accept: application/json', 'User-Agent: WolfTV-Panel-Installer'], $headers),
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
    ]);
    $body = curl_exec($ch);
    $err  = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$code, $body === false ? '' : (string) $body, $body === false ? ($err ?: 'request failed') : ''];
}

function is_cloudflare(string $body): bool
{
    return stripos($body, 'cloudflare') !== false || stripos($body, 'just a moment') !== false;
}

/* ------------------------------------------------------------- requirements */

/** [label, ok, detail, fatal] */
function requirements(string $cfgFile): array
{
    $r   = [];
    $r[] = ['PHP ' . MIN_PHP . '+', version_compare(PHP_VERSION, MIN_PHP, '>='), 'running ' . PHP_VERSION, true];
    foreach (['pdo_mysql' => 'database', 'curl' => 'agent + tracker calls', 'mbstring' => 'text handling', 'json' => 'agent API', 'session' => 'sign-in'] as $ext => $why) {
        $r[] = ["PHP extension $ext", extension_loaded($ext), $why, true];
    }
    $r[] = ['PHP extension zip', class_exists('ZipArchive'), 'one-click panel updates (System page)', false];
    $writable = is_file($cfgFile) ? is_writable($cfgFile) : is_writable(WOLFTV_ROOT);
    $r[] = ['config.php writable', $writable,
            $writable ? WOLFTV_ROOT : 'not writable — you can copy the generated file by hand at the end', false];
    $r[] = ['HTTPS', is_https(), is_https() ? 'secure cookies on' : 'recommended for a public panel', false];
    return $r;
}

/* ----------------------------------------------------------------- database */

function db_cfg(): array
{
    return [
        'host'    => in('db_host', '127.0.0.1') ?: '127.0.0.1',
        'port'    => (int) (in('db_port', '3306') ?: 3306),
        'name'    => in('db_name'),
        'user'    => in('db_user'),
        'pass'    => (string) ($_POST['db_pass'] ?? ''),
        'charset' => 'utf8mb4',
    ];
}

function pdo_connect(string $host, int $port, ?string $name, string $user, string $pass): PDO
{
    $dsn = "mysql:host=$host;port=$port;charset=utf8mb4" . ($name !== null ? ";dbname=$name" : '');
    return new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 5,
    ]);
}

/** Safe identifier (database / user name). */
function ident_ok(string $s): bool
{
    return (bool) preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $s);
}

/**
 * With a privileged account: create the database and the panel user if they
 * don't exist, and grant the user all rights on that database. Returns notes.
 */
function db_provision(array $db, string $adminUser, string $adminPass): array
{
    $notes = [];
    $pdo = pdo_connect($db['host'], $db['port'], null, $adminUser, $adminPass);
    $pdo->exec('CREATE DATABASE IF NOT EXISTS `' . $db['name'] . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $notes[] = "database `{$db['name']}` ready";

    // Grant the user for the host the server actually sees this web server
    // as (USER() = 'root@<that host>'; e.g. 172.17.0.1 for MySQL in Docker),
    // plus localhost/127.0.0.1 for a local server.
    $seen  = substr((string) strrchr((string) $pdo->query('SELECT USER()')->fetchColumn(), '@'), 1);
    $local = in_array($db['host'], ['127.0.0.1', 'localhost', '::1'], true);
    $hosts = array_values(array_unique(array_filter(array_merge(
        [$seen !== '' ? $seen : '%'],
        $local ? ['localhost', '127.0.0.1'] : []
    ))));
    foreach ($hosts as $hst) {
        $exists = (int) $pdo->query('SELECT COUNT(*) FROM mysql.user WHERE User = ' . $pdo->quote($db['user'])
                                  . ' AND Host = ' . $pdo->quote($hst))->fetchColumn();
        if ($exists) {
            $notes[] = "user {$db['user']}@$hst exists — password left unchanged";
        } else {
            $pdo->exec('CREATE USER ' . $pdo->quote($db['user']) . '@' . $pdo->quote($hst)
                     . ' IDENTIFIED BY ' . $pdo->quote($db['pass']));
            $notes[] = "user {$db['user']}@$hst created";
        }
        $pdo->exec('GRANT ALL PRIVILEGES ON `' . $db['name'] . '`.* TO ' . $pdo->quote($db['user']) . '@' . $pdo->quote($hst));
    }
    $pdo->exec('FLUSH PRIVILEGES');
    return $notes;
}

/** Create / update the schema and record the version. */
function db_install_schema(PDO $pdo): void
{
    $sql = (string) file_get_contents(__DIR__ . '/schema.sql');
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
        $pdo->exec($stmt);
    }
    // the migration steps are idempotent: run them too, so an old database
    // reused for a reinstall ends up complete
    foreach (db_migrations() as $stmts) {
        foreach ($stmts as $stmt) {
            $pdo->exec($stmt);
        }
    }
    $pdo->prepare("INSERT INTO settings (k, v) VALUES ('schema_version', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")
        ->execute([(string) db_schema_latest()]);
}

/* ------------------------------------------------------------- connection tests */

if (!is_file($cfgFile) && ($_POST['action'] ?? '') !== '' && str_starts_with((string) $_POST['action'], 'test_')) {
    if (!csrf_ok()) {
        json_reply(['ok' => false, 'msg' => 'Session expired — reload the page.']);
    }
    switch ($_POST['action']) {
        case 'test_db':
            $db = db_cfg();
            if ($db['name'] === '' || $db['user'] === '') {
                json_reply(['ok' => false, 'msg' => 'Enter database name and user first.']);
            }
            try {
                $pdo = pdo_connect($db['host'], $db['port'], $db['name'], $db['user'], $db['pass']);
                $ver = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
                $has = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'users'")->fetchColumn();
                json_reply(['ok' => true, 'msg' => "Connected — server $ver" . ($has ? '. Panel tables already exist (they are kept, users too).' : '. Database is empty.')]);
            } catch (Throwable $e) {
                $msg = $e->getMessage();
                $hint = '';
                if (str_contains($msg, 'Unknown database') || str_contains($msg, '1049')) {
                    $hint = ' — the database does not exist yet: tick “create database and user” below.';
                } elseif (str_contains($msg, 'Access denied') || str_contains($msg, '1045')) {
                    $hint = ' — wrong user/password, or the user does not exist yet: tick “create database and user”.';
                }
                json_reply(['ok' => false, 'msg' => 'Connection failed: ' . $msg . $hint]);
            }
            // no break: json_reply exits
        case 'test_db_admin':
            $db = db_cfg();
            try {
                $pdo = pdo_connect($db['host'], $db['port'], null, in('db_admin_user'), (string) ($_POST['db_admin_pass'] ?? ''));
                $grants = implode(' ', $pdo->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN));
                $can = stripos($grants, 'ALL PRIVILEGES ON *.*') !== false || stripos($grants, 'CREATE USER') !== false;
                json_reply(['ok' => $can, 'msg' => $can ? 'Admin account OK — it can create the database and user.'
                                                         : 'Connected, but this account may not be allowed to create users/databases.']);
            } catch (Throwable $e) {
                json_reply(['ok' => false, 'msg' => 'Admin connection failed: ' . $e->getMessage()]);
            }
        case 'test_agent':
            $url = rtrim(in('agent_url'), '/');
            [$code, $body, $err] = http_get($url . '/status', ['Authorization: Bearer ' . in('agent_token')]);
            if ($err !== '') {
                json_reply(['ok' => false, 'msg' => "Agent not reachable: $err. Is it running, and is port open for this host?"]);
            }
            $j = json_decode($body, true);
            if ($code === 401 || $code === 403) {
                json_reply(['ok' => false, 'msg' => 'Agent answers, but rejects the token — it must equal "token" in the agent\'s config.json.']);
            }
            if (!is_array($j)) {
                json_reply(['ok' => false, 'msg' => "Something answered (HTTP $code), but not the agent."]);
            }
            $v = (string) ($j['agent_version'] ?? '?');
            $s = !empty($j['et_running']) ? 'ET running' . (!empty($j['server']) ? ' on ' . $j['server'] : '') : 'ET not running';
            json_reply(['ok' => true, 'msg' => "Agent $v — $s, OBS " . (!empty($j['obs_up']) ? 'up' : 'down') . '.']);
        case 'test_source':
            [$code, $body, $err] = http_get(in('servers_endpoint', DEF_ENDPOINT), [], 15);
            if ($err !== '') {
                json_reply(['ok' => false, 'msg' => "Server list not reachable: $err"]);
            }
            $j = json_decode($body, true);
            if (!is_array($j)) {
                json_reply(['ok' => false, 'msg' => "No JSON (HTTP $code)" . (is_cloudflare($body) ? ' — blocked by a Cloudflare challenge for this host. Ask the tracker admin to allow it.' : '.')]);
            }
            $rows = $j['data'] ?? (isset($j[0]) ? $j : []);
            $online = count(array_filter((array) $rows, fn($s) => is_array($s) && !empty($s['is_online'])));
            json_reply(['ok' => true, 'msg' => count((array) $rows) . " servers listed, $online online."]);
    }
    json_reply(['ok' => false, 'msg' => 'unknown test']);
}

/* ------------------------------------------------------------ delete install/ */

if (($_POST['action'] ?? '') === 'delete_install') {
    if (!csrf_ok() || empty($_SESSION['install_done'])) {
        http_response_code(403);
        exit('Only right after an installation, from the same browser.');
    }
    $ok = true;
    foreach (glob(__DIR__ . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
        if (is_file($f)) {
            $ok = @unlink($f) && $ok;
        }
    }
    $ok = @rmdir(__DIR__) && $ok;
    if ($ok) {
        unset($_SESSION['install_done'], $_SESSION['install_result']);
        header('Location: ../index.php');
        exit;
    }
    $_SESSION['install_result']['delete_failed'] = true;
    header('Location: ./');
    exit;
}

/* ------------------------------------------------------------------ install */

$errors = [];

if (!is_file($cfgFile) && ($_POST['action'] ?? '') === 'install') {
    if (!csrf_ok()) {
        $errors[] = 'Session expired — please submit again.';
    }
    foreach (requirements($cfgFile) as [$label, $ok, $detail, $fatal]) {
        if ($fatal && !$ok) {
            $errors[] = "Requirement missing: $label ($detail).";
        }
    }

    $db         = db_cfg();
    $createDb   = isset($_POST['db_create']);
    $agentUrl   = rtrim(in('agent_url', 'http://127.0.0.1:8788'), '/');
    $agentToken = in('agent_token');
    $endpoint   = in('servers_endpoint', DEF_ENDPOINT) ?: DEF_ENDPOINT;
    $overlay    = in('overlay_template', DEF_OVERLAY);
    $wfApi      = rtrim(in('wolffiles_api', DEF_WOLFFILES) ?: DEF_WOLFFILES, '/');
    $tz         = in('timezone', DEFAULT_TZ);
    $twitch     = preg_replace('/[^A-Za-z0-9_]/', '', (string) preg_replace('#^.*twitch\.tv/#i', '', in('twitch_channel'))) ?? '';
    $adminUser  = in('admin_user');
    $adminPass  = (string) ($_POST['admin_pass'] ?? '');
    $auto = [];
    foreach (['rotation_hours' => [12, 1], 'manual_hold_minutes' => [120, 1], 'event_pre_minutes' => [15, 0],
              'event_post_minutes' => [15, 0], 'history_size' => [5, 1], 'min_players' => [1, 0]] as $k => [$def, $min]) {
        $v = in($k, (string) $def);
        $auto[$k] = max($min, $v === '' ? $def : (int) $v);
    }

    if (!ident_ok($db['name'])) $errors[] = 'Database name: letters, digits, _ and - only.';
    if (!ident_ok($db['user'])) $errors[] = 'Database user: letters, digits, _ and - only.';
    if ($createDb && in('db_admin_user') === '') $errors[] = 'To create the database and user, enter a MySQL admin account (e.g. root).';
    if ($createDb && $db['pass'] === '') $errors[] = 'Set a password for the new database user.';
    if (!preg_match('#^https?://[^\s/]+#i', $agentUrl)) $errors[] = 'Agent URL must look like http://host:8788.';
    if (strlen($agentToken) < TOKEN_MIN) $errors[] = 'Agent token: at least ' . TOKEN_MIN . ' characters (the agent refuses shorter ones).';
    foreach (['Server list endpoint' => $endpoint, 'Wolffiles API' => $wfApi] as $label => $u) {
        if (!preg_match('#^https?://\S+$#i', $u)) $errors[] = "$label must be an http(s):// URL.";
    }
    if ($overlay !== '' && !preg_match('#^https?://\S+$#i', $overlay)) $errors[] = 'Overlay template must be an http(s):// URL or empty.';
    if (!in_array($tz, timezone_identifiers_list(), true)) $errors[] = 'Unknown time zone.';
    if (!preg_match('/^[\w.\-@]{2,64}$/u', $adminUser)) $errors[] = 'Admin username: 2–64 characters, letters, digits and . _ - @.';
    if (strlen($adminPass) < PASS_MIN) $errors[] = 'Admin password: at least ' . PASS_MIN . ' characters.';
    if ($adminPass !== (string) ($_POST['admin_pass2'] ?? '')) $errors[] = 'The two admin passwords differ.';

    $notes = [];
    if (!$errors) {
        try {
            if ($createDb) {
                $notes = db_provision($db, in('db_admin_user'), (string) ($_POST['db_admin_pass'] ?? ''));
            }
            $pdo = pdo_connect($db['host'], $db['port'], $db['name'], $db['user'], $db['pass']);
            db_install_schema($pdo);
            $notes[] = 'schema v' . db_schema_latest() . ' installed';

            // admin: create, or promote + reset an existing account of that name
            $row = $pdo->prepare('SELECT id FROM users WHERE username = ?');
            $row->execute([$adminUser]);
            $hash = password_hash($adminPass, PASSWORD_DEFAULT);
            if ($id = $row->fetchColumn()) {
                $pdo->prepare("UPDATE users SET password_hash = ?, role = 'admin' WHERE id = ?")->execute([$hash, $id]);
                $notes[] = "existing user $adminUser is now admin with the new password";
            } else {
                $pdo->prepare("INSERT INTO users (username, password_hash, role) VALUES (?, ?, 'admin')")->execute([$adminUser, $hash]);
                $notes[] = "admin $adminUser created";
            }
            $pdo->prepare("INSERT INTO activity_log (level, message) VALUES ('info', ?)")
                ->execute(['panel installed by the web installer (admin ' . $adminUser . ')']);
        } catch (Throwable $e) {
            $errors[] = 'Database setup failed: ' . $e->getMessage();
        }
    }

    if (!$errors) {
        $cfg = [
            'db'         => $db,
            'agent'      => ['url' => $agentUrl, 'token' => $agentToken],
            'servers'    => ['endpoint' => $endpoint, 'overlay_template' => $overlay],
            'wolffiles'  => ['api' => $wfApi],
            'twitch'     => ['channel' => $twitch],
            'panel'      => ['timezone' => $tz],
            'automation' => $auto,
            'security'   => ['app_key' => bin2hex(random_bytes(16)),
                             'secure_cookies' => isset($_POST['secure_cookies'])],
        ];
        $php = "<?php\n// Generated by the WolfTV Panel installer on " . date('c') . "\n"
             . "// Holds secrets: never commit or publish this file.\n"
             . 'return ' . var_export($cfg, true) . ";\n";
        $written = @file_put_contents($cfgFile, $php, LOCK_EX) !== false;
        if ($written) {
            @chmod($cfgFile, 0640);
        }
        $_SESSION['install_done']   = true;
        $_SESSION['install_result'] = [
            'notes'   => $notes,
            'written' => $written,
            'config'  => $written ? '' : $php,
            'cron'    => '* * * * * php ' . WOLFTV_ROOT . '/tick.php',
        ];
        header('Location: ./');
        exit;
    }
}

/* ------------------------------------------------------------------- render */

$done   = !empty($_SESSION['install_done']) ? ($_SESSION['install_result'] ?? []) : null;
$locked = is_file($cfgFile) && $done === null;
$reqs   = requirements($cfgFile);
$fatal  = (bool) array_filter($reqs, fn($r) => $r[3] && !$r[1]);
$nginx  = stripos((string) ($_SERVER['SERVER_SOFTWARE'] ?? ''), 'nginx') !== false;
$tzSel  = in('timezone', in_array(date_default_timezone_get(), [DEFAULT_TZ, 'UTC'], true) ? DEFAULT_TZ : date_default_timezone_get());

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Install · WolfTV Panel</title>
<link rel="icon" href="../favicon.ico">
<link rel="stylesheet" href="../assets/panel.css">
<style>
  .instwrap{width:min(760px,94vw); margin:40px auto 60px}
  .instwrap .loginlogo{margin-bottom:6px}
  .instwrap .loginsub{text-align:center}
  .card label{display:block; font:600 10px/1 var(--mono); letter-spacing:1.5px; text-transform:uppercase; color:var(--dim); margin:0 0 14px}
  .card label input,.card label select{display:block; width:100%; margin-top:7px; text-transform:none; letter-spacing:0}
  .card label.chk{display:flex; gap:8px; align-items:center; text-transform:none; letter-spacing:0; font:14px var(--sans); color:var(--ink)}
  .card label.chk input{display:inline; width:auto; margin:0}
  .row{display:grid; gap:12px; grid-template-columns:repeat(auto-fit,minmax(150px,1fr))}
  .hint{font:12px/1.5 var(--sans); color:var(--dim); margin:-6px 0 14px}
  .test{display:flex; gap:10px; align-items:center; margin-top:4px}
  .test span{font-size:13px}
  .req td{padding:6px 10px} .req td:nth-child(2){white-space:nowrap}
  #dbadmin{display:none} #dbadmin.on{display:block}
  details summary{cursor:pointer; color:var(--dim); font-size:13px}
</style>
</head>
<body>
<div class="instwrap">
  <img class="loginlogo" src="../assets/img/logo.png" alt="WolfTV — Powered by Wolffiles.eu" width="340" height="170">
  <div class="loginsub">panel installer</div>

<?php if ($locked): ?>
  <div class="card">
    <h2>Already installed</h2>
    <p class="dim">A <code>config.php</code> already exists. For safety the installer won't run again.
       To reinstall, delete <code>config.php</code> and reload this page.</p>
    <p class="warn">Delete the <code>install/</code> folder on the server.</p>
    <p><a href="../index.php">→ Go to the panel</a></p>
  </div>

<?php elseif ($done !== null): ?>
  <div class="card">
    <h2>Setup complete</h2>
    <ul>
      <?php foreach ($done['notes'] ?? [] as $n): ?><li><?= h($n) ?></li><?php endforeach; ?>
      <li><?= !empty($done['written']) ? 'config.php written' : '<span class="warn">config.php could not be written — copy it below</span>' ?></li>
    </ul>
    <?php if (empty($done['written'])): ?>
      <p>Create <code><?= h(WOLFTV_ROOT) ?>/config.php</code> with this content, then continue:</p>
      <textarea readonly style="height:260px" onclick="this.select()"><?= h($done['config'] ?? '') ?></textarea>
    <?php endif; ?>
  </div>

  <div class="card">
    <h2>1 · Automation cron</h2>
    <p class="dim">Runs events, manual-hold expiry and the rotation. As the web server user
       (e.g. <code>crontab -u www-data -e</code>):</p>
    <pre class="box"><?= h($done['cron'] ?? '') ?></pre>
  </div>

  <div class="card">
    <h2>2 · Web server check</h2>
    <p class="dim" id="webcheck">checking whether protected files are reachable from the web…</p>
    <details<?= $nginx ? ' open' : '' ?>><summary>nginx rules</summary>
      <pre class="box">location ~ ^/(config(\.example)?\.php|tick\.php|update\.php|inc/|data/|install/schema\.sql) { deny all; }
location ~ \.(md|zip)$ { deny all; }</pre>
      <p class="dim" style="font-size:12px">Add inside the panel's <code>server { }</code> block (adjust the path if the panel lives in a sub-folder), then reload nginx. Apache uses the bundled <code>.htaccess</code> files (needs <code>AllowOverride All</code>).</p>
    </details>
  </div>

  <div class="card">
    <h2>3 · Remove the installer</h2>
    <?php if (!empty($done['delete_failed'])): ?>
      <p class="err">Could not delete <code>install/</code> — remove it by hand.</p>
    <?php endif; ?>
    <form method="post" class="btnrow">
      <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
      <input type="hidden" name="action" value="delete_install">
      <button>Delete install/ and sign in</button>
      <a href="../index.php">or sign in now and delete it later</a>
    </form>
  </div>
  <script>
  (async () => {
    const el = document.getElementById('webcheck');
    const probes = ['../config.example.php', '../README.md', '../install/schema.sql'];
    const open = [];
    for (const p of probes) {
      try { const r = await fetch(p, {cache:'no-store'}); if (r.ok) open.push(p.replace('../','')); } catch (e) {}
    }
    el.className = open.length ? 'warn' : 'ok';
    el.textContent = open.length
      ? 'Reachable from the web: ' + open.join(', ') + ' — add the deny rules below (nginx) or allow .htaccess (Apache).'
      : 'Protected files are not reachable from the web. 👍';
  })();
  </script>

<?php else: ?>
  <div class="card">
    <h2>Requirements</h2>
    <table class="req"><tbody>
    <?php foreach ($reqs as [$label, $ok, $detail, $isFatal]): ?>
      <tr><td><?= $ok ? '<span class="ok">✔</span>' : ($isFatal ? '<span class="err">✘</span>' : '<span class="warn">!</span>') ?></td>
          <td><?= h($label) ?></td><td class="dim"><?= h($detail) ?></td></tr>
    <?php endforeach; ?>
    </tbody></table>
    <?php if ($fatal): ?><p class="err">Fix the missing requirements (✘) and reload this page.</p><?php endif; ?>
  </div>

  <?php foreach ($errors as $e): ?><div class="flash error"><?= h($e) ?></div><?php endforeach; ?>

  <form method="post" id="inst" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
    <input type="hidden" name="action" value="install">

    <div class="card">
      <h2>1 · Database (MySQL / MariaDB)</h2>
      <div class="row">
        <label>Host<input name="db_host" value="<?= h(in('db_host', '127.0.0.1')) ?>"></label>
        <label>Port<input name="db_port" type="number" value="<?= h(in('db_port', '3306')) ?>"></label>
      </div>
      <div class="row">
        <label>Database name<input name="db_name" value="<?= h(in('db_name', 'wolftv_panel')) ?>" required></label>
        <label>Database user<input name="db_user" value="<?= h(in('db_user', 'wolftv')) ?>" required></label>
        <label>Password<input name="db_pass" type="password" value="<?= h((string) ($_POST['db_pass'] ?? '')) ?>" autocomplete="new-password"></label>
      </div>
      <div class="test"><button type="button" class="sec" data-test="test_db">Test connection</button><span></span></div>

      <label class="chk" style="margin-top:16px"><input type="checkbox" name="db_create" id="dbcreate" <?= isset($_POST['db_create']) ? 'checked' : '' ?>>
        Create the database and user for me</label>
      <div id="dbadmin" class="<?= isset($_POST['db_create']) ? 'on' : '' ?>">
        <p class="hint">Needs a MySQL account that may create databases and users (e.g. <code>root</code>).
           It is used once and not stored. An existing user keeps its password.</p>
        <div class="row">
          <label>MySQL admin user<input name="db_admin_user" value="<?= h(in('db_admin_user', 'root')) ?>"></label>
          <label>MySQL admin password<input name="db_admin_pass" type="password" autocomplete="off"></label>
        </div>
        <div class="test"><button type="button" class="sec" data-test="test_db_admin">Test admin account</button><span></span></div>
      </div>
    </div>

    <div class="card">
      <h2>2 · WolfTV agent</h2>
      <label>Agent URL<input name="agent_url" value="<?= h(in('agent_url', 'http://127.0.0.1:8788')) ?>" placeholder="http://stream-pc:8788"></label>
      <p class="hint">Where the agent listens (<code>listen</code> in its <code>config.json</code>). Firewall that port to this web server only.</p>
      <label>Agent token<input name="agent_token" id="token" value="<?= h(in('agent_token')) ?>" minlength="<?= TOKEN_MIN ?>" required></label>
      <p class="hint">Must equal <code>token</code> in the agent's <code>config.json</code> (min <?= TOKEN_MIN ?> characters).
         <a href="#" id="gentoken">Generate one</a> and put it there too.</p>
      <div class="test"><button type="button" class="sec" data-test="test_agent">Test agent</button><span></span></div>
    </div>

    <div class="card">
      <h2>3 · Server source &amp; overlay</h2>
      <label>Server list endpoint<input name="servers_endpoint" value="<?= h(in('servers_endpoint', DEF_ENDPOINT)) ?>"></label>
      <p class="hint">JSON list of ET servers for the rotation pool (fields: ip, port, is_online, needs_password, current_players, …).</p>
      <div class="test"><button type="button" class="sec" data-test="test_source">Test server list</button><span></span></div>
      <label style="margin-top:14px">Wolffiles API<input name="wolffiles_api" value="<?= h(in('wolffiles_api', DEF_WOLFFILES)) ?>"></label>
      <p class="hint">Server lookup and online statistics for the OBS overlay.</p>
      <label>Overlay template <span class="dim">(optional)</span><input name="overlay_template" value="<?= h(in('overlay_template', DEF_OVERLAY)) ?>"></label>
      <p class="hint">Handed to the agent on every switch; <code>{id}</code> becomes the tracker server id. Empty = none.</p>
    </div>

    <div class="card">
      <h2>4 · Panel</h2>
      <div class="row">
        <label>Time zone
          <select name="timezone">
            <?php foreach (timezone_identifiers_list() as $z): ?>
              <option<?= $z === $tzSel ? ' selected' : '' ?>><?= h($z) ?></option>
            <?php endforeach; ?>
          </select></label>
        <label>Twitch channel <span class="dim">(optional)</span><input name="twitch_channel" value="<?= h(in('twitch_channel')) ?>" placeholder="channel name"></label>
      </div>
      <p class="hint">Event times are entered in this time zone. The Twitch channel embeds the player on the Preview page.</p>
      <label class="chk"><input type="checkbox" name="secure_cookies" <?= (isset($_POST['secure_cookies']) || ($_POST === [] && is_https())) ? 'checked' : '' ?>>
        Panel is served over HTTPS only (secure cookies)</label>
      <details style="margin-top:12px"><summary>Automation (can be changed later under Settings)</summary>
        <div class="row" style="margin-top:12px">
          <label>Rotation (hours)<input type="number" min="1" name="rotation_hours" value="<?= h(in('rotation_hours', '12')) ?>"></label>
          <label>Manual hold (min)<input type="number" min="1" name="manual_hold_minutes" value="<?= h(in('manual_hold_minutes', '120')) ?>"></label>
          <label>History size<input type="number" min="1" name="history_size" value="<?= h(in('history_size', '5')) ?>"></label>
        </div>
        <div class="row">
          <label>Event pre (min)<input type="number" min="0" name="event_pre_minutes" value="<?= h(in('event_pre_minutes', '15')) ?>"></label>
          <label>Event post (min)<input type="number" min="0" name="event_post_minutes" value="<?= h(in('event_post_minutes', '15')) ?>"></label>
          <label>Min players<input type="number" min="0" name="min_players" value="<?= h(in('min_players', '1')) ?>"></label>
        </div>
      </details>
    </div>

    <div class="card">
      <h2>5 · Admin account</h2>
      <label>Username<input name="admin_user" value="<?= h(in('admin_user', 'admin')) ?>" required autocomplete="username"></label>
      <div class="row">
        <label>Password<input type="password" name="admin_pass" minlength="<?= PASS_MIN ?>" required autocomplete="new-password" placeholder="min <?= PASS_MIN ?> characters"></label>
        <label>Repeat password<input type="password" name="admin_pass2" minlength="<?= PASS_MIN ?>" required autocomplete="new-password"></label>
      </div>
    </div>

    <button type="submit" style="width:100%;padding:13px"<?= $fatal ? ' disabled' : '' ?>>Install WolfTV Panel</button>
  </form>

  <script>
  const form = document.getElementById('inst');
  document.getElementById('dbcreate').addEventListener('change', e =>
    document.getElementById('dbadmin').classList.toggle('on', e.target.checked));
  document.getElementById('gentoken').addEventListener('click', e => {
    e.preventDefault();
    const b = new Uint8Array(24); crypto.getRandomValues(b);
    document.getElementById('token').value = Array.from(b, x => x.toString(16).padStart(2, '0')).join('');
  });
  form.querySelectorAll('[data-test]').forEach(btn => btn.addEventListener('click', async () => {
    const out = btn.nextElementSibling;
    out.className = 'dim'; out.textContent = 'testing…'; btn.disabled = true;
    const fd = new FormData(form); fd.set('action', btn.dataset.test);
    try {
      const d = await (await fetch('./', {method: 'POST', body: fd})).json();
      out.className = d.ok ? 'ok' : 'err'; out.textContent = d.msg;
    } catch (e) { out.className = 'err'; out.textContent = 'test failed: ' + e; }
    btn.disabled = false;
  }));
  </script>
<?php endif; ?>
</div>
</body></html>
