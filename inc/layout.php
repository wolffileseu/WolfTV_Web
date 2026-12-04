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

/** Menu: group => [label => [file, min-role, icon]]. */
function nav_groups(): array
{
    return [
        'Live' => [
            'Control'  => ['index.php',    'viewer',   'control'],
            'Preview'  => ['preview.php',  'viewer',   'preview'],
            'Feed'     => ['feed.php',     'viewer',   'feed'],
            'Players'  => ['players.php',  'viewer',   'players'],
            'Chat'     => ['chat.php',     'operator', 'chat'],
        ],
        'Show' => [
            'Director' => ['director.php', 'operator', 'director'],
            'Angles'   => ['angles.php',   'operator', 'angles'],
            'Replay'   => ['replay.php',   'operator', 'replay'],
            'Rotation' => ['rotation.php', 'operator', 'rotation'],
            'Events'   => ['events.php',   'operator', 'events'],
            'Overlay'  => ['overlay-settings.php', 'operator', 'overlay'],
        ],
        'Insights' => [
            'Stats'    => ['stats.php',    'viewer',   'stats'],
            'Log'      => ['log.php',      'viewer',   'log'],
        ],
        'Admin' => [
            'System'   => ['maintenance.php', 'admin', 'system'],
            'Backup'   => ['backup.php',   'admin',    'backup'],
            'Settings' => ['settings.php', 'admin',    'settings'],
        ],
    ];
}

/** Flat menu: label => [file, min-role] (older callers). */
function nav_items(): array
{
    $out = [];
    foreach (nav_groups() as $items) {
        foreach ($items as $label => [$file, $role]) {
            $out[$label] = [$file, $role];
        }
    }
    return $out;
}

