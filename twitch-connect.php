<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();
require_role('admin');

/*
 * "Connect with Twitch": sends the browser to Twitch's authorize page (URL
 * from the agent, which knows the client ID) and receives the redirect back.
 * The code goes straight to the agent, which exchanges it with its client
 * secret, checks the scopes and applies the token live. This page's URL must
 * be listed as an OAuth Redirect URL in the Twitch app (System page shows it).
 */

/** Absolute URL of this page, as Twitch must see it. */
function twitch_redirect_url(): string
{
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return (is_https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir . '/twitch-connect.php';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['do'] ?? '') === 'app') {
        $r = agent('POST', '/twitch/auth/app', [
            'client_id'     => trim((string) ($_POST['client_id'] ?? '')),
            'client_secret' => trim((string) ($_POST['client_secret'] ?? '')),
        ], 10);
        if ($err = agent_error($r)) {
            flash('error', 'Twitch app not saved: ' . ((int) ($r['_code'] ?? 0) === 404 ? 'agent too old (needs 1.3.2+)' : $err));
        } else {
            flash('ok', 'Twitch client ID and secret saved in the agent — now click Connect with Twitch.');
            activity('twitch app credentials changed by ' . actor());
        }
        redirect('maintenance.php#twitch-card');
    }
    if (($_POST['do'] ?? '') === 'start') {
        $r = agent('GET', '/twitch/auth/url?redirect_uri=' . rawurlencode(twitch_redirect_url()), null, 10);
        if ($err = agent_error($r)) {
            flash('error', 'Cannot start the Twitch login: ' . ((int) ($r['_code'] ?? 0) === 404 ? 'agent too old (needs 1.3.2+)' : $err));
            redirect('maintenance.php#twitch-card');
        }
        $url = (string) ($r['url'] ?? '');
        if (!str_starts_with($url, 'https://id.twitch.tv/')) {
            flash('error', 'The agent returned no Twitch login URL.');
            redirect('maintenance.php#twitch-card');
        }
        header('Location: ' . $url);
        exit;
    }
    redirect('maintenance.php#twitch-card');
}

// ---- back from Twitch ----
if (isset($_GET['error'])) {
    $why = (string) ($_GET['error_description'] ?? $_GET['error']);
    flash('warn', 'Twitch login cancelled: ' . mb_substr($why, 0, 200));
    redirect('maintenance.php#twitch-card');
}
if (isset($_GET['code'])) {
    $r = agent('POST', '/twitch/auth', [
        'code'         => (string) $_GET['code'],
        'state'        => (string) ($_GET['state'] ?? ''),
        'redirect_uri' => twitch_redirect_url(),
    ], 30);
    if ($err = agent_error($r)) {
        flash('error', 'Twitch not connected: ' . $err);
    } else {
        $scopes = implode(' ', (array) ($r['scopes'] ?? []));
        $chat = str_contains($scopes, 'chat:edit') ? ' — chat posting enabled' : '';
        flash('ok', 'Twitch connected as ' . ($r['login'] ?? '?') . $chat . '. Applied right away, no restart needed.');
        activity('twitch connected as ' . ($r['login'] ?? '?') . ' by ' . actor());
    }
}
redirect('maintenance.php#twitch-card');
