<?php
/** WolfTV Panel — layout, navigation, login screen. */
declare(strict_types=1);

/** Cache-buster: file mtime, so browsers refetch when the file changes. */
function asset_ver(string $rel): string
{
    $f = WOLFTV_ROOT . '/' . ltrim($rel, '/');
    return is_file($f) ? (string) filemtime($f) : '1';
}

/** URL of a static asset with cache-buster, relative to the panel root. */
function asset(string $rel, string $prefix = ''): string
{
    return h($prefix . $rel . '?v=' . asset_ver($rel));
}

function nav_items(): array
{
    // label => [file, min-role]
    return [
        'Control'   => ['index.php',    'viewer'],
        'Feed'      => ['feed.php',     'viewer'],
        'Preview'   => ['preview.php',  'viewer'],
        'Players'   => ['players.php',  'viewer'],
        'Chat'      => ['chat.php',     'operator'],
        'Replay'    => ['replay.php',   'operator'],
        'Director'  => ['director.php', 'operator'],
        'Rotation'  => ['rotation.php', 'operator'],
        'Overlay'   => ['overlay-settings.php', 'operator'],
        'Events'    => ['events.php',   'operator'],
        'Stats'     => ['stats.php',    'viewer'],
        'Log'       => ['log.php',      'viewer'],
        'System'    => ['maintenance.php', 'admin'],
        'Backup'    => ['backup.php',   'admin'],
        'Settings'  => ['settings.php', 'admin'],
    ];
}

/** Security headers for every panel page. */
function send_page_headers(): void
{
    if (headers_sent()) {
        return;
    }
    header('Content-Type: text/html; charset=utf-8');
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
}

/** <head> contents shared by the panel and the login screen. */
function head_common(string $title, string $prefix = ''): void
{
    echo '<meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<meta name="theme-color" content="#0d0f12">';
    echo '<title>' . h($title) . ' · WolfTV</title>';
    echo '<link rel="icon" href="' . h($prefix) . 'favicon.ico" sizes="any">';
    echo '<link rel="icon" type="image/png" href="' . asset('assets/img/icon-32.png', $prefix) . '">';
    echo '<link rel="apple-touch-icon" href="' . asset('assets/img/icon-180.png', $prefix) . '">';
    echo '<link rel="stylesheet" href="' . asset('assets/panel.css', $prefix) . '">';
}

