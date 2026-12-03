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
        $u = q1('SELECT id, username, role FROM users WHERE id = ?', [$_SESSION['uid']]) ?? false;
    }
    return $u ?: null;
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
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '?');
    if (strpos($ip, ':') !== false && ($bin = @inet_pton($ip)) !== false && strlen($bin) === 16) {
        $v4 = substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff";
        if ($v4) {
            return inet_ntop(substr($bin, 12));               // ::ffff:a.b.c.d
        }
        return inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8)) . '/64';
    }
    return substr($ip, 0, 45);
}

/** Minutes until this IP may try again, 0 if not throttled. */
function login_blocked_for(string $user = ''): int
{
    // per address, and per user name from all addresses together (an
    // attacker with many addresses), with a higher limit for the latter
    $checks = [['ip = ?', client_ip(), LOGIN_MAX_FAILS]];
    if ($user !== '') {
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
        q('DELETE FROM login_attempts WHERE ip = ?', [client_ip()]);
    } catch (Throwable $e) {
    }
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$row['id'];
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
