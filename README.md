<p align="center">
  <img src="assets/img/logo.png" alt="WolfTV — Powered by Wolffiles.eu" width="420">
</p>

# WolfTV Panel

Web control panel for **WolfTV** — an automated 24/7 spectator broadcast
for *Wolfenstein: Enemy Territory*. The panel drives the
[WolfTV agent](https://github.com/wolffileseu/WolfTV_Agent), which in turn
controls the patched ET:Legacy client
([WolfTV client](https://github.com/wolffileseu/WolfTV_Client)) and OBS to
produce the stream.

This is the operator's cockpit: see broadcast status, switch servers,
follow players, schedule events, cut replays and keep the agent up to date.

<p align="center">
  <a href="https://wolffileseu.github.io/WolfTV/assets/shots/control.webp"><img src="https://wolffileseu.github.io/WolfTV/assets/shots/control.webp" alt="Control page" width="49%"></a>
  <a href="https://wolffileseu.github.io/WolfTV/assets/shots/angles.webp"><img src="https://wolffileseu.github.io/WolfTV/assets/shots/angles.webp" alt="Camera angles: multiview" width="49%"></a>
  <a href="https://wolffileseu.github.io/WolfTV/assets/shots/chat.webp"><img src="https://wolffileseu.github.io/WolfTV/assets/shots/chat.webp" alt="Chat bridge" width="49%"></a>
  <a href="https://wolffileseu.github.io/WolfTV/assets/shots/stats.webp"><img src="https://wolffileseu.github.io/WolfTV/assets/shots/stats.webp" alt="Statistics" width="49%"></a>
  <a href="https://wolffileseu.github.io/WolfTV/assets/shots/backup.webp"><img src="https://wolffileseu.github.io/WolfTV/assets/shots/backup.webp" alt="Backup and restore" width="49%"></a>
  <a href="https://wolffileseu.github.io/WolfTV/assets/shots/cameras.webp"><img src="https://wolffileseu.github.io/WolfTV/assets/shots/cameras.webp" alt="Several cameras" width="49%"></a>
</p>
<p align="center"><sub>More pictures (stream, phone, every page) in the
<a href="https://wolffileseu.github.io/WolfTV/#tour">installation guide</a>.</sub></p>

## What it does

| Page | Role | What |
|---|---|---|
| **Control** | viewer | on-air state, ET / OBS / pipeline / watchdog / audio, CPU/GPU monitor, agent + client version, update and crash notices, manual switch, client console, server pool, recent activity |
| **Feed** | viewer | kills, objectives, dynamite, multikill highlights and demo segments as the client reports them |
| **Preview** | viewer | still of what is on air (OBS scene, or without OBS the agent's own picture with overlay; no stream delay), a live sound meter (dB, silence) + the embedded Twitch player |
| **Players** | viewer | live roster; operators can point the camera at a player |
| **Chat** | operator | merged chat of the game, the watch page and Twitch; say into the game; bridge + Twitch `!say` settings (admin); web message log with bans |
| **Watch** (`watch.php`) | public | the Twitch stream next to the merged chat; visitors pick a name and write into the game; during a viewer vote the choices with live counts — one click votes |
| **Replay** | operator | switch scenes (live / replay / standby), air a highlight from a recorded demo |
| **Director** | operator | auto-replay on/off, candidates, live tuning (fields come from the agent) |
| **Angles** | operator | camera angles of one broadcast: every angle small (multiview), *On air* (hard cut), picture in picture, point an angle at a player; settings (how many cameras — admin, director cuts, picture in picture corner/size) — see [Camera angles](#camera-angles) |
| **Rotation** | operator | optional whitelist the automatic rotation picks from; **viewer vote** (on/off, how long, how many choices, *Vote now*, the open vote and the last results): before a rotation the viewers choose the next server with `!vote 2` in the Twitch chat or on the watch page; chat into the game on/off per server; **server passwords** for password-protected game and TV servers |
| **Overlay** | operator | OBS browser source (`overlay.php`): server, map, players, `/connect`, online stats, WolfTV badge, and a bar at the top centre with the player on air and his team's flag (the game's own Axis/Allies flag, read by the agent from its `etmain/pak0.pk3`, cached in `data/cache`; hidden in free cam and replays; agent v1.13.0+) — position, colours and visibility set here |
| **Events** | operator | schedule servers the broadcast joins around a time window |
| **Stats** | viewer | 24 h / 7 / 30 / 90 days: air time, uptime, Twitch live time, average / peak viewers, hours watched, viewers per hour/day; servers and maps by air time (with their average viewers), players on camera, top fraggers, highlight makers, best moments, viewer votes; **Twitch clips** made automatically of big moments (settings for operators, links to watch / edit) |
| **Log** | viewer | the agent's log, streamed and colour-coded |
| **System** | admin | panel version and one-click panel update; **Stream target** (Twitch / YouTube / Kick / any RTMP(S) server + stream key; the key stays on the agent and is never shown again; without OBS the stream switches over live, with OBS it is written into OBS); **Stream quality** (resolution 480p–2160p, fps, bitrate, encoder auto/x264/NVENC/VA-API/QuickSync/AMF, GPU rendering, detected hardware, and without OBS the built-in text overlay / logo and what is on air — applied live by the agent); **Connect with Twitch** (client ID/secret + one-click login, applied live by the agent); agent version, check / install self-update, reload config, restart agent (ET keeps running), Discord alert test, Twitch link state, loop liveness, pipe hangs, last crash |
| **Backup** | admin | backup / restore of the panel database and the agent's settings in one zip; nightly backups (keep the last N); download, upload, restore — see [Backup and restore](#backup-and-restore) |
| **Settings** | admin | users and roles, cameras, panel-editable configuration (stored in the DB, overrides `config.php`) |

**Menu and layout** — the menu is a sidebar grouped by task: *Live*
(Control, Preview, Feed, Players, Chat), *Show* (Director, Angles, Replay,
Rotation, Events, Overlay), *Insights* (Stats, Log), *Admin* (System, Backup,
Settings); with several cameras they are listed on top with a live dot each
(red = on air, green = ET running, ring = agent offline). The page bar shows
the page, its group and camera, an on-air badge of the current camera
(refreshed every 15 s) and a link to the public watch page. *Collapse* turns
the sidebar into an icon rail (remembered in the browser); screens of
721-1100 px get the rail by default. Wide screens (1740 px+) lay the long
pages (System, Settings, Chat, Rotation, Director) out in two columns. On a
phone the menu slides in from the left (☰), label/value tables stack, data
tables scroll sideways, inputs are 16 px (no zoom-in on iOS) and buttons are
touch-sized. The watch page keeps the player at the top and lets the chat
fill the rest of the screen.

**Several cameras** — one panel can drive several agents (*Settings →
Cameras*): another PC, another Docker container, another channel. Camera 1
is the agent of *Agent URL / token* and *Twitch channel*; add more with
their URL, token and (optional) Twitch channel. With more than one camera they are
listed on top of the menu: every page shows and drives the chosen camera (remembered per browser session; each open tab keeps the camera it
shows). Each camera has its own state, rotation pool, events, viewer vote,
overlay layout, chat page settings, statistics and Twitch channel; users,
configuration, chat bans, backups and updates are shared. Log lines of
camera 2+ start with `[name]`. Public pages take `?cam=N`:
`watch.php?cam=2`, `overlay.php?token=…&cam=2` (the Overlay page shows the
URL of the current camera). The one cron line runs every camera: camera 1
inline, the others as `php tick.php --cam=N` in parallel, each with its own
lock. Deleting a camera removes its events, statistics and settings, not the
agent. Schema v5 adds the `cameras` table and a `camera` column to events,
statistics, votes and web chat.

<a id="camera-angles"></a>**Camera angles** — one broadcast, several cameras
on the same server (agent 1.11+). *Several cameras* above are separate
broadcasts; angles are extra ET spectators the agent of *one* camera starts
next to its live ET, each following another player. On **Show → Angles**:
the number of cameras (1 = off, up to 4; admin), *Director cuts* (the
director cuts to the angle already on the player it picks, or sends a free
angle there and cuts when it arrived; the angles off air wait on the next
hottest players), *Picture in picture* (a second angle small in a corner,
20–45 % wide; *director shows a second hot player small* does it by itself).
The multiview shows a still of every angle (refreshed one after the other),
its state and player; *On air* cuts (the director keeps its hands off for
`dir_min_sec`), *PiP* shows one small, the select points an angle at a
player. With OBS each angle needs its own scene (`Live 2`, `Live 3`, `Live 4`
with a window capture of `WolfTV-A2` …); picture in picture needs the agent's
own stream on Linux. Each angle takes a player slot on the server and about
as much CPU/GPU as the live ET. The settings live on the agent
(`angles.json`), so they are part of the agent backup.

**Automation** — `tick.php` runs every minute from cron. Priority: active
event → manual hold → rotation every N hours (skipping the last N servers).
Only one tick runs at a time (a switch can take minutes). With the viewer
vote on, the tick starts a vote N minutes before a rotation is due and
switches to the winner (if it is still in the pool). Every tick also records
one statistics sample (on air, Twitch live + viewers, server, map, players,
followed player) plus the agent's new kills and highlights — tables
`stats_samples`, `stats_kills`, `stats_highlights`, `votes` (schema v4, kept
180 days, kills and votes 365).

**Chat bridge** — needs agent 1.3+ and WolfTV client 1.4+. The client
forwards the game chat to the agent, which keeps the merged chat (game,
panel, Twitch) and says messages into the game as the camera:
`[Web] name: text` from the public **watch page**, `[Twitch] name: text`
from `!say` in the Twitch chat; optionally the game chat is posted into
Twitch (`🎮 name: text`; server messages such as spree records as
`📢 [Server] text`, which can be switched off separately). On the **Chat** page admins switch it on and set who may use `!say`
on Twitch (nobody / moderators / VIPs / subscribers / everyone), cooldowns,
the pace into the game and blocked words (those live in the agent's
`chat.json`); the panel adds the public page, a per-visitor cooldown (IPv6
per /64), at most 20 web messages per minute and camera from all visitors
together, name
rules (2–20 characters, reserved names), a signed form token and honeypot,
and bans by name or sender. Senders are logged for 30 days as an anonymous
id (a keyed hash of the IP), never the IP itself. The agent sanitises every
message (`;` and `"` can never reach the client's console) and paces them so
the game server's flood protection is not triggered. Team chat is never
shown on the public page.

**Chat per server** — the Rotation page has a *chat on / chat off* switch for
every listed server and for the server on air; servers never switched follow
the default on the Chat page (allowed, or blocked = only servers switched on).
On a server where it is off, the watch page shows *Chat into the game is
switched off on this server* (reading goes on), Twitch `!say` gets a short
reply in the Twitch chat (when the agent may post) and the agent refuses
anything said into the game (`423`). Needs agent 1.3.1+.

## Requirements

- PHP 8.1+ with `pdo_mysql`, `curl` and `mbstring`; `zip` for one-click panel updates (`gd` is not needed)
- MySQL or MariaDB
- A running [WolfTV agent](https://github.com/wolffileseu/WolfTV_Agent)
  (v1.2+ for the System page, v1.3+ for the chat bridge, v1.3.2+ for *Connect with Twitch*, v1.5+ for *Stream quality*, v1.7+ for overlay / logo without OBS, v1.8+ for *Stream target*, the preview and sound meter without OBS, v1.9+ for clips, viewer votes and viewer counts; an agent with `obs_enabled: false` shows *ET only — no OBS*) reachable from the panel host

## Install

1. Copy the files to a web-served directory (e.g. a vhost docroot) and make
   it writable for the web server, so the installer can write `config.php`.
2. Open the site in a browser — you'll be sent to `install/`, a single page
   with everything the panel needs:
   - **Requirements** — PHP version and extensions, writable directory, HTTPS.
   - **Database** — host, port, name, user, password, with *Test connection*.
     Tick *Create the database and user for me* and enter a MySQL admin
     account (e.g. `root`, used once, not stored) to have the installer create
     both and grant the rights — for the host MySQL actually sees the panel as
     (works for MySQL in Docker too).
   - **Agent** — URL and token (*Generate one*, then put the same value into
     the agent's `config.json`), with *Test agent*.
   - **Server source & overlay** — server list endpoint (*Test server list*),
     Wolffiles API, overlay template.
   - **Panel** — time zone, Twitch channel, HTTPS-only cookies, automation.
   - **Admin account**.
3. *Install* creates the schema and the admin and writes `config.php` (mode
   0640). If the directory isn't writable, the page shows the file to copy.
4. The final page gives the cron line, checks whether protected files are
   reachable from the web (with the nginx rules if they are), and deletes
   `install/` with one click:

   ```
   * * * * * php /path/to/wolftv-panel/tick.php
   ```

The installer refuses to run while `config.php` exists.

## Docker

`docker/Dockerfile` builds the panel (PHP 8.3 + Apache, `tick.php` every
minute in the same container). It is part of the **complete WolfTV package**
— panel, database and camera in one `docker-compose.yml`, see
[wolffileseu/WolfTV `docker/`](https://github.com/wolffileseu/WolfTV/tree/main/docker).
On the first start `install/docker-init.php` (CLI only) waits for the
database, installs the schema, creates the admin (random password printed in
the log unless `WOLFTV_ADMIN_PASSWORD` is set) and writes `config.php` from the
environment (`DB_*`, `AGENT_URL`, `AGENT_TOKEN(_FILE)`, `TZ`, `TWITCH_CHANNEL`).
The served copy has no `install/` folder; later panel updates come from
*System → Install panel* as usual.

## Password-protected servers

Game servers with a password and ETTV/ETLTV TV servers with a viewer
password work like any other server once their password is stored:

- **Rotation → Server passwords**: address + password → *Store* (or type it
  in the password field of *Control → Manual switch* or of a new event — it
  is stored for that address too). A stored password is never shown again;
  *Remove* forgets it.
- Every switch to that address sends it to the agent: manual switch, events,
  rotation and viewer vote alike. The automatic rotation also uses a locked
  server from the tracker once its password is stored (others it skips).
- The agent joins with it over the client's pipe, never on the ET command
  line (agent v1.12+). A wrong password leaves the camera *disconnected*
  (the server's "Invalid password" reaches only the game console); the
  watchdog keeps retrying — check the stored password.
- Allowed: printable ASCII up to 64 characters without `"`, `;` or `\`.
- The passwords are in the `settings` table, so the panel backup holds them
  (like the agent token).

## Agent slow or offline

Every page that waits for the agent holds a PHP worker. So that a slow or
unreachable agent cannot use them all up (the web server then answers 503):

- reads (GET) wait at most 8 s, the connection itself at most 4 s;
- after a call got no answer at all, reads of that camera fail at once with
  "Agent offline (... next try in N s)" for 15 s; actions (start, switch,
  stop) still try;
- at most 4 reads per camera wait at the same time, more get "Agent busy" at
  once;
- the session lock is released while a page waits (and as soon as a page has
  started to render), so its status dots and polls are not queued behind it;
  the multiview and preview pictures follow the same rules;
- the public watch page does not post chat or votes while the agent is known
  to be down, votes are limited to one per address every 3 s, and the web
  chat limit (20 per minute and camera) counts failed sends too;
- the server tracker (wolffiles.eu) is not asked again for 45 s after it
  failed, so a tracker outage does not slow every page and the overlay.

## Backup and restore

The **Backup** page (admin) makes one zip of everything you set up:

- `db/<table>.ndjson` — every row of every panel table (servers, events,
  users, settings, chat, statistics, votes);
- `agent/wolftv-agent-backup.tar.gz` — the agent's settings (`GET /backup`,
  agent v1.10+): `config.json`, stream target and quality, chat, Twitch link,
  clips, own logo / standby picture; `agent/cam-N.tar.gz` the same for every
  further camera;
- `manifest.json` — panel version, schema, time.

Backups are stored in `data/panel-backups/` (denied to the web; Docker
package: `./backups` next to `docker-compose.yml`). *Nightly backup* makes one
from 04:27 on and keeps the last N; backups made by hand or uploaded are never
deleted automatically. The zip holds secrets (password hashes, agent token,
Twitch tokens, stream key) — keep it safe.

**Restore** (stored or uploaded zip, type `RESTORE` to confirm):

- *panel database* — the current database is saved first as a
  `-pre-restore` backup, then the rows of every table in the backup replace
  the current ones in one transaction (tables the backup lacks stay; this
  database's schema version stays; a backup from a newer panel is refused).
  Afterwards the users and passwords of the backup apply.
- *agent's settings* — sent to each camera's agent (`POST /backup/restore`); it keeps
  its own token and listen address, saves the files it replaces and restarts
  (ET keeps running). *including config.json* only for the same kind of
  machine (Windows and Linux/Docker paths differ).

Moving to a new server: install the panel and agent there, upload the zip
(or copy it into the backup folder) and restore. From a shell:

```
sudo -u www-data php backup.php list
sudo -u www-data php backup.php create [--no-agent]
sudo -u www-data php backup.php restore <file.zip> [--no-db] [--no-agent] [--agent-config]
# Docker: docker compose exec -u www-data panel php backup.php ...
```

Uploads are limited by PHP's `upload_max_filesize` / `post_max_size` (the
Docker image allows 512 MB); bigger files: copy them into the folder.

## Update

The panel updates itself from its GitHub releases:

- **Notification** — the cron checks the latest release every 6 hours; admins
  then see a notice on every page. **System** shows the version, the release
  notes and *Check for panel update*.
- **Install** — *Install panel vX.Y.Z* on the System page, or from a shell
  (as the web server user, so files keep their owner):

  ```
  sudo -u www-data php /path/to/wolftv-panel/update.php            # check (exit 2 = update waiting)
  sudo -u www-data php /path/to/wolftv-panel/update.php --install  # install
  ```

  It downloads `wolftv-panel-vX.Y.Z.zip` and `SHA256SUMS`, verifies the
  checksum, checks that the zip is a panel of that version and that every PHP
  file parses, checks that all target files are writable, backs up every file
  it replaces to `data/backups/<old version>-<time>/` (newest 3 kept), then
  copies the new files over — rolling back from the backup if a copy fails.
  **`config.php`, `data/` and `install/` are never touched.** Database changes
  apply automatically on the next request (`schema_version` in `settings`).
  Files that a newer release no longer ships are left in place.
- **Private repository** — GitHub only answers with a token: set
  *GitHub token* under Settings (a fine-grained token with read access to the
  repository's contents). A public repository needs none. *Update repository*
  changes where releases come from (default `wolffileseu/WolfTV_Web`).

By hand: replace the files (or `git pull`), keep `config.php`.

## Configuration

`config.php` holds the database credentials and the defaults. Everything
except `db` and `security` can be overridden in **Settings** (stored in the
`settings` table as `cfg:<key>`; clearing a field falls back to the file).

| Key | Meaning |
|---|---|
| `agent.url`, `agent.token` | where the agent listens, and its bearer token (same as `token` in the agent's `config.json`) |
| `servers.endpoint` | JSON list of ET servers for the pool (default: Wolffiles tracker) |
| `servers.overlay_template` | overlay URL handed to the agent on a switch; `{id}` = tracker server id |
| `wolffiles.api` | base URL for server lookup and online statistics (overlay) |
| `twitch.channel` | channel for the Preview page player (Twitch embeds only on HTTPS pages) |
| `panel.timezone` | PHP time zone for event times and timestamps, e.g. `Europe/Luxembourg` |
| `automation.*` | rotation hours, manual hold minutes, event pre/post minutes, history size, min players |
| `update.github_token`, `update.repo` | panel self-update: token for a private repository, release source |
| `security.secure_cookies` | force the Secure cookie flag (HTTPS requests get it anyway) |

Player names and server messages are shown with their in-game colours: all
32 ET colour codes as the engine reads them (`^` + any printable character,
index `(c - '0') & 31` — ET 2.55, 2.60, 2.60b and ET:Legacy, plus ET:Legacy's
`^*` reset), not just `^0`–`^9`.

Tracker responses are cached for 30–60 s (in `data/cache/`, which the web
server must not serve; the shared system temp dir only if `data/` is not
writable) so the overlay, the pages and the cron share requests.

## Security notes

- The agent token must match the one in the agent's config, and the
  agent's port should be firewalled to the panel host only. The browser
  never sees the token: every agent call goes through PHP.
- Serve the panel over HTTPS.
- Sign-in is throttled: 5 failed attempts per IP lock that IP for 15 minutes
  (IPv6 counts per /64), and 20 failed attempts for one user name from any
  addresses lock that name for 15 minutes — but only for addresses that failed
  themselves, so nobody can lock the real admin out by guessing at "admin".
  All forms and AJAX posts carry a CSRF token.
- A session belongs to one account (its id, name and password): after a
  backup restore, a deleted user or a password change, older sessions of that
  account end instead of turning into another account.
- **Behind a reverse proxy** (nginx, Caddy, Traefik, a Cloudflare tunnel, the
  Docker package with a TLS proxy in front) list the proxy in
  `config.php` → `security.trusted_proxies` (the proxy's exact address, e.g.
  `['127.0.0.1']` or the proxy container's address; Docker: env
  `WOLFTV_TRUSTED_PROXIES`). Do not list a whole Docker range such as
  `172.16.0.0/12`: connections through Docker's port forwarding arrive from
  the bridge gateway, and every visitor could then pick an address of their
  own. With a proxy in front, publish the panel port on `127.0.0.1` only.
  Only then is `X-Forwarded-For` used for the visitor's address; otherwise all
  visitors look like the proxy — one sign-in limit, one chat ban and one vote
  for everybody.
- A stored agent token is only ever sent to the address it was saved with:
  changing a camera's agent URL (or Settings → Agent URL) to another host
  needs the token again.
- Links that come from the agent (clips, release notes) are shown only if
  they are `https://`.
- Coloured server names from the tracker (`hostname_html`) are sanitised:
  only `<span>` with a colour survives.
- `overlay.php` is public (OBS can't log in) and shows only public data. Set
  an **access token** on the Overlay page to make its URL unguessable. Its
  data asks the agent at most once every 2 s per camera, however many
  viewers poll it.
- `config.php`, `tick.php`, `update.php`, `inc/`, `data/` and `*.sql` are denied by the
  bundled `.htaccess` files on Apache. On nginx add:

  ```nginx
  location ~ ^/(config(\.example)?\.php|tick\.php|update\.php|inc/|data/|install/schema\.sql) { deny all; }
  location ~ \.(md|zip)$ { deny all; }
  ```

## Roles

| Role      | Can do                                                        |
|-----------|--------------------------------------------------------------|
| viewer    | read-only: control view, live feed, preview, players, log    |
| operator  | + switch servers, follow players, replays, director, rotation, overlay, events, console |
| admin     | + agent maintenance, users and roles, settings               |

## Branding

`assets/img/` holds web-sized copies of the WolfTV artwork from the client
(`wolftv/branding/` in [WolfTV_Client](https://github.com/wolffileseu/WolfTV_Client)):
the badge (top bar, overlay), the logo and the menu background (sign-in),
the icon (favicon / touch icon) and the "Powered by Wolffiles.eu" banner
(footer). The panel's accent colour is the WolfTV red. The images were
created for Wolffiles.eu / WolfTV.

## License

MIT — see [LICENSE](LICENSE).

WolfTV Panel is part of the WolfTV project by [wahke](https://wahke.lu) /
[Wolffiles.eu](https://wolffiles.eu).