/** Inline line icon (24x24, stroke = currentColor). */
function icon(string $name, int $size = 18): string
{
    static $p = [
        'control'  => '<circle cx="12" cy="12" r="2.5"/><path d="M7.8 7.8a6 6 0 0 0 0 8.4M16.2 7.8a6 6 0 0 1 0 8.4M5 5a10 10 0 0 0 0 14M19 5a10 10 0 0 1 0 14"/>',
        'preview'  => '<rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/><path d="M10 8.5v4l3.5-2z"/>',
        'feed'     => '<path d="M3 12h4l3-7 4 14 3-7h4"/>',
        'players'  => '<circle cx="9" cy="8" r="3.2"/><path d="M3 20c0-3.3 2.7-6 6-6s6 2.7 6 6"/><path d="M16 4.5a3 3 0 0 1 0 6M18 14c2 .7 3 3 3 6"/>',
        'chat'     => '<path d="M4 5h16v10H9l-5 4z"/><path d="M8 9h8M8 12h5"/>',
        'director' => '<rect x="3" y="7" width="13" height="10" rx="2"/><path d="M16 11l5-3v8l-5-3"/>',
        'angles'   => '<rect x="2.5" y="4" width="8.5" height="7" rx="1.5"/><rect x="13" y="4" width="8.5" height="7" rx="1.5"/><rect x="2.5" y="13" width="8.5" height="7" rx="1.5"/><rect x="13" y="13" width="8.5" height="7" rx="1.5"/>',
        'replay'   => '<path d="M4 4v5h5"/><path d="M4.6 15a8 8 0 1 0 1.8-8.3L4 9"/><path d="M11 9v4l3 2"/>',
        'rotation' => '<path d="M17 3l3 3-3 3"/><path d="M4 11V9a3 3 0 0 1 3-3h13"/><path d="M7 21l-3-3 3-3"/><path d="M20 13v2a3 3 0 0 1-3 3H4"/>',
        'events'   => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/><path d="M8 14h3v3H8z"/>',
        'overlay'  => '<path d="M12 3l9 5-9 5-9-5z"/><path d="M3 13l9 5 9-5"/>',
        'stats'    => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
        'log'      => '<path d="M6 3h9l4 4v14H6z"/><path d="M15 3v4h4M9 12h7M9 16h7M9 8h3"/>',
        'system'   => '<rect x="4" y="4" width="16" height="16" rx="2"/><rect x="9" y="9" width="6" height="6"/><path d="M9 1v3M15 1v3M9 20v3M15 20v3M1 9h3M1 15h3M20 9h3M20 15h3"/>',
        'backup'   => '<ellipse cx="12" cy="6" rx="8" ry="3"/><path d="M4 6v6c0 1.7 3.6 3 8 3s8-1.3 8-3V6"/><path d="M4 12v6c0 1.7 3.6 3 8 3s8-1.3 8-3v-6"/>',
        'settings' => '<path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12M20 18h0"/><circle cx="16" cy="6" r="2"/><circle cx="10" cy="12" r="2"/><circle cx="18" cy="18" r="2"/>',
        'menu'     => '<path d="M4 7h16M4 12h16M4 17h16"/>',
        'close'    => '<path d="M6 6l12 12M18 6L6 18"/>',
        'power'    => '<path d="M12 3v9"/><path d="M6.3 7.2a8 8 0 1 0 11.4 0"/>',
        'watch'    => '<path d="M14 4h6v6M20 4l-9 9"/><path d="M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"/>',
        'cam'      => '<path d="M4 8h3l2-3h6l2 3h3v11H4z"/><circle cx="12" cy="13" r="3.5"/>',
        'collapse' => '<path d="M15 6l-6 6 6 6"/>',
    ];
    return '<svg class="ico" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . ($p[$name] ?? '') . '</svg>';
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
    echo '<script>try{if(localStorage.getItem("wtv.side")==="mini")document.documentElement.classList.add("sidemini")}catch(e){}</script>';
    echo '</head><body class="p-' . h(basename($cur, '.php')) . ($flow ? ' flow' : '') . '">';

    if (PHP_SAPI !== 'cli' && current_user()) {
        $u = current_user();
        $curLabel = $title;
        $curGroup = '';
        $curIcon = 'control';
        $nav = '';
        foreach (nav_groups() as $group => $items) {
            $links = '';
            foreach ($items as $label => [$file, $role, $ico]) {
                if (!role_at_least($role)) {
                    continue;
                }
                $on = $cur === $file;
                if ($on) {
                    [$curLabel, $curGroup, $curIcon] = [$label, $group, $ico];
                }
                $links .= '<a href="' . h($file) . '"' . ($on ? ' class="active" aria-current="page"' : '')
                        . ' title="' . h($label) . '">' . icon($ico) . '<span>' . h($label) . '</span></a>';
            }
            if ($links !== '') {
                $nav .= '<div class="navgroup"><div class="navlabel">' . h($group) . '</div>' . $links . '</div>';
            }
        }
        echo '<div class="shell">';
        echo '<aside class="side" id="side" aria-label="Menu"><div class="sideinner">';
        echo '<div class="sidehead"><a class="sidelogo" href="index.php" title="WolfTV">'
           . '<img class="logo-full" src="' . asset('assets/img/badge.png') . '" alt="WolfTV" width="152" height="38">'
           . '<img class="logo-mini" src="' . asset('assets/img/icon-180.png') . '" alt="" width="34" height="34"></a>'
           . '<button type="button" class="iconbtn sideclose" aria-label="Close menu">' . icon('close') . '</button></div>';
        if (cam_multi()) {
            // cameras: every page shows and drives the chosen one; dots = live state (action.php?ajax=cams)
            echo '<div class="camlist-side" role="list" aria-label="Cameras"><div class="navlabel">Cameras</div>';
            foreach (cam_list() as $c) {
                $on = $c['id'] === cam_id();
                echo '<a role="listitem" class="camitem' . ($on ? ' active' : '') . ($c['enabled'] ? '' : ' off') . '" href="?cam=' . (int) $c['id'] . '" data-cam="' . (int) $c['id'] . '">'
                   . '<span class="camdot" data-camdot="' . (int) $c['id'] . '"></span><span class="camname">' . h($c['name']) . '</span>'
                   . '<span class="camno">' . (int) $c['id'] . '</span></a>';
            }
            echo '</div>';
        }
        echo '<nav class="sidenav" id="mainnav">' . $nav . '</nav>';
        echo '<div class="sidefoot">'
           . '<div class="who"><span class="avatar">' . h(mb_strtoupper(mb_substr($u['username'], 0, 1))) . '</span>'
           . '<span class="whotext"><span class="uname">' . h($u['username']) . '</span><span class="urole">' . h($u['role']) . '</span></span>'
           . '<form class="logoutform" method="post" action="index.php">' . csrf_field()
           . '<input type="hidden" name="do" value="logout">'
           . '<button class="iconbtn logout" type="submit" title="Sign out" aria-label="Sign out">' . icon('power', 17) . '</button></form></div>'
           . '<button type="button" class="collapse" title="Collapse menu" aria-label="Collapse menu">' . icon('collapse', 16) . '<span>Collapse</span></button>'
           . '</div>';
        echo '</div></aside><div class="scrim" aria-hidden="true"></div>';

        echo '<div class="maincol"><header class="pagebar">';
        echo '<button type="button" class="iconbtn navtoggle" aria-expanded="false" aria-controls="side" aria-label="Menu">' . icon('menu', 20) . '</button>';
        echo '<div class="pagetitle"><span class="pageicon">' . icon($curIcon, 20) . '</span><div>'
           . ($curGroup !== '' ? '<div class="crumb">' . h($curGroup) . (cam_multi() ? ' · <b>' . h(cam()['name']) . '</b>' : '') . '</div>' : '')
           . '<h1>' . h($curLabel) . '</h1></div></div>';
        echo '<div class="pagebar-right">';
        echo '<span class="airpill" id="airpill" hidden><span class="dot off"></span><span class="airtext">…</span></span>';
        if (chat_web_settings()['page']) {
            echo '<a class="iconbtn watchbtn" href="watch.php' . cam_param() . '" target="_blank" rel="noopener" title="Public watch page">' . icon('watch', 17) . '<span>Watch</span></a>';
        }
        echo '</div></header>';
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
    // the page is rendering: the CSRF token exists and the messages are taken,
    // so the session can be written now -- agent calls further down the page
    // must not hold its lock (other tabs, status dots)
    session_release();
}

function page_foot(): void
{
    echo '</main>';
    $shell = PHP_SAPI !== 'cli' && current_user();
    echo '<footer class="foot"><span>WolfTV Panel ' . h(WOLFTV_PANEL_VERSION) . '</span>'
       . '<span class="dim">automated ET spectator broadcast</span>'
       . '<a class="powered" href="https://wolffiles.eu" target="_blank" rel="noopener">'
       . '<img src="' . asset('assets/img/powered.png') . '" alt="Powered by Wolffiles.eu" width="176" height="22"></a></footer>';
    if ($shell) {
        echo '</div></div>';   // .maincol, .shell
    }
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