function page_head(string $title): void
{
    send_page_headers();
    $cur = basename($_SERVER['SCRIPT_NAME'] ?? '');
    echo '<!DOCTYPE html><html lang="en"><head>';
    head_common($title);
    if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
        echo '<meta name="csrf" content="' . h(csrf_token()) . '">';
        echo '<meta name="cam" content="' . cam_id() . '">';
    }
    echo '<script src="' . asset('assets/panel.js') . '"></script>';
    // long pages of independent cards flow into two columns on a wide screen
    $flow = in_array($cur, ['maintenance.php', 'settings.php', 'chat.php', 'rotation.php', 'director.php'], true);
    echo '</head><body class="p-' . h(basename($cur, '.php')) . ($flow ? ' flow' : '') . '">';

    if (PHP_SAPI !== 'cli' && current_user()) {
        $u = current_user();
        echo '<header class="topbar"><div class="brand"><a href="index.php" title="WolfTV">'
           . '<img src="' . asset('assets/img/badge.png') . '" alt="WolfTV" width="152" height="38"></a>';
        echo '<div class="brand-text"><span class="brand-sub">broadcast control</span></div></div>';
        $curLabel = 'Menu';
        $links = '';
        foreach (nav_items() as $label => [$file, $role]) {
            if (!role_at_least($role)) {
                continue;
            }
            if ($cur === $file) {
                $curLabel = $label;
            }
            $active = $cur === $file ? ' class="active" aria-current="page"' : '';
            $links .= '<a href="' . h($file) . '"' . $active . '>' . h($label) . '</a>';
        }
        // phone: one button shows the current page and opens all pages as a grid
        echo '<button type="button" class="navtoggle" aria-expanded="false" aria-controls="mainnav">'
           . '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true">'
           . '<path d="M4 7h16M4 12h16M4 17h16"/></svg><span>' . h($curLabel) . '</span></button>';
        echo '<nav class="mainnav" id="mainnav">' . $links . '</nav>';
        if (cam_multi()) {
            // camera switcher: every page shows and drives the chosen camera
            echo '<form class="camform" method="get" action="' . h($cur) . '"><label class="camlabel" for="camsel">cam</label>'
               . '<select id="camsel" name="cam" onchange="this.form.submit()" title="Camera">';
            foreach (cam_list() as $c) {
                echo '<option value="' . (int) $c['id'] . '"' . ($c['id'] === cam_id() ? ' selected' : '') . '>'
                   . h($c['name']) . ($c['enabled'] ? '' : ' (off)') . '</option>';
            }
            echo '</select><noscript><button>go</button></noscript></form>';
        }
        echo '<div class="userbox">';
        echo '<span class="uname">' . h($u['username'])
           . '</span><span class="urole">' . h($u['role']) . '</span>';
        echo '<form class="logoutform" method="post" action="index.php">' . csrf_field()
           . '<input type="hidden" name="do" value="logout">'
           . '<button class="logout" type="submit" title="Sign out" aria-label="Sign out">'
           . '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round">'
           . '<path d="M12 3v9"/><path d="M6.3 7.2a8 8 0 1 0 11.4 0"/></svg></button></form></div>';
        echo '</header>';
    }
    echo '<main class="wrap">';

    if (PHP_SAPI !== 'cli' && current_user()) {
        if (role_at_least('admin') && is_dir(WOLFTV_ROOT . '/install')) {
            echo '<div class="flash warn">The <code>install/</code> folder is still on the server. '
               . 'Delete it — the panel is fully set up.</div>';
        }
        if (role_at_least('admin') && ($upd = update_available()) && basename($_SERVER['SCRIPT_NAME'] ?? '') !== 'maintenance.php') {
            echo '<div class="flash warn">Panel update <b>' . h((string) $upd['latest']) . '</b> is available (running '
               . h(WOLFTV_PANEL_VERSION) . ') — <a href="maintenance.php#panel">install it under System</a>.</div>';
        }
        foreach (flash_take() as $f) {
            $type = in_array($f['type'], ['ok', 'warn', 'error'], true) ? $f['type'] : 'warn';
            echo '<div class="flash ' . $type . '">' . h($f['msg']) . '</div>';
        }
    }
}

function page_foot(): void
{
    echo '</main>';
    echo '<footer class="foot"><span>WolfTV Panel ' . h(WOLFTV_PANEL_VERSION) . '</span>'
       . '<span class="dim">automated ET spectator broadcast</span>'
       . '<a class="powered" href="https://wolffiles.eu" target="_blank" rel="noopener">'
       . '<img src="' . asset('assets/img/powered.png') . '" alt="Powered by Wolffiles.eu" width="176" height="22"></a></footer>';
    echo '</body></html>';
}

function render_login(?string $error): void
{
    send_page_headers();
    echo '<!DOCTYPE html><html lang="en"><head>';
    head_common('Sign in');
    echo '</head><body class="loginbody">';
    echo '<div class="loginwrap">';
    echo '<img class="loginlogo" src="' . asset('assets/img/logo.png') . '" alt="WolfTV — Powered by Wolffiles.eu" width="340" height="170">';
    echo '<div class="loginsub">broadcast control</div>';
    echo '<form class="loginform" method="post">';
    if ($error) {
        echo '<p class="formerr">' . h($error) . '</p>';
    }
    echo csrf_field();
    echo '<input type="hidden" name="do" value="login">';
    echo '<label>Username<input name="username" autofocus autocomplete="username" required></label>';
    echo '<label>Password<input type="password" name="password" autocomplete="current-password" required></label>';
    echo '<button type="submit">Sign in</button>';
    echo '</form>';
    if (chat_web_settings()['page']) {
        echo '<a class="watchlink" href="watch.php">▶ Watch the stream</a>';
    }
    echo '</div></body></html>';
}
