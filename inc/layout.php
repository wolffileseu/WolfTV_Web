<?php
/** WolfTV Panel — layout, navigation, login screen. */
declare(strict_types=1);

/** Cache-buster: file mtime, so browsers refetch when the file changes. */
function asset_ver(string $rel): string
{
    $f = WOLFTV_ROOT . '/' . ltrim($rel, '/');
    return is_file($f) ? (string) filemtime($f) : '1';
}

function nav_items(): array
{
    // label => [file, min-role]
    return [
        'Control'   => ['index.php',    'viewer'],
        'Live Feed' => ['feed.php',     'viewer'],
        'Preview'   => ['preview.php',  'viewer'],
        'Players'   => ['players.php',  'operator'],
        'Replay'    => ['replay.php',   'operator'],
        'Director'  => ['director.php', 'operator'],
        'Rotation'  => ['rotation.php', 'operator'],
        'Overlay'   => ['overlay-settings.php', 'operator'],
        'Events'    => ['events.php',   'operator'],
        'Log'       => ['log.php',      'viewer'],
        'Settings'  => ['settings.php', 'admin'],
    ];
}

function page_head(string $title): void
{
    $cur = basename($_SERVER['SCRIPT_NAME'] ?? '');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<title>' . h($title) . ' · WolfTV</title>';
    echo '<link rel="stylesheet" href="assets/panel.css?v=' . asset_ver('assets/panel.css') . '">';
    echo '</head><body>';

    if (PHP_SAPI !== 'cli' && current_user()) {
        $u = current_user();
        echo '<header class="topbar"><div class="brand">';
        echo '<span class="brand-mark">WOLF<span class="brand-tv">TV</span></span>';
        echo '<span class="brand-sub">broadcast control</span></div>';
        echo '<nav class="mainnav">';
        foreach (nav_items() as $label => [$file, $role]) {
            if (!role_at_least($role)) {
                continue;
            }
            $active = $cur === $file ? ' class="active"' : '';
            echo '<a href="' . h($file) . '"' . $active . '>' . h($label) . '</a>';
        }
        echo '</nav>';
        echo '<div class="userbox"><span class="uname">' . h($u['username'])
           . '</span><span class="urole">' . h($u['role']) . '</span>';
        echo '<a class="logout" href="index.php?do=logout" title="Sign out">⏻</a></div>';
        echo '</header>';
    }
    echo '<main class="wrap">';
}

function page_foot(): void
{
    echo '</main>';
    echo '<footer class="foot"><span>WolfTV Panel</span>'
       . '<span class="dim">automated ET spectator broadcast</span></footer>';
    echo '</body></html>';
}

function render_login(?string $error): void
{
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<title>Sign in · WolfTV</title><link rel="stylesheet" href="assets/panel.css?v=' . asset_ver('assets/panel.css') . '"></head><body class="loginbody">';
    echo '<div class="loginwrap">';
    echo '<div class="loginmark">WOLF<span class="brand-tv">TV</span></div>';
    echo '<div class="loginsub">broadcast control</div>';
    echo '<form class="loginform" method="post">';
    if ($error) {
        echo '<p class="formerr">' . h($error) . '</p>';
    }
    echo '<input type="hidden" name="do" value="login">';
    echo '<label>Username<input name="username" autofocus autocomplete="username"></label>';
    echo '<label>Password<input type="password" name="password" autocomplete="current-password"></label>';
    echo '<button type="submit">Sign in</button>';
    echo '</form></div></body></html>';
}
