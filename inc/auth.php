<?php
/** WolfTV Panel — authentication & users (DB-backed, roles). */
declare(strict_types=1);

const ROLES = ['viewer', 'operator', 'admin'];
const PASSWORD_MIN = 8;
const LOGIN_MAX_FAILS = 5;        // per IP ...
const LOGIN_WINDOW_MIN = 15;      // ... within this many minutes

function current_user(): ?array
{
    if (empty($_SESSION['uid'])) {
        return null;
    }
    static $u = null;
    if ($u === null) {
        $row = q1('SELECT id, username, role, password_hash FROM users WHERE id = ?', [$_SESSION['uid']]);
        // the session is bound to the account, not only to its number: after
        // a backup restore, a user deleted and the number reused, or a password
        // change elsewhere, an old session must not become another account
        if ($row && hash_equals((string) ($_SESSION['ufp'] ?? ''), session_fingerprint($row))) {
            unset($row['password_hash']);
            $u = $row;
        } else {
            $u = false;
            if ($row !== null || !empty($_SESSION['uid'])) {
                $_SESSION = [];
            }
        }
    }
    return $u ?: null;
}

/** What ties a session to one account: its name and password hash. */
function session_fingerprint(array $row): string
{
    return hash('sha256', $row['id'] . "\0" . $row['username'] . "\0" . $row['password_hash']);
}

/** Keep the current session valid after its own password was changed. */
function session_refresh_fingerprint(int $uid): void
{
    if ((int) ($_SESSION['uid'] ?? 0) !== $uid) {
        return;
    }
    $row = q1('SELECT id, username, password_hash FROM users WHERE id = ?', [$uid]);
    if ($row) {
        $_SESSION['ufp'] = session_fingerprint($row);
    }
}

function user_role(): string
{
    return current_user()['role'] ?? 'viewer';
}

/** Role hierarchy: admin > operator > viewer. */
function role_at_least(string $needed): bool
{
    if (PHP_SAPI === 'cli') {
        return true;
    }
    $rank = array_flip(ROLES);
    return isset($rank[user_role()], $rank[$needed]) && $rank[user_role()] >= $rank[$needed];
}

/**
 * The visitor's address for rate limits, bans and the log. IPv6 counts per
 * /64: one home or server line has a whole /64 and could take a new address
 * for every request.
 */
function client_ip(): string
{
    $ip = real_client_addr();
    if (strpos($ip, ':') !== false && ($bin = @inet_pton($ip)) !== false && strlen($bin) === 16) {
        $v4 = substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff";
        if ($v4) {
            return inet_ntop(substr($bin, 12));               // ::ffff:a.b.c.d
        }
        return inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8)) . '/64';
    }
    return substr($ip, 0, 45);
}

/**
 * The visitor's address. Behind a reverse proxy listed in
 * security.trusted_proxies (config.php, or WOLFTV_TRUSTED_PROXIES), the
 * rightmost X-Forwarded-For entry that is not one of those proxies; otherwise
 * REMOTE_ADDR. Never trusts the header from anyone else.
 */
function real_client_addr(): string
{
    $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '?');
    $trusted = trusted_proxies();
    if (!$trusted || !ip_in_list($remote, $trusted)) {
        return $remote;
    }
    $hops = array_map('trim', explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')));
    for ($i = count($hops) - 1; $i >= 0; $i--) {
        $h = $hops[$i];
        if ($h === '' || @inet_pton($h) === false) {
            break;
        }
        if (!ip_in_list($h, $trusted)) {
            return $h;
        }
    }
    return $remote;
}

/** @return string[] trusted proxy addresses / CIDR ranges */
function trusted_proxies(): array
{
    $v = cfg('security.trusted_proxies');
    if (!$v) {
        $v = getenv('WOLFTV_TRUSTED_PROXIES') ?: [];
    }
    if (is_string($v)) {
        $v = preg_split('/[\s,]+/', $v, -1, PREG_SPLIT_NO_EMPTY);
    }
    return array_values(array_filter(array_map('strval', (array) $v)));
}

/** Is $ip one of the addresses or inside one of the CIDR ranges? */
function ip_in_list(string $ip, array $list): bool
{
    $bin = ip_bin($ip);
    if ($bin === null) {
        return false;
    }
    foreach ($list as $entry) {
        [$net, $bits] = array_pad(explode('/', trim((string) $entry), 2), 2, null);
        $nb = ip_bin($net);
        if ($nb === null || strlen($nb) !== strlen($bin)) {
            continue;
        }
        $max = strlen($nb) * 8;
        if ($bits !== null && (!ctype_digit($bits) || (int) $bits > $max)) {
            continue;   // malformed range: never read it as /0 (= trust everybody)
        }
        $bits = $bits === null ? $max : (int) $bits;
        $bytes = intdiv($bits, 8);
        if (substr($bin, 0, $bytes) !== substr($nb, 0, $bytes)) {
            continue;
        }
        $rest = $bits % 8;
        if ($rest === 0 || ((ord($bin[$bytes]) ^ ord($nb[$bytes])) & (0xff << (8 - $rest)) & 0xff) === 0) {
            return true;
        }
    }
    return false;
}

