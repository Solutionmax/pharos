<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/readme/title-dark.webp">
  <img src="docs/readme/title-light.webp" alt="Pharos. A status page that runs its own checks, opens the incident when one fails and closes it when the service is back. Runs on cPanel, DirectAdmin and Docker, needs PHP 8.3 with SQLite or MySQL." width="100%">
</picture>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/readme/story-dark.webp">
  <img src="docs/readme/story-light.webp" alt="One incident on a Pharos status page. 16:51: all checks pass. 16:53: two checks fail, Pharos opens the incident web-06 unreachable and mails subscribers. 17:05: the team adds what it found. 17:27: three healthy checks in a row and Pharos closes the incident." width="100%">
</picture>

<p align="center">
  <a href="https://pharosstatus.app"><b>Website</b></a>
  &nbsp;·&nbsp; <a href="https://pharosstatus.app/docs/">Documentation</a>
  &nbsp;·&nbsp; <a href="#install">Install</a>
  &nbsp;·&nbsp; <a href="#connecting-it-to-what-you-already-run">API &amp; integrations</a>
  &nbsp;·&nbsp; <a href="https://pharosstatus.app/releases/">Releases</a>
  &nbsp;·&nbsp; <a href="#licence">Licence</a>
</p>

<p align="center">
  <a href="https://github.com/solutionmax/pharos/actions/workflows/ci.yml"><img alt="CI" src="https://github.com/solutionmax/pharos/actions/workflows/ci.yml/badge.svg"></a>
  <a href="LICENSE"><img alt="Licence: AGPL-3.0" src="https://img.shields.io/badge/licence-AGPL--3.0-0079d2"></a>
  <img alt="PHP 8.3+" src="https://img.shields.io/badge/PHP-8.3%2B-777bb4">
  <img alt="Laravel 12" src="https://img.shields.io/badge/Laravel-12-ff2d20">
  <a href="https://buymeacoffee.com/solutionmax"><img alt="Buy me a coffee" src="https://img.shields.io/badge/Buy%20me%20a%20coffee-ffdd00?logo=buymeacoffee&logoColor=000"></a>
</p>

<br>

Pharos polls HTTP endpoints, hosts, TCP ports and DNS records, watches certificate expiry and listens
for heartbeats from jobs it cannot see from outside. A failing check opens an incident and posts
the first update; a recovered check closes it and posts the closing update. Nobody has to press
a button.

It is a PHP 8.3 application with SQLite or MySQL. Run it on compatible cPanel,
DirectAdmin or Plesk hosting, another PHP host that meets the requirements, or in Docker.
No daemon, no worker queue, no VPS.

### It opens and closes incidents by itself

A check has to fail twice before a service goes red, and pass three times in a row before the
incident closes, so one dropped packet does not publish an outage. Pharos writes the first and the
last message; what happens in between is yours to add. Every incident keeps its timeline.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/readme/incident-dark.webp">
  <img src="docs/readme/incident-light.webp" alt="An incident in the log: web-06 unreachable, major outage, 34 minutes, resolved. A timeline from 16:53 unreachable to 17:27 back online, and the closing message marked automatic: web-06 is working again and has stayed up for 3 checks in a row." width="100%">
</picture>

### Ninety days, coloured by what happened

Each day shows what happened, not a percentage: a brief blip stays light green, a disruption is
orange, an outage red, and a day grows taller with the time lost. Days without data are grey and
left out of the average, never counted as green.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/readme/chart-dark.webp">
  <img src="docs/readme/chart-light.webp" alt="The past 90 days of every service as one chart: mostly green days, a few orange and red ones that stand taller, the group Email marked partial outage, and the uptime percentage per service on the right." width="100%">
</picture>

### Every section is a switch

Banner, uptime bar, services, incident history, feed and reports each have a switch. Tick one off
and it disappears from the preview beside it: the real page, rendered from values you have not
saved yet. Light and dark theme come with it.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/readme/layout-dark.webp">
  <img src="docs/readme/layout-light.webp" alt="The Layout screen: one switch per section of the status page on the left, and a live preview of the public page on the right with a desktop and phone toggle." width="100%">
</picture>

### Your team hears it where it already works

Slack, Microsoft Teams, Discord, Telegram, Signal, Pushover, ntfy or plain JSON, per moment: incident opened,
update, resolved, maintenance, certificate expiring. Visitors subscribe by e-mail and choose the
services they care about.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/readme/sendout-dark.webp">
  <img src="docs/readme/sendout-light.webp" alt="The Send out screen: your monitoring feeds Pharos, Pharos tells your team. Add a destination by picking Slack, Microsoft Teams, Discord, Telegram or Signal." width="100%">
</picture>

### One install, several status pages

