# WolfTV Panel

Web control panel for **WolfTV** — an automated 24/7 spectator broadcast
for *Wolfenstein: Enemy Territory*. The panel drives the [WolfTV
agent](https://github.com/wolffileseu/wolftv-agent), which in turn controls
a patched ET client and OBS to produce the stream.

This is the operator's cockpit: see broadcast status, switch servers,
follow players, schedule events, and watch the live kill/objective feed.

![panel](docs/screenshot.png)

## What it does

- **Control** — live broadcast status (ET / OBS / pipeline / audio), manual
  server switching, a client console, and the rotation server pool.
- **Live feed** — real-time kills, objectives, dynamite and multikill
  highlights reported by the client, plus recorded demo segments.
- **Players** — live roster with one-click camera follow.
- **Events** — schedule servers the broadcast joins around a time window.
- **Log** — the agent's log, streamed.
- **Users & roles** — admin / operator / viewer, database-backed.
- **Automation** — a one-minute cron rotates servers, honours manual holds,
  and joins scheduled events automatically.

## Requirements

- PHP 8.1+ with `pdo_mysql` and `curl`
- MySQL or MariaDB
- A running [WolfTV agent](https://github.com/wolffileseu/wolftv-agent)
  reachable from the panel host

## Install

1. Copy the files to a web-served directory (e.g. a vhost docroot).
2. Make sure the directory is writable by the web server (so the installer
   can write `config.php`), or create `config.php` from
   `config.example.php` by hand.
3. Open the site in a browser — you'll be sent to `install/`.
4. Fill in the database, agent URL + token, and your admin account.
5. **Delete the `install/` folder** when the installer says so.
6. Add the automation cron:

   ```
   * * * * * php /path/to/wolftv-panel/tick.php
   ```

That's it — sign in with the admin account you just created.

## Security notes

- The agent token must match the one in the agent's config, and the
  agent's port should be firewalled to the panel host only.
- Serve the panel over HTTPS and set `security.secure_cookies => true`.
- The `data/` directory and `config.php` are protected by the bundled
  `.htaccess` on Apache; on nginx, deny access to them in your site config.

## Roles

| Role      | Can do                                                        |
|-----------|--------------------------------------------------------------|
| viewer    | read-only: control view, live feed, log                      |
| operator  | + switch servers, follow players, manage events, console     |
| admin     | + manage users and see settings                              |

## License

MIT — see [LICENSE](LICENSE).

WolfTV Panel is part of the WolfTV project by [wahke](https://wahke.lu) /
[Wolffiles.eu](https://wolffiles.eu). It talks to the agent and a patched
ET:Legacy client, which live in separate repositories.