/** Binary address; IPv4-mapped IPv6 (::ffff:a.b.c.d) as plain IPv4. */
function ip_bin(string $ip): ?string
{
    $b = @inet_pton($ip);
    if ($b === false) {
        return null;
    }
    if (strlen($b) === 16 && substr($b, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
        return substr($b, 12);
    }
    return $b;
}

/** Minutes until this IP may try again, 0 if not throttled. */
function login_blocked_for(string $user = ''): int
{
    // per address, and per user name from all addresses together (an
    // attacker with many addresses), with a higher limit for the latter. The
    // name limit only binds addresses that failed themselves: otherwise anyone
    // could lock the real admin out by trying "admin" from a few addresses.
    $checks = [['ip = ?', client_ip(), LOGIN_MAX_FAILS]];
    $ownFails = 0;
    try {
        $ownFails = (int) (q1('SELECT COUNT(*) AS n FROM login_attempts WHERE ip = ? AND username = ?
                               AND attempted_at > NOW() - INTERVAL ' . LOGIN_WINDOW_MIN . ' MINUTE',
                              [client_ip(), mb_substr($user, 0, 64)])['n'] ?? 0);
    } catch (Throwable $e) {
    }
    if ($user !== '' && $ownFails > 0) {
        $checks[] = ['username = ?', mb_substr($user, 0, 64), LOGIN_MAX_FAILS * 4];
    }
    $wait = 0;
    foreach ($checks as [$where, $val, $max]) {
        try {
            $row = q1('SELECT COUNT(*) AS n, MIN(attempted_at) AS first FROM login_attempts
                       WHERE ' . $where . ' AND attempted_at > NOW() - INTERVAL ' . LOGIN_WINDOW_MIN . ' MINUTE',
                      [$val]);
        } catch (Throwable $e) {
            return 0;   // table missing: never lock people out over it
        }
        if ($row && (int) $row['n'] >= $max) {
            $until = strtotime((string) $row['first']) + LOGIN_WINDOW_MIN * 60;
            $wait = max($wait, 1, (int) ceil(($until - time()) / 60));
        }
    }
    return $wait;
}

function attempt_login(string $user, string $pass): bool
{
    $row = q1('SELECT id, password_hash FROM users WHERE username = ?', [$user]);
    if (!$row || !password_verify($pass, $row['password_hash'])) {
        try {
            q('INSERT INTO login_attempts (ip, username) VALUES (?, ?)', [client_ip(), mb_substr($user, 0, 64)]);
            q('DELETE FROM login_attempts WHERE attempted_at < NOW() - INTERVAL 1 DAY');
        } catch (Throwable $e) {
        }
        activity('login failed: ' . mb_substr($user, 0, 64) . ' from ' . client_ip(), 'warn');
        return false;
    }
    if (password_needs_rehash($row['password_hash'], PASSWORD_DEFAULT)) {
        q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($pass, PASSWORD_DEFAULT), $row['id']]);
    }
    try {
        // only this name's failures from this address: signing in with one's
        // own account must not wipe the record of guesses at another name
        q('DELETE FROM login_attempts WHERE ip = ? AND username = ?', [client_ip(), mb_substr($user, 0, 64)]);
    } catch (Throwable $e) {
    }
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$row['id'];
    $full = q1('SELECT id, username, password_hash FROM users WHERE id = ?', [$row['id']]);
    $_SESSION['ufp'] = $full ? session_fingerprint($full) : '';
    unset($_SESSION['csrf']);
    q('UPDATE users SET last_login = NOW() WHERE id = ?', [$row['id']]);
    activity('login: ' . $user . ' from ' . client_ip());
    return true;
}

function logout(): void
{
    $u = current_user();
    if ($u) {
        activity('logout: ' . $u['username']);
    }
    $_SESSION = [];
    session_destroy();
}

function create_user(string $user, string $pass, string $role = 'operator'): void
{
    db_insert('users', [
        'username'      => $user,
        'password_hash' => password_hash($pass, PASSWORD_DEFAULT),
        'role'          => in_array($role, ROLES, true) ? $role : 'operator',
    ]);
}

/** Gatekeeper for pages. Renders the login screen if not authenticated. */
function require_login(): void
{
    if (PHP_SAPI === 'cli') {
        return;
    }
    // handle login POST
    if (($_POST['do'] ?? '') === 'login') {
        $wait = login_blocked_for(trim((string)($_POST['username'] ?? '')));
        if ($wait > 0) {
            $GLOBALS['login_error'] = "Too many failed sign-ins. Try again in $wait min.";
        } elseif (!csrf_valid(isset($_POST['csrf']) ? (string)$_POST['csrf'] : null)) {
            $GLOBALS['login_error'] = 'Your session expired. Please sign in again.';
        } elseif (attempt_login(trim((string)($_POST['username'] ?? '')), (string)($_POST['password'] ?? ''))) {
            redirect(strtok((string)($_SERVER['REQUEST_URI'] ?? 'index.php'), '?') ?: 'index.php');
        } else {
            $GLOBALS['login_error'] = 'Invalid username or password.';
        }
    }
    if (($_POST['do'] ?? '') === 'logout') {
        if (csrf_valid(isset($_POST['csrf']) ? (string)$_POST['csrf'] : null)) {
            logout();
        }
        redirect('index.php');
    }
    if (!current_user()) {
        if (($_GET['ajax'] ?? $_POST['ajax'] ?? $_GET['data'] ?? '') !== '' || is_json_request()) {
            json_out(['error' => 'not signed in'], 401);
        }
        render_login($GLOBALS['login_error'] ?? null);
        exit;
    }
    cam_init_web();     // ?cam=N / the session's camera
}

/** True for fetch() calls that post JSON. */
function is_json_request(): bool
{
    return stripos((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== false;
}

function require_role(string $role): void
{
    if (!role_at_least($role)) {
        if (($_GET['ajax'] ?? $_POST['ajax'] ?? '') !== '' || is_json_request()) {
            json_out(['error' => "requires the $role role"], 403);
        }
        http_response_code(403);
        page_head('Forbidden');
        echo '<div class="card"><h2>Forbidden</h2><p class="dim">This action requires the '
           . h($role) . ' role.</p></div>';
        page_foot();
        exit;
    }
    cam_init_web();
}
