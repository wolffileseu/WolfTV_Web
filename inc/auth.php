<?php
/** WolfTV Panel — authentication & users (DB-backed, roles). */
declare(strict_types=1);

function current_user(): ?array
{
    if (empty($_SESSION['uid'])) {
        return null;
    }
    static $u = null;
    if ($u === null) {
        $u = q1('SELECT id, username, role FROM users WHERE id = ?', [$_SESSION['uid']]);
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
    $rank = ['viewer' => 0, 'operator' => 1, 'admin' => 2];
    return ($rank[user_role()] ?? -1) >= ($rank[$needed] ?? 99);
}

function attempt_login(string $user, string $pass): bool
{
    $row = q1('SELECT id, password_hash FROM users WHERE username = ?', [$user]);
    if (!$row || !password_verify($pass, $row['password_hash'])) {
        return false;
    }
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$row['id'];
    q('UPDATE users SET last_login = NOW() WHERE id = ?', [$row['id']]);
    activity('login: ' . $user);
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
        'role'          => $role,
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
        if (attempt_login((string)($_POST['username'] ?? ''), (string)($_POST['password'] ?? ''))) {
            header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
            exit;
        }
        $GLOBALS['login_error'] = 'Invalid username or password.';
    }
    if (($_GET['do'] ?? '') === 'logout') {
        logout();
        header('Location: index.php');
        exit;
    }
    if (!current_user()) {
        render_login($GLOBALS['login_error'] ?? null);
        exit;
    }
}

function require_role(string $role): void
{
    if (!role_at_least($role)) {
        http_response_code(403);
        page_head('Forbidden');
        echo '<div class="card"><h2>Forbidden</h2><p class="dim">This action requires the '
           . h($role) . ' role.</p></div>';
        page_foot();
        exit;
    }
}
