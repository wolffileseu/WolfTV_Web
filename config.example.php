<?php
/**
 * WolfTV Panel — Configuration
 *
 * Copy this file to `config.php` and fill in your values.
 * `config.php` is gitignored and must never be committed.
 *
 * The web installer (install/) writes this file for you on first run,
 * so you normally don't edit it by hand.
 */

return [
    // ---- Database (MySQL / MariaDB) --------------------------------------
    'db' => [
        'host'    => '127.0.0.1',
        'port'    => 3306,
        'name'    => 'wolftv_panel',
        'user'    => 'wolftv',
        'pass'    => 'CHANGE_ME',
        'charset' => 'utf8mb4',
    ],

    // ---- WolfTV Agent (the Go process on the streaming machine) ----------
    // The panel talks to the agent over HTTP. Lock the agent's port to the
    // panel host with a firewall and use a long random token.
    'agent' => [
        'url'   => 'http://127.0.0.1:8788',
        'token' => 'CHANGE_ME_LONG_RANDOM_TOKEN',
    ],

    // ---- Server source (where the rotation server pool comes from) -------
    // Any JSON endpoint that returns a list of ET servers. The default is
    // the Wolffiles tracker; point it at your own if you have one.
    // Expected fields per server: ip, port, is_online, needs_password,
    // current_players, current_map, mod_name, hostname_html (optional), id.
    'servers' => [
        'endpoint' => 'https://wolffiles.eu/api/v1/tracker/servers?limit=100&game=etl',
        // Overlay browser-source URL; {id} is replaced by the server id.
        'overlay_template' => 'https://events.wolffiles.eu/overlay.html?server={id}&poll=10',
    ],

    // ---- Rotation / automation ------------------------------------------
    'automation' => [
        'rotation_hours'      => 12,   // rotate to a new server every N hours
        'manual_hold_minutes' => 120,  // manual/twitch switch holds this long
        'event_pre_minutes'   => 15,   // join event server N min before start
        'event_post_minutes'  => 15,   // return to rotation N min after end
        'history_size'        => 5,    // don't repeat the last N servers
        'min_players'         => 1,    // pool: server needs at least N players
    ],

    // ---- Security / session ---------------------------------------------
    'security' => [
        // Used to sign the session cookie name; any random string.
        'app_key' => 'CHANGE_ME_RANDOM_APP_KEY',
        // Set true if the panel is served over HTTPS (recommended).
        'secure_cookies' => false,
    ],
];