Each page has its own services, subscribers, branding, e-mail and integrations, and every user
gets a role per page. The first page is free; more pages come with a
[Supported licence](#paid-and-entirely-optional).

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/readme/pages-dark.webp">
  <img src="docs/readme/pages-light.webp" alt="The Status pages screen, 3 of 5 pages in use: Harbor Logistics, operational, and Northwind Hosting, partial outage, each with its address, 90 day uptime, open incidents, subscribers and assigned users." width="100%">
</picture>

---

## Why it exists

Pharos brings automated incident publishing to compatible PHP shared hosting. It runs HTTP,
ping, TCP, DNS and heartbeat checks, groups affected components into one incident, and notifies customers.
Host it separately from the services it watches so the status page survives their outage.

The API follows parts of Cachet 2.x's shape. Component updates accept the same status integers
and token header; incident creation needs changes. See the compatibility guide before migrating.

---

## What is in the box

| | |
|---|---|
| **Checks** | HTTP (with optional expected text, method, headers, body and accepted status codes, and a warning before the certificate expires), ping, TCP, DNS (A, AAAA, CNAME, MX, TXT) and heartbeat. Two failures turn a component red, three healthy checks in a row close the incident. Optional remote probe locations vote on the result, and each service keeps a 24 hour latency chart. An optional slow limit turns a service that answers too slowly to degraded, without a single extra request. |
| **Incidents** | Opened and closed by the checks themselves, or by hand. One incident can span several components, each with its own status. Templates with `{{variables}}` for the API. A postmortem under a resolved incident: what happened, the root cause and what changes. |
| **Uptime** | Daily roll-ups into a 90 day chart and a percentage. Each day is coloured by what happened, not by a percentage: a brief blip (under 5 minutes lost, no incident) stays light green, Slow is a degraded performance incident, Disruption a partial outage or 5 to 59 minutes lost, Outage a major outage or an hour or more. A day grows taller with the time lost. Pharos measures the services it checks itself and counts the status that the API, Uptime Kuma, Alertmanager or Grafana reports for the others (marked as reported); services set by hand are not measured. Days without data are grey and left out of the average, never counted as green. |
| **Public page** | Every section is a switch (banner, uptime bar, services, per-component bars, incident history, empty days, API link, monthly reports), per-service visibility, light and dark theme, and a live preview in the admin that renders the real page from values you have not saved yet. Visitors without a session get no cookie, so a proxy or CDN may cache the page for 30 seconds. A security contact under Settings → General publishes `/.well-known/security.txt`. |
| **Sharing** | SVG status badges per service or group, an RSS feed, a page per incident and a status widget you embed with one script tag. |
| **Subscribers** | A *Get notified* button, double opt-in, one e-mail per incident update, one-click unsubscribe. Visitors follow every service or pick the ones they care about. The six mails are editable Markdown templates. |
| **Reports** | Monthly uptime per service as a page, CSV or PDF, public or for the team. |
| **Integrations** | Cachet-shaped REST API for components, services, incidents, maintenance and subscribers. Uptime Kuma's Webhook notification, Prometheus Alertmanager and Grafana alerts set component status directly. n8n in both directions with an HMAC-signed outgoing webhook, Zabbix through the API, notifications to your team in Slack, Microsoft Teams, Discord, Telegram, Signal (through your own secured bridge), Pushover or ntfy, Prometheus metrics, and an importer for Cachet 2.x history. |
| **Updates** | Signed release manifests (Ed25519), one-click install from the admin with an automatic backup, rollback, download and retention. Docker hosts pull the image instead. |
| **Users** | TOTP two factor per user with recovery codes (can be required for administrators), passkeys, OpenID Connect single sign on, a role per status page. |
| **Languages** | English, Dutch, German, Spanish, French, Portuguese (Brazil) and Italian, chosen per account and per public page, including mail and dates. |
| **Backups** | A backup before every update, optional daily copies to your own S3 or SFTP storage (encrypted with a passphrase if you set one), and a static fallback copy of the public pages that a bucket website or another web server can serve while this server is down. |
| **Audit log** | Who changed what and when, filterable, exportable as CSV, with a configurable retention. |
| **Time zone** | Everything stored in UTC, shown in the zone you pick; change it any time. |

The [changelog](CHANGELOG.md) has the details per release.

---

## More screens

<details>
<summary><b>The public page and the admin, full size</b></summary>

<br>

<img src="docs/img/v1-status-page.webp" alt="The public status page: the current state, one chart with the past 90 days of every service coloured by what happened each day, an upcoming maintenance window, and the incident log." width="100%">

<em>The public page. Every section on it is a switch under Appearance → Layout.</em>

<img src="docs/img/v1-admin-overview.webp" alt="The Overview of one status page: a partial outage banner with 11 of 12 components operational, tiles for 90 day uptime, open incidents, the last 30 days and subscribers, the 90 day availability bar, services and the open incident with its timeline." width="100%">

<em>Overview. The first screen after sign in: what the public page says right now, the key
figures, 90 days of availability and the open incident with its updates.</em>

<img src="docs/img/v1-admin-components.webp" alt="The Components screen grouped by service, with tiles showing what is down right now, average uptime, how many components Pharos checks and how many are set from outside." width="100%">

<em>Components. The tiles answer “what is wrong right now” before the table does, including how
many components still rely on someone noticing.</em>

<img src="docs/img/v1-admin-status-page.webp" alt="The Layout screen with one switch per section on the left and a live preview of the public page on the right, with a desktop and phone toggle." width="100%">

<em>Layout. Tick a section off and it disappears from the preview beside it: the real page,
rendered from values you have not saved yet.</em>

<img src="docs/img/v1-admin-incidents.webp" alt="The Incidents screen: open now, the last 30 days, typical time to resolve, the open incident with its timeline, and the history of resolved incidents." width="100%">

<em>Incidents. Each row says whether a check, the API or a person opened it.</em>

<img src="docs/img/v1-admin-maintenance.webp" alt="The Scheduled maintenance screen: a window for web-03 and web-04 starting in one day, announced 24 hours before, and a history with a completed nameserver update." width="100%">

<em>Scheduled maintenance. Pick the components and the window; Pharos announces it ahead, sets
them to Under maintenance at the start and puts them back at the end.</em>

<img src="docs/img/v1-admin-integrations.webp" alt="The Send out screen: add a destination in numbered steps (Slack, Microsoft Teams, Discord, Telegram, Signal or generic JSON), then the moments it receives, beside the list of destinations with their health." width="100%">

<em>Send out. Add a destination in a few steps, choose which moments it receives, and see at a
glance which one is working, failing or paused.</em>

<img src="docs/img/v1-admin-search.webp" alt="The search palette opened over the admin with the query web: six components, one incident and a maintenance window, each with its page and status." width="100%">

<em>Search. Ctrl K or Cmd K finds pages, components, incidents, maintenance and admin screens,
limited to the pages you hold a role on.</em>

<img src="docs/img/v1-admin-pages.webp" alt="The Status pages screen with three cards: Harbor Logistics and Northwind Hosting published, Northwind Internal unpublished, each with its address, 90 day uptime, open incidents, subscribers and assigned users." width="100%">

<em>Status pages. Each card shows the live status, 90 day uptime, open incidents and subscribers.</em>

<img src="docs/img/v1-status-page-harbor.webp" alt="The public page of Harbor Logistics with its own logo and green accent: all systems operational, a scheduled driver app API migration, two services and the incident history." width="100%">

<em>A second public page with its own brand, next to the Northwind one above.</em>

<img src="docs/img/v1-admin-updates.webp" alt="The Updates screen: installed version, available release, how this install updates, and the backups kept." width="100%">

<em>Updates. Signed releases, one click, a backup before anything is written, and roll back if you
change your mind.</em>

</details>

---

## Install

| Environment | Guide | Verify before use |
|---|---|---|
| DirectAdmin | [Web installation](https://pharosstatus.app/docs/install/directadmin/) | Web PHP, CLI PHP, permissions and cron |
| cPanel / CloudLinux | [Web installation](https://pharosstatus.app/docs/install/cpanel/) | PHP selector versus CLI binary and cron |
| Plesk (documented, not yet verified on a live Plesk server) | [Web installation](https://pharosstatus.app/docs/install/plesk/) | Document root and scheduled task permissions |
| Docker | [Docker guide](https://pharosstatus.app/docs/docker/) | App and scheduler containers, volumes and proxy |

cPanel and DirectAdmin are verified on live hosts. The Plesk paths are documented and still need a first confirmed run.

[Discord setup](https://pharosstatus.app/docs/discord/) ·
[Telegram setup](docs/notifications.md#telegram-notifications) ·
[Pushover setup](docs/notifications.md#pushover-notifications) ·
[ntfy setup](docs/notifications.md#ntfy-notifications) ·
[Signal bridge setup](https://pharosstatus.app/docs/signal/) ·
[Update recovery](https://pharosstatus.app/docs/recovery/)


### cPanel, DirectAdmin, Plesk, or compatible PHP 8.3 hosting

Requires PHP 8.3 or later with the usual Laravel extensions, and either SQLite or MySQL.
No daemon, no worker queue, no root. Two installers, one result: the application lives outside
the web root, only the public files are served by the web server, and one cron line runs
every minute. Both download the same signed release and verify the Ed25519 manifest and the
SHA-256 before unpacking. Rather do it yourself? See [by hand](#by-hand).

#### 1. Without SSH: the web installer

Download [`pharos-install.php`](https://pharosstatus.app/pharos-install.php) and upload it
into the domain's document root (File Manager → `public_html`, or the subdomain's folder). Open
`https://status.example.com/pharos-install.php`. First, unlock it with the private installation
key: the screen shows the file to open in your hosting File Manager. Keep the key for the
administrator form. The installer contains its own logo and needs no external image files.

<details>
<summary><b>The five steps, with pictures</b></summary>

<br>

<img src="docs/img/current-install-web-0-unlock-type-v2.png" alt="Step 1 of the web installer: where to find the private installation key, and the field to paste it." width="100%">

After unlocking, the requirements screen checks whether the host can run Pharos:

<img src="docs/img/current-install-web-1-check-type-v2.png" alt="Step 2, the server check: all 17 checks passed for PHP, the folders, the extensions, the release server and PHP for cron." width="100%">

**Download** fetches the release, verifies the signed manifest and the checksum, unpacks the
application into a private `pharos-app-<domain-id>` folder (next to the web root, never inside it) and copies `public/`
into the document root with an `index.php` that points at the app. No document-root change
needed, and `.env` stays out of reach:

<img src="docs/img/current-install-web-2-download-type-v2.png" alt="Step 3, the download: the signed release fetched, signature and checksum verified, every file unpacked and the public folder copied." width="100%">

**Configure** asks for the site address and the database. SQLite needs nothing from your host;
MySQL or MariaDB gets a Test connection button. Saving writes `.env` and sets up the database:

<img src="docs/img/current-install-web-configure.png" alt="Step 4, configure: the site address detected from the page, SQLite recommended or MySQL or MariaDB, and the button Save settings and set up the database." width="100%">

**Scheduler** shows the cron line, with the PHP binary that matches the version the installer
found, and where it goes in cPanel, DirectAdmin and Plesk; it notices the first run by itself.
**Continue to your account** deletes the installer and opens the [setup form](#the-setup-form):

<img src="docs/img/current-install-web-3-cron-type-v2.png" alt="Step 5, the scheduler: one cron line with a Copy button, a confirmation that the scheduler ran, and where to add it in cPanel, DirectAdmin and Plesk." width="100%">

</details>

The installer keeps whatever your panel already put in `.htaccess` and adds Pharos's rules
underneath; a half-finished install resumes where it stopped.

#### 2. With SSH: one command

```bash
curl -fsSL https://pharosstatus.app/get | sh -s -- --php --url https://status.example.com
```

Same release, same checks. It installs into `~/pharos-app` (`--dir` to change that), writes
`.env`, migrates, links `storage` and adds the cron line to your crontab, or prints it where
the crontab is not writable, as in DirectAdmin's jailed shell:

<img src="docs/img/install-ssh-get.webp" alt="A terminal running the get script: system detected, manifest signature valid, PHP checked, archive downloaded and verified, unpacked, installation key shown, database migrated, cron task configured, then the document root instructions per panel." width="100%">

**Then point the document root at `~/pharos-app/public`**, the one step the script leaves to you:

- cPanel: Domains → Manage → Document Root, or over SSH
  `uapi SubDomain changedocroot domain=status.example.com docroot=pharos-app/public`
- DirectAdmin: Domain Setup if your host allows it; otherwise
  `cd ~/domains/status.example.com && mv public_html public_html.orig && ln -s ~/pharos-app/public public_html`
- Plesk: Hosting Settings → Document root → `pharos-app/public`

Updating is the same command again; it hands over to Pharos's own updater, which backs the
current version up first.

#### The setup form

Either way it ends here. The first visit shows one screen: name the status page, create your
administrator using the installation key, done. The form disappears the moment that account exists.

<img src="docs/img/current-install-web-4-setup.png" alt="Step 6, inside Pharos: installation key, status page name, time zone, your name, email and password." width="100%">

If you would rather not touch a browser, `php artisan pharos:user you@example.com` creates
the first account from the command line, and gets you back in if you ever lock yourself out.

#### The one cron line

Both installers give you the exact line; by hand, add it yourself. This is the entire scheduler:

```
* * * * * cd ~/pharos-app && php artisan schedule:run >/dev/null 2>&1
```

The redirect matters on cPanel and DirectAdmin: without it the panel mails you the
scheduler's output every minute.

In a control panel's cron form the first five stars go in the schedule fields and the rest
in the command field. If the host's default `php` is not 8.3, use the full path
(`/opt/alt/php83/usr/bin/php` on cPanel, `/usr/local/php83/bin/php` on DirectAdmin,
`/opt/plesk/php/8.3/bin/php` on Plesk). Pharos shows a warning in the admin until it sees the
first run.

Add the line to the crontab of the user the website runs as, never to root's. On a server of
your own that is usually `crontab -u www-data -e`. In Docker the scheduler container already
runs as `www-data`; see [Docker](#docker) for commands you run yourself. A scheduler that runs
as root leaves files in `bootstrap/cache` and `storage` that the website cannot replace, and
the next update stops on them.

A scheduler that stops cannot say so itself. Give it an outside address under **Scheduler and
backups → Outside watch** and it checks in there after every run, so a heartbeat service of your
choice can alert you when it goes quiet; see [monitoring](docs/monitoring.md#outside-watch).

#### A specific version

Both installers take the newest release unless you pin one: `--version 1.5.7` on the command,
or `pharos-install.php?version=1.5.7` in the browser. Every release on
[the releases page](https://pharosstatus.app/releases/) also has a pre-pinned
`pharos-install-<version>.php`. Pharos never downgrades by itself; use Roll back under Updates.

#### By hand

```bash
git clone https://github.com/solutionmax/pharos.git ~/pharos && cd ~/pharos
composer install --no-dev --optimize-autoloader
cp .env.example .env && php artisan key:generate
touch database/database.sqlite
php artisan migrate --force
# then point the document root at ~/pharos/public, as above, and add the cron line
```

### Docker

The image is `ghcr.io/solutionmax/pharos`: one tag per release (`:1.5.7`) plus `:latest`,
built for `linux/amd64` and `linux/arm64` by GitHub Actions on every release tag.

```bash
git clone https://github.com/solutionmax/pharos.git
cd pharos
cp .env.docker.example .env

# an application key is required; generate one and put it in .env as APP_KEY=
docker run --rm php:8.5-cli php -r "echo 'base64:'.base64_encode(random_bytes(32)).PHP_EOL;"

docker compose up -d
```

`up` pulls the tagged image, or builds it from this checkout when the registry cannot be
reached. Two containers from one image: the application on `php:8.5-apache` (port `8080` by
default, change `PHAROS_PORT` in `.env`), and a second one running `php artisan schedule:work`.
Both run Pharos as `www-data`. `docker compose ps` shows both as healthy: the app when `/up`
answers, the scheduler when its last check run is less than five minutes old.

The database is SQLite on the volume `pharos-db`, mounted on `database/data`; point
`DB_CONNECTION` at MySQL if you prefer. For remote backups of a MySQL database the image has
`mysqldump` from MySQL 8.4. A `compose.yaml` from before 1.5 mounts that volume on all of
`database/`. It keeps working: before it migrates, the container puts the migrations of its
own image back in that folder and leaves the database file alone. To move to the new layout,
take the new `compose.yaml` and keep the volume name; the database file is already where the
new file looks for it.

Run commands of your own as `www-data` too:

```bash
docker compose exec -u www-data app php artisan pharos:check --force
```

Without `-u www-data` the command runs as root, and a file it creates (the day's log, a
compiled view, the installation key) cannot be written by the website afterwards. Restarting
the containers gives such files back to `www-data`.

**The installation key.** The first visit to `/admin/install` asks for it. Open that page
once, then read the key with:

```bash
docker compose exec -u www-data app cat storage/app/private/setup-key
```

If HTTPS ends at a reverse proxy, set `APP_URL` to the public HTTPS address and
`TRUSTED_PROXIES` to that proxy's IP address or CIDR in `.env`. The proxy must send
`X-Forwarded-Proto: https` and preserve the public host. Recreate the app container
after changing these values so generated links and redirects use HTTPS. Leave
`TRUSTED_PROXIES` empty when connecting directly; do not trust arbitrary forwarded
headers on a publicly reachable backend.

Caddy and nginx examples, and what a custom domain for a status page needs, are under
[Custom domain and HTTPS](https://pharosstatus.app/docs/https/). Pharos does not set
up DNS or certificates itself.

Pin a release with `PHAROS_VERSION=1.5.7` in `.env`. To build the image from your own checkout
instead of pulling it, `docker compose up -d --build`; the `build:` block in `compose.yaml` stamps
the same version into the image.

**Updating** works from the Updates screen, as on shared hosting: press **Install**. Inside a
container the app does not replace its own files, and it never holds the Docker socket. A third
service in `compose.yaml`, `updater`, does the work on the host:

1. Install checks the signed release manifest, copies a SQLite or MySQL database to
   `storage/app/backups`, and writes the release number (and nothing else) to
   `storage/app/ota/update-request.json`.
2. The updater, a `docker:cli` container, reads that number every few seconds. It takes only a
   plain `x.y.z` newer than the release that runs, sets `PHAROS_VERSION` in `.env`, pulls
   `ghcr.io/solutionmax/pharos:<x.y.z>` (no other image) and recreates `app` and `scheduler`.
3. It waits up to three minutes for the new app to report healthy. If it does not, it puts the
   old `.env` back, starts the old release again and the Updates screen says why.

Its script ships in the image (`docker/updater.sh`, run from `/usr/local/bin/pharos-updater`),
so a release brings its own updater along. Progress is on the Updates screen; the full log is in
`docker compose logs updater` and in the `pharos-updater` volume.

**An install from before 1.5.1** has no updater service yet. Get the current `compose.yaml` once,
in the directory where your `compose.yaml` and `.env` are, and start it:

```bash
# installed with the installer: run it again
curl -fsSL https://pharosstatus.app/get | sh
# a clone of this repository
git pull && docker compose pull && docker compose up -d
# only compose.yaml and .env
curl -fsSLo compose.yaml https://raw.githubusercontent.com/Solutionmax/pharos/main/compose.yaml
docker compose pull && docker compose up -d
```

If your `.env` has a `PHAROS_VERSION=` line, set it to the newest release first, or remove it:
the updater reads its script from the image that line names, and releases before 1.5.1 do not
carry one. The installer does this for you.

**The Docker socket.** The updater mounts `/var/run/docker.sock`, and whoever controls that
socket controls the host. That is why it takes nothing from the app but a version number it
checks against a fixed pattern, only ever pulls the one image name, writes what it reports into
a volume of its own that the app mounts read only, and does not follow links. Like a manual
pull, it trusts what the registry holds under that release number. If you would
rather not run it, switch it off in a `compose.override.yaml` next to `compose.yaml` (it survives
a new `compose.yaml`):

```yaml
services:
  updater:
    profiles: [manual]
```

Then `docker compose rm -sf updater`, and update by hand: `docker compose pull && docker compose up -d`.
The Updates screen shows that command when no updater reports in. If you pin `PHAROS_VERSION` in
`.env`, change it to the target release first. A `compose.yaml` that names a fixed tag instead of
`${PHAROS_VERSION}` cannot be updated by the updater; it reports that on the Updates screen and
changes nothing. The `curl … /get | sh` installer pulls the same image and only builds it from the
release archive when the registry cannot be reached.

### Check it is alive

```bash
php artisan pharos:check --force
```

Runs every enabled check immediately and prints what it found, instead of waiting for the
scheduler. To ask for one component, or to get the results as JSON for your own scripts:

```bash
php artisan pharos:check web-01 --json
```

The exit code is 0 when it is up, 1 when it is not and 2 when there is no such component or
check. See [Checks from the command line](docs/monitoring.md#checks-from-the-command-line).

---

## How checks work

| Type | What it does | Good for |
|---|---|---|
| **HTTP** | Requests a URL, expects a 2xx or the status codes you choose and, if you set one, a piece of text in the response. Can send HEAD, POST or PUT with your own headers and body. Warns before the certificate expires | Websites, APIs, control panels |
| **Ping** | Sends 3 pings to a host name or IP address; one answer is enough | Machines without a service to ask |
| **TCP** | Opens a socket to host:port | Mail, databases, anything without HTTP |
| **DNS** | Resolves an A, AAAA, CNAME, MX or TXT record and compares the answer | Domains, mail routing, records someone else can change |
| **Heartbeat** | Waits for *your* job to call in; silence is the failure. Judged from the first call on, so a new heartbeat is no outage while the job has not run yet | Backups, cron scripts, anything you cannot poll from outside |
| **Server agent** | A small Linux agent sends CPU, memory, disks, temperature and Docker containers once a minute, with limits per measure | Your own servers and containers, behind NAT too ([docs/server-agent.md](docs/server-agent.md)) |

A check has to fail twice before the component goes red, and has to succeed three times in a row
before the incident closes. That is deliberate: one dropped packet should not publish an outage. A healthy
check that misses once is tried again on the spot before the miss counts at all.

Checks run from wherever Pharos runs. Add **probe locations** to have other Pharos installs run
the same checks: a strict majority of locations decides, so one broken route does not publish an
outage. See [docs/monitoring.md](docs/monitoring.md).

---

## Connecting it to what you already run

The API is **Cachet-shaped**: components, groups, incidents, maintenance windows and
subscribers under `/api/v1`, the same `{"data": …}` envelope and status integers, and
`X-Cachet-Token` accepted alongside `Authorization: Bearer`. Reading components, services
and public incidents needs no token. Not there: `version`, and Cachet's `schedules` path (maintenance windows live
under `/maintenance`). Fields and limits are in
[docs/public-features.md](docs/public-features.md#scoped-api-and-prometheus); every path, field,
answer and error is in the OpenAPI 3.1 description [docs/openapi.json](docs/openapi.json), also at
<https://pharosstatus.app/assets/openapi.json>.

```bash
curl -X POST https://status.example.com/api/v1/incidents \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
        "template":   "server-unreachable",
        "vars":       { "server": "web-06.example.net", "started_at": "16:50" },
        "status":     "investigating",
        "components": { "7": "major_outage" }
      }'
```

- **Uptime Kuma**: its own Webhook notification sets a component directly, at `/api/v1/integrations/kuma/{component}`; no adapter needed
- **Prometheus Alertmanager and Grafana**: alerts set component status at `/api/v1/alertmanager` and `/api/v1/grafana`, with the label `pharos_component`; see [docs/monitoring.md](docs/monitoring.md#alertmanager-and-grafana)
- **n8n**: both directions, with an HMAC-SHA256 signed outgoing webhook on the moments you choose
- **Zabbix**: through the same API, no plugin needed
- **Your team**: Slack, Microsoft Teams, Discord, Telegram, Signal, Pushover or ntfy, per moment (incident opened, update, resolved, maintenance, certificate expiring). A Pushover emergency repeats until someone acknowledges it. See [docs/notifications.md](docs/notifications.md)
- **Prometheus**: authenticated `/metrics` with status and uptime per service
- **Cachet 2.x**: import groups, components, incidents and subscribers from a JSON export, with a preview first
- **Anything else**: a token and a POST is the whole contract
- **Your visitors**: a *Get notified* button on the status page; confirmed addresses get an
  e-mail per incident update, with one-click unsubscribe, and their own systems can subscribe as a
  signed webhook. The people who have to know at once can get a text. See
  [docs/subscribers.md](docs/subscribers.md) and [docs/text-messages.md](docs/text-messages.md)

Checks, probe locations, web cron, remote backups and passkeys are covered in
[docs/monitoring.md](docs/monitoring.md); badges, the feed, the widget, reports, the API and the
Cachet importer in [docs/public-features.md](docs/public-features.md). Single sign on and
two factor are covered in [docs/sso.md](docs/sso.md); how licence keys are issued and verified in
[docs/licensing.md](docs/licensing.md). Pages behind a password are in
[docs/private-pages.md](docs/private-pages.md), the server agent and Docker containers in
[docs/server-agent.md](docs/server-agent.md).

### Optional Signal bridge

`docker/signal-compose.yaml` provides a separate Signal bridge behind HTTPS and
Bearer authentication. It exposes only POST `/v2/send` publicly; linking and account
management remain on loopback port 58080. Use a dedicated host with ports 80/443
available, set its DNS, copy `docker/signal.env.example` to a private env file and
set a random token (`openssl rand -hex 32`, protect the file with `chmod 600`). Then:

```sh
docker compose --env-file /private/path/signal.env -f docker/signal-compose.yaml up -d
```

Link your Signal device using the bridge's loopback API over an SSH tunnel, following
[the bridge's instructions](https://github.com/bbernhard/signal-cli-rest-api#linking-an-existing-device).
In Pharos, under **Integrations & API → Send out**, pick Signal and enter `https://your-bridge-host/v2/send`,
the linked sender number, recipient number or group ID, and the same Bearer token.
Back up `signal-state` privately. This is an optional self-hosted bridge, not an
integration provided or operated by Signal. Linking a real number and sending a
test notification require your own account.

---

## Updates

Pharos checks for a signed release manifest and shows what is available under **Updates**,
on every installation, paid or not.

On a PHP host it downloads the release, verifies the SHA-256, backs up the current version and
replaces its own files, keeping `.env`, `storage/` and the database. Roll back from the same
screen. On Docker the host pulls the new image: `docker compose pull && docker compose up -d`.

Manifests are signed with **Ed25519** and verified locally. If the release server cannot be
reached, that reads as *no update available*, never as an error.

Each manifest carries a signed `released_at` (UTC, to the second). An installation remembers the
newest one it has accepted and refuses an older manifest after that, so a signed but outdated
manifest cannot be played back to it. Only one update or rollback runs at a time; a second one is
refused while the first holds the lock.

Every release (what changed, the signed zip, its SHA-256 and a copy of the web installer
pinned to that version) is listed at **[pharosstatus.app/releases](https://pharosstatus.app/releases/)**.
The GitHub Releases here carry the same files as a mirror.

### What Pharos sends out

Besides the checks and notifications you set up yourself, Pharos contacts us in two ways:

- **The update check** fetches the signed manifest from `pharosstatus.app`.
- **A daily heartbeat** (since 1.3) sends one request a day, so we know how many installations
  run which version. Since 1.5.5 it carries three more words, each from a short fixed list:
  how Pharos was installed (`docker`, `zip`, `installer`, `dokploy`), its age since the first
  account (`0-1w`, `1-4w`, `1-3m`, `3m+`) and its size in components (`0-5`, `6-20`, `21+`).
  For example `{"version":"1.5.7","type":"docker","age":"1-4w","size":"6-20"}`.
  No domain, no ID, no e-mail address, and the server keeps no IP address, only a count per day
  for each of these on its own and a count per day per country (the country Cloudflare names
  for the connection). No stored row holds two of them together. It follows the update check:
  switch that off under **Settings → General** (or set `PHAROS_UPDATE_CHECK=false`) and both stop.
  The update check then runs only when you ask for it: **Check again** on **Updates**, or
  `php artisan pharos:update`.
  `PHAROS_HEARTBEAT_URL=` (empty) switches off only the heartbeat.

**Registering an install** (since 1.5.5) is optional; Pharos works exactly the same without it. The last
step of the installer, the **Overview** and **Settings → General** offer it. When an administrator presses
**Register**, three things go to `pharosstatus.app`: the address of the status page, an email address and
the Pharos version. It emails a link to confirm, so your own mail server is not needed. After that you get
an email when a security update is out and nothing else, with an unsubscribe link in every one.
**Remove registration** deletes it from our side right away. It is not linked to the daily heartbeat.
`PHAROS_REGISTER_URL=` (empty) takes it out of the admin.

The **Feedback** button in the admin sends nothing until an admin presses Send. It shows what goes
along (the message, the reply address and, if ticked, version, plan and address of the installation)
and reaches Pharos support as a ticket. `PHAROS_FEEDBACK_URL=` (empty) removes the button.

### Hosting update and cron recovery

The installer can add cron through DirectAdmin or cPanel when your host permits API
access. CloudLinux uses the surrounding hosting panel. Plesk users can use Scheduled
Tasks, or execute `pharos:cron --install` with their CLI PHP if shell access permits it.
A successful task save is followed by verification, but monitoring is only proven
once the scheduler has actually run.

Updates track copied public files in the private storage manifest. Obsolete,
unmodified release files are removed on update/rollback; local files and uploads
remain. If an obsolete tracked file was edited, the update stops for review. Files
copied before the first manifest are not guessed or deleted. PHP shell installs
refuse pinned-version overwrites of existing installs; use Updates and its backups.
MySQL backups remain external: take and verify a consistent database backup before
updating, and restore it together with code when rolling back schema changes.

---

## Not implemented yet

Stated plainly rather than described as if it were finished:

- **Verified Plesk support.** The procedure is written down in
  [docs/hosting-package.md](docs/hosting-package.md#plesk), but it has not been run on a live
  Plesk server yet. cPanel and DirectAdmin are the verified panels.
- **Packagist.** Pharos is not published there. Install from the signed release zip, one of the
  installers or the Docker image.
- **Accounts for visitors.** A status page is public or it is not; there is no sign in for the
  people who read it.

---

## Licence

**AGPL-3.0-only.** See [LICENSE](LICENSE).

In plain terms: anyone may use, modify and redistribute this, including commercially. If
you modify it **and run it as a service other people can reach**, you have to publish your
modified source. That is the difference between the AGPL and the GPL, and it is the point:
it keeps a hosting company from taking this closed.

If that obligation does not work for your organisation, there is a
[commercial licence](COMMERCIAL-LICENSE.md) that lifts it. Buying one does not take Pharos
away from anyone: every release stays published under the AGPL.

Contributions are welcome; see [CONTRIBUTING.md](CONTRIBUTING.md), which includes the
short contributor licence agreement that makes the dual licence possible.

### Paid, and entirely optional

| | |
|---|---|
| **Free** | Every feature of the core, 1 status page, a "Powered by Pharos" footer credit. |
| **Brand pack** | € 79, one time. Your own logo (light and dark), favicon, your logo in email and editable mail templates, the footer credit removed. Keeps working forever. 1 status page. |
| **Supported** | € 149 per year. The Brand pack included and yours to keep, support by email, up to 5 status pages, each with its own components, subscribers, branding, email, integrations and user roles per page, and private pages with a password. |
| **Commercial licence** | From € 599 per year, quoted individually. Everything in Supported, unlimited status pages, and the AGPL publication requirement lifted. |
| **Pages pack** | € 59, one time. Three extra status pages on top of any plan with a limit on pages, kept when a yearly plan ends. Buy it as often as you need. |

If a yearly key lapses, the branding stays and existing status pages keep running, but no
new or reactivated pages beyond 1 (plus any Pages packs) can be added. A private page stays
private.

None of it is required to run Pharos. Monitoring, incidents, notifications and updates work
in the free version; the gated parts are the branding (logo, favicon, mail wording, credit)
and status pages beyond the first. Prices are on [pharosstatus.app](https://pharosstatus.app/#pricing).

Licences are verified locally with an Ed25519 signature and may be tied to the domain of
the installation given at checkout. Pharos never phones home to ask
whether you are allowed to run it.

---

## Support the work

Pharos is built and maintained by [SolutionMAX](https://solutionmax.net) and given away.
If it saved you an afternoon:

<a href="https://buymeacoffee.com/solutionmax">
  <img alt="Buy me a coffee" src="https://img.shields.io/badge/Buy%20me%20a%20coffee-ffdd00?logo=buymeacoffee&logoColor=000">
</a>

---

<sub>Pharos, a <a href="https://solutionmax.net">SolutionMAX</a> product ·
<a href="https://pharosstatus.app">pharosstatus.app</a></sub>
