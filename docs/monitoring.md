# Monitoring, remote backups and passkeys

HTTP monitors capture the leaf certificate expiry from the same verified, pinned HTTP request. Certificates with 14 days or less show a renewal warning in the administration form; certificates with 3 days or less set Degraded performance. A notification destination that chose **Certificate expiring** hears about it at 14 days and again at 3 days, once each per expiry date (see [notifications](notifications.md)). Expired, untrusted and hostname-invalid certificates fail the check. Since 1.5.5 an HTTP check follows up to five redirects within its one timeout, and every redirect target gets the same address check as the target before anything is sent to it (never this machine or link local, and a private network only when the target itself is on one); only a 2xx at the end is up (or the codes you chose, see below), the result says where the redirects ended, and the certificate expiry is the earliest one along the way. A response is capped at 1 MiB, compression is disabled, and optional expected text must occur exactly in the last response. Targets must be HTTP(S), a TCP host/port, or a DNS record name. DNS supports A, AAAA, CNAME, MX and TXT; MX expectations are `priority hostname`, and split TXT character strings are joined. IPv6 comparisons use packed addresses. The 24-hour latency chart groups measured data in 288 five-minute buckets and leaves missing buckets empty. Public charts are opt-in per component and show no target or check message.

## Request options

An HTTP check sends a plain GET and counts any 2xx answer as up. Since 1.6.0 you can change that on the component, under **Request options**. A check that uses none of them does what it always did.

| Field | Meaning |
|---|---|
| **Method** | GET, HEAD, POST or PUT. HEAD gets no page back, so it cannot be combined with Expected HTTP text. |
| **Content type** and **Body** | Sent at every check with POST and PUT, at most 16 KB of text. Pick an address where that changes nothing. |
| **Headers** | At most 10, with values of at most 4096 plain characters on one line. |
| **Counts as up** | Single codes such as `401`, and whole ranges such as `2xx`. Any other answer is a failure. With a redirect code here, such as `301`, Pharos stops at that redirect instead of following it. |

**Header values are secrets.** They are stored encrypted with APP_KEY and never shown again: not on the form, in the audit log, in an error, in the API or in an export. Leave a value empty to keep the stored one. The stored value belongs to the host and port it was saved for, so point the check at another host and Pharos asks for it again. The body is stored encrypted too, but the form does show it: put a password in a header. After APP_KEY changed, the check pauses without marking anything down, and the form asks for the values again: it cannot be saved until they are typed again or you tick that they can be removed.

**On a redirect** the headers and the body stay with the host they were meant for. As soon as the redirects leave that host and port, or go from https to http, the headers are no longer sent, also not when a later redirect comes back. A redirect that would send the body to another host makes the check fail. A 303 is followed with GET, a 301 or 302 turns POST into GET, and a 307 or 308 keeps the method, as in a browser.

**Headers you cannot set** are the ones Pharos and the connection need themselves: `Host`, `Content-Length`, `Content-Type` (choose it next to the body), `Transfer-Encoding`, `Connection` and the like, `Accept-Encoding`, `Expect` and the `Proxy-` headers.

On a [private address](#private-network-targets) that an installation administrator approved, a page editor may still change which codes count as up, but not the method, the headers or the body: that would be another request than the one that was approved. The same goes for **Expected HTTP text** there, and on any check that sends a header value someone else typed: looking for one text after another would read a page the editor cannot open. Clearing the text is fine.

A check that sends a header value someone else typed keeps the request it was typed for. A page editor who wants another address, method, header or body types the value again; an installation administrator can change it as it is.

**Try it now** runs the check once with what is in the form, without saving it. It shows whether the check is up, the status code, the time and, when it is down, why. It never shows a part of the answer. It follows the same rules for private addresses, changes nothing on the component and is limited to ten tries a minute.

## Ping

A ping check only asks whether a machine is there. Fill in a host name or an IPv4 or IPv6 address, without a port. Pharos looks the name up, applies the same rules for [private addresses](#private-network-targets) as for every other check, and sends 3 pings to the address it approved. One answer is enough to count as up.

Pharos uses the `ping` program of the server. The component form says whether this server can use it. If it cannot, that says nothing about the machine you watch: the component keeps its status, no result is recorded and nobody is notified.

A server without IPv6 cannot reach a target that only has an IPv6 address. Such a check is down, for ping as well as for HTTP and TCP: give the target an IPv4 address too, or watch it from a [probe location](#probe-locations) that has IPv6.

- **Docker.** The image has the program and it works with Docker's defaults. Where it does not, for example because the containers run without `NET_RAW`, uncomment the `sysctls` lines in `compose.yaml`, under `app` as well as under `scheduler`, and run `docker compose up -d`.
- **Own server.** Install the package `iputils-ping` (Debian and Ubuntu) or `iputils` (most others). PHP must be allowed to start programs: `proc_open` may not be in `disable_functions`.
- **Shared hosting** usually does not allow ping. Use a TCP check instead, for example on port 443 or 22.

Many firewalls drop pings while the service behind them works. When you watch a service, check the service: HTTP or its TCP port.

## Checks from the command line

```bash
php artisan pharos:check                  # what the scheduler runs: every check that is due
php artisan pharos:check --force          # every enabled check, now
php artisan pharos:check web-01           # one component, by exact name
php artisan pharos:check 12 --json        # one component, by ID, as JSON
php artisan pharos:check --force --json   # every enabled check, as JSON
```

On Docker, put `docker compose exec -T -u www-data app` in front of it.

**One component is only measured.** Pharos asks once, from this server, and prints the answer. Nothing is written: no history, no status, no incident, no notification, and it does not count as a run of the scheduler or for Outside watch. So a script can ask as often as it likes. Probe locations are not asked. The name is matched exactly, on every status page that is not archived. When two components have the same name, use the ID: it is the number in the address of the edit form and in the API.

**Without a component** `--json` only changes what is printed. It is the normal run: it records results, changes statuses and sends notifications. `results` then holds the checks that ran, so without `--force` it can be empty.

| Exit code | With a component, or with `--json` |
|---|---|
| 0 | Everything that was asked is up |
| 1 | Something is down or could not be measured, or the run did not take place |
| 2 | The request is wrong: no such component, more than one with that name, or no check that is switched on |

The plain `pharos:check`, with or without `--force`, still ends with 0 when the run went through, whatever it found.

```json
{"up":false,"checked_at":"2026-12-22T09:30:00+00:00","error":null,"results":[{"component_id":12,"component":"web-01","page":"Northwind Hosting","type":"http","state":"down","latency_ms":184,"http_status":503,"message":"HTTP 503"}]}
```

Standard output holds that one line and nothing else. An error is in `error`, and on standard error as well. `up` is `null` when there is an error. `state` is `up`, `down` or `unknown`; unknown means that this server could not measure it, for example because it cannot send pings. `latency_ms`, `http_status` and `message` can be `null`. The target is never in it, because an address can hold a password or a token. New keys may be added later; these keep their name and meaning.

## Slow limit

A service that answers, but too slowly, is not healthy. Since 1.4.0 an HTTP or TCP check can carry a slow limit, and since 1.6.0 a ping check as well, on the average time of its answers. Open the component, and under **How it is checked** fill in:

| Field | Meaning |
|---|---|
| **Slow above (ms)** | An answer that takes longer than this counts as slow, not as down. Empty means no limit, which is how every check starts. |
| **Slow checks in a row** | How many slow answers in a row it takes. One slow answer changes nothing. Default 3. |
| **Then show** | The status the component gets: Degraded performance or Partial outage. |

What happens then:

- After that many slow answers in a row the component gets the chosen status and Pharos opens an incident, "*name* is responding slowly", with impact minor. It starts at the first slow answer, not at the one that made Pharos sure.
- The component stays there until three answers in a row are fast again. Then the incident closes by itself, at the first fast answer. One quick answer in between does not flip the page to green and back.
- The day shows as degraded in the uptime bar. It costs no uptime: the service answered.
- The response time chart on the component's edit screen draws the limit as a dashed line and colours the part above it.

**No extra requests.** The limit is judged on the response time that every check stores anyway. A check makes one request per interval, with or without a limit, and a slow answer is never asked again. Opening the chart makes no request either: it is drawn from the stored results. If the checked server limits connections per address, the limit changes nothing about that.

Things to know:

- The time is measured from the server Pharos runs on, and includes the DNS lookup, the TLS handshake and the whole answer. A slow route between Pharos and the service counts as slow. That is what the count in a row is for.
- The limit has to stay below the check's timeout (10 seconds), or a slow answer could only ever arrive as a failed one. The form refuses a higher value.
- With probe locations the majority still decides whether the service is up. Slow is judged on the response time this installation measured itself.
- During planned maintenance a slow answer opens nothing.
- If the service goes down during a slow spell, the outage gets its own incident. The slow one stays open until the answers are fast again.
- Taking the limit away, or deleting the component, closes an open slow incident with a line that says why.
- DNS and heartbeat checks have no limit.

## Private network targets

A check (HTTP, ping or TCP) or a notification destination on a private network turns the server into a scanner for its own LAN in the wrong hands: a TCP check answers which ports are open, a keyword check reads a page nobody outside can see. So since 1.2.0:

- An installation administrator may always save private targets (RFC 1918, carrier grade NAT and Tailscale, IPv6 unique local and the like).
- A page editor or page admin may only when **Settings → General → Let page editors check private network addresses** is on. It is off on a new installation. An installation updated from 1.1 has it on when one of its checks or destinations already reached a private address at the time of the update, so nothing stops working.
- The rule is applied when the target is saved and again on every run and delivery, so a name that later resolves to a private address gets no request. A target an installation administrator saved keeps working whatever the setting says; an editor who changes it takes that over. Remote probe locations receive the same decision from the hub with each job.
- This machine and link local (cloud metadata) stay refused for everyone.

Turning the setting off stops private checks and destinations that an editor saved. To keep one, open it and save it again as an installation administrator.

When the server sets `HTTP_PROXY` or `HTTPS_PROXY`, checks go through that proxy and the proxy looks up the address itself, so the protection against internal addresses then depends on the proxy.

## Probe locations

A page admin creates a location and selects which checks it may run. Download the credential file immediately; it can be downloaded once. On a separate Pharos installation, put its `PHAROS_PROBE_HUB` and `PHAROS_PROBE_TOKEN` values in the private `.env`, then schedule `php artisan pharos:probe-remote` every minute (or use the ordinary Pharos scheduler, which includes this command). Hub requests require HTTPS. An installation administrator may explicitly approve a private hub host using the existing internal-host allow list. Neither a page editor nor an API token can configure a hub URL.

`GET /api/v1/probe/jobs` fairly selects one due job from at most 100 assigned enabled checks and creates its two-minute identifier only when a worker is ready. Completed jobs rotate behind older due work; pending unexpired jobs are not duplicated. The native worker claims at most 20 jobs per run within a 50-second budget, with 6-second hub requests and the configured check timeout (at most 30 seconds). It reserves enough time for one worst-case check plus result delivery before each claim. Probe bodies are capped at 16 KiB before global JSON parsing; job responses at 256 KiB and result replies at 16 KiB during transfer. `POST /api/v1/probe/results` accepts only `job`, boolean `ok`, and optional bounded `latency_ms`. The server binds the job to its location and check, records the server receipt time, and consumes each identifier once. The location token has no authority over component CRUD, other pages or other checks. Removing or disabling a location revokes it. Credentials are bound to the issuing user and require that user’s current page-admin authority and a nonarchived owning page on every poll/result. Unpublished pages remain monitorable. Unattributable legacy locations are retained but disabled during migration; a page admin must recreate their credential. Fresh samples from revoked credentials cannot vote healthy.

The local probe counts as one location. With two remote locations, two healthy votes out of three mean healthy even when the third fails. Results older than twice the interval (minimum 120 seconds) are stale and do not vote. A strict majority of configured enabled locations is required; insufficient fresh results show Degraded performance without manufacturing healthy uptime or opening an outage incident. The administration location page shows stale/missing counts and each location's last connection. Results are retained two days; jobs are pruned after a day. Size each location for its aggregate check duration: a single every-minute worker can process only one 30-second check per run under the conservative reservation. For many slow checks, add independently scheduled workers using the same location credential (claims are serialized in the hub), increase check intervals so samples remain fresh, or split checks across locations. Fair rotation prevents starvation but cannot create throughput or guarantee every assignment meets its freshness deadline. Concurrent worker capacity at production scale has not been load tested.

A check with [request options](#request-options) needs Pharos 1.6 or later at the location too. The worker says what it can do in the header `Pharos-Probe-Features`. A location that does not say so never gets such a check, because it would send a plain GET and report a wrong result. It has no vote on that check then, and the location page says why. The same goes for a ping check and a location whose server cannot send pings. Whoever holds the credential of a location can read the jobs it gets, so header values only go to a location that an installation administrator added, or that was added by the person who saved those values. Both screens refuse a combination that could never run.

## Alertmanager and Grafana

Prometheus Alertmanager and Grafana alerting can set component status directly, like the Uptime Kuma receiver. Point a webhook receiver at `POST /api/v1/alertmanager` (Alertmanager webhook version 4) or `POST /api/v1/grafana` (Grafana unified alerting webhook contact point), and send a write API token of the page as `Authorization: Bearer <token>`. For another page use `/api/v1/pages/{slug}/alertmanager` with a token of that page. Both share the token check and rate limit (60 writes a minute) of the Kuma receiver, take a body of at most 256 KiB, and mark the component as reported from outside by that token.

Each alert names its component with the label `pharos_component`: the component id, or its exact name, on the page of the token. A firing alert with `severity="warning"` sets Partial outage, `severity="info"` Degraded performance, and `critical` or any other severity Major outage. A resolved alert sets Operational. When one notification carries several alerts for the same component, the worst one wins. Alerts without the label, for an unknown component, or for a component with its own enabled check change nothing and are listed under `ignored` in the JSON answer, with the reason. Like the Kuma receiver, these endpoints change status only; they do not open or close incidents.

## Web scheduler

Ordinary hosting cron remains preferred: `php artisan schedule:run` every minute. An installation administrator can enable the external fallback on Scheduler and backups after configuring a random token of at least 32 characters as `PHAROS_WEB_CRON_TOKEN` in the private environment. Both `POST /api/cron` and `GET /cron/run` accept an `Authorization: Bearer <credential>` header. URL-only cron services must support configuring that header. Query-string credentials are deliberately rejected because web servers and external services often retain URLs in access logs. The UI never displays the token. The fallback uses constant-time authentication, rate limits and a shared five-minute scheduler lock; scheduled jobs retain their existing overlap locks. Disable the fallback or rotate the environment token to revoke access.

## Outside watch

Pharos cannot report its own silence. When the server, the cron line or the scheduler container stops, nothing is checked any more and nothing is left to say so. Under **Installation → Outside watch** an installation administrator can give the scheduler an outside address to check in at. Whatever listens there expects a sign about every minute, and alerts you when the signs stop. Any heartbeat service works, and so does a heartbeat component on another Pharos.

After every check run (`php artisan pharos:check`) that finished, Pharos sends one GET request to the address: once per run, however many status pages there are. The request holds no version, domain, name or ID; its user agent is the word `Pharos`. A run that failed, or that was skipped because another one was still going, does not check in: that silence is the signal. The request goes out after the run has stored its results and released its lock, with a limit of five seconds for the request. A receiver that is down, slow or answers with an error never fails the run and is not reported as a failed check run. Redirects are not followed, and only a 2xx answer counts as checked in.

The screen shows when the last check in was, what the receiver answered and how long that took, and the menu entry gets a dot when a check in failed or the scheduler has gone quiet. **No recent run** means the scheduler has not finished a run in the last five minutes, so look there first. **Check in now** sends one straight away, at most six times a minute. The receiver cannot tell it from a run, so it starts counting again from there. **Turn off** stops the check ins; pause the watch at the other end first, or it reports that this server went quiet.

The makers of Pharos run such a service too, also called [Outside watch](https://pharosstatus.app/outside-watch): a paid service, included with Supported and Commercial. It also opens your status page from outside every minute and warns before its certificate expires. The screen offers it with its price; set `PHAROS_WATCH_ORDER_URL=` (empty) in `.env` to take that offer out. The address field stays and works with any service. With an address of ours the screen also shows how fast your page answered in the last 24 hours, as the watch measured it from outside. Pharos asks for those times when you open the screen, at most once a minute; asking does not count as a check in.

The address must use HTTPS and be on the public internet, and it is vetted and pinned again at every check in; the internal hosts list for single sign on opens nothing here. Anyone who knows the address can check in for you, so Pharos treats it as a secret: it is stored encrypted with APP_KEY, only installation administrators see it, the audit log records that it changed but not what it is, and it is never written to the server log. After APP_KEY changed, set the address again.

To watch one Pharos from another, add a component with a heartbeat check on the other installation and use its heartbeat URL here. The other installation needs a public HTTPS address of its own.

## Remote backups

Only installation administrators can add, run or remove destinations. S3 credentials and SFTP passwords are encrypted using Laravel's application key and never redisplayed, serialized or flashed after validation. S3 requires HTTPS, uses private objects and SigV4 authentication, and resolves/vets/pins the destination for every request including streamed reads. Redirects and TLS verification overrides are prohibited. For an intentionally private storage endpoint the administrator must select Allow this destination on a private network. Since 1.2.0 carrier grade NAT and Tailscale (100.64.0.0/10), benchmarking, the IETF block and multicast count as private too, and IPv4 inside NAT64 or 6to4 is judged as that IPv4 address; destinations that already used such an address were given the private network permission during the update. Loopback, this machine and metadata/link-local addresses remain prohibited. SFTP pins the vetted address and requires a complete verified SHA256 or SHA512 SSH host fingerprint (OpenSSH SHA256 form, raw or colon-delimited hexadecimal, and base64 are supported). Invalid or missing persisted fingerprints fail closed before a connection. Verify that fingerprint through a trusted channel; do not accept one from an untrusted first connection.

`php artisan pharos:backup-remote` runs daily at 02:45 through the normal scheduler; Back up now performs the same delivery. **Test** tries a destination without a backup: it connects, writes a 1 KB file named `pharos-test-….txt`, reads it back and removes it, and shows the outcome under the destination's name. For SQLite it uses the native SQLite online backup API and checks integrity, including data still in WAL. This requires PHP's sqlite3 and zip extensions. MySQL snapshots use the installed `mysqldump` with `--single-transaction --quick --no-tablespaces`, plus `--loose-skip-column-statistics --loose-set-gtid-purged=OFF`, which the MySQL client uses and MariaDB's client skips; the credentials travel through a temporary private config file and are removed afterward. The Docker image includes `mysqldump` from MySQL 8.4; on other hosts it must be installed, and a backup without it says so. Transactional database tables are required for a consistent MySQL dump. The MySQL path is tested with the Docker image against MySQL 8.4, with S3 and SFTP destinations and a restore of the dump. Application files, migrations and public uploads are included, and `.env` (APP_KEY) only when the archive is encrypted (see below); dependencies, git data, caches, sessions, logs and older backups are excluded. Each upload is downloaded and SHA256 checked. Verification downloads are capped while transferring at the exact local archive size (including chunked S3 responses), with a shared five-minute delivery budget; S3 requests have a 60-second cap and no automatic retry, while native SFTP operations have at most a 20-second socket timeout and byte/deadline callbacks. Invalid HTTPS endpoints containing userinfo or query/fragment data are rejected and never flashed into forms. Status records the last attempt, the last success and why the last attempt failed: mysqldump missing or its error, the SFTP server refusing the login, a host key that does not match the fingerprint, a destination that cannot be reached, or the error code of the storage. Anything else points at the server log, which has the whole error for every failure, with the destination's password or secret, the database password and the backup passphrase taken out. `pharos:backup-remote` prints the same reason per destination. Local temporary archives are deleted in all delivery paths. How long backups stay at the destination is a choice per destination, see **Keep** below.

**Back up now** shows where the backup is: making the archive, encrypting it (with a backup passphrase), uploading and checking the copy, with the megabytes of the last two. The archive and the encryption cannot say how far they are, so there the bar only moves. You can leave the page: the backup goes on, and a reopened page follows it again. Only one backup runs at a time.

For every destination the card shows:

- **Backups there** and **Together**: how many backups lie at the destination and how large they are. Pharos counts them there after every backup, by file name, so backups from older versions and files you removed yourself are taken into account. If several Pharos installs share one folder, all of them count. Without permission to list the folder or bucket the backup still works; only the count is missing.
- **The last 30 nights**: one bar per night, red when the nightly backup failed. Hover or tap a bar for its details.
- **History**: every backup of the last 90 days with its size, how long it took and the reason when it failed, and every other backup that lies at the destination. Pharos keeps this record since the update to 1.6. Of a backup from before that, one older than 90 days or one another Pharos made, it only knows the date and the size, which it reads at the destination after every backup. Removing the destination removes its record; the backups there stay.

**Keep** decides how long backups stay at a destination: 7, 14, 30 or 90 days, or everything. A new destination starts at 30 days; one from before 1.6 keeps everything until you choose. **Change** opens the choice, and you can change it as often as you like: nothing goes when you save, the next backup follows the new term. The line under the figures says what that is, such as how many go after the next backup, or when the oldest one does.

- Old backups go only after a new one has arrived and was checked. A failed backup removes nothing.
- The 7 newest always stay, however old they are.
- Pharos removes the backups it made since you chose a term. **Also clean up the backups that are there already** adds every older file in that folder named like a Pharos backup. Leave it off when another Pharos uses the same folder: the file names do not say which installation made them. Backups on record with another destination of the same Pharos stay out of it.
- The user or key needs the right to delete files. Without it the backup still counts, and the card says that old ones could not be removed.
- At most 200 old backups go at a time; the rest follows after the next backup.

### Fallback copy of the public pages

A self-hosted status page goes down with its server. Under **Settings → General → Fallback copy** an installation administrator can switch on **Keep a copy of the public page elsewhere** and pick one of the remote backup destinations. Every minute (`php artisan pharos:fallback-copy`, also usable by hand, `--force` uploads every page again) each published page is rendered through the normal public page and saved as one static HTML file: `index.html` for the default page and `status/{slug}/index.html` for the others, at the root of the destination. Stylesheets and images are inlined, scripts, forms and web fonts are left out, so the file makes no requests and sets no cookies. Links, such as those to incidents, point at the live site. A line at the top says `Saved copy · <time> · this server may be unreachable`, and a `noindex` tag keeps it out of search engines.

A page is uploaded only when what it says changed (a hash per page is kept in the settings), so a quiet page is not sent every minute; the minute the page shows as "checked at" is not counted as a change. The settings card shows the destination, the time and size of the last copy, and the last error; failures are logged by type only and never stop the scheduler. On S3 the object is written private: let a bucket policy or website configuration decide who reads it. Over SFTP the copy is written world readable (0644, folders 0755) so a web server on that host can serve it.

Because that place is meant to be readable by anyone, **backups never go to the destination chosen for the fallback copy**, also while the copy is switched off: the nightly `pharos:backup-remote` reports it as skipped (not failed), **Back up now** is refused, and its card on Scheduler and backups says "Used for the fallback copy. Backups do not go here." Choose no destination on the settings card to let backups go there again. When it is your only destination, saving the settings warns that no backups go anywhere else. Copies of pages that are later unpublished stay at the destination until you remove them.

### Backup passphrase

On **Scheduler and backups** an installation administrator can set a **backup passphrase** (at least 12 characters). With one, every remote archive is encrypted before upload and named `pharos-….zip.enc`:

- The key is derived from the passphrase with Argon2id (libsodium `crypto_pwhash`, three passes over 64 MiB, a random 16 byte salt); the archive is encrypted in 1 MiB chunks with libsodium secretstream (XChaCha20 Poly1305), so changed, reordered, cut or extended files are refused. A small header holds the format version, the Argon2id cost and the salt, and is authenticated with every chunk.
- Encrypted archives include `.env` with APP_KEY, so one archive is a complete restore. A Docker install has no `.env` inside its container; there the archive holds a `.env` with only APP_KEY (and APP_PREVIOUS_KEYS when set). Put that key in the `.env` next to `compose.yaml` before the first start of the new container, and keep a copy of your compose file and its other settings yourself.
- The passphrase is stored on the server encrypted with APP_KEY, because the nightly upload runs without anyone to type it. That protects the bucket, not the server. Keep a copy of the passphrase somewhere else: without it an archive cannot be opened, and nobody can recover it for you.
- If the stored passphrase can no longer be read (APP_KEY changed), the backup stops with an error instead of uploading an unencrypted archive. Set it again.

Without a passphrase the archive is a plain zip and **leaves `.env` out**, so whoever reads the bucket does not get APP_KEY. The screen then warns to keep APP_KEY somewhere else: without it the encrypted fields in a restored database (two factor secrets, mail and backup credentials) cannot be read.

Open an encrypted archive on any machine with Pharos and PHP sodium (no database needed):

```
php artisan pharos:backup:decrypt pharos-20261120-024500-0123456789abcdef.zip.enc [--out=restore.zip]
```

It asks for the passphrase, refuses to overwrite a file, and writes nothing when the passphrase is wrong or the file is damaged. Archives made before a passphrase was set, or after it was removed, stay plain zips. Local backups made by the updater (Updates screen) are unchanged.

The archive contains account data and credentials: keep storage private. To restore, stop writes, decrypt the archive if it ends in `.enc`, restore files and `.env` (from the archive, or from your own copy when the archive has none), restore `database/database.sqlite` or import `database/database.sql` (the snapshot leaves out cache locks, so the lock of the backup that made it does not block backups after a restore), reinstall dependencies from `composer.lock`, create writable storage/cache directories and restart the scheduler. Shared-hosting installations with a separate public directory back up the actual configured public_path under one public/ archive prefix; stale base/public files are excluded. BACKUP-LAYOUT.json records the source mapping. Restore public/ into the current configured document root, not blindly into the application tree, and adjust .pharos-public if moving hosts. No storage symlink is needed: Pharos serves uploads itself. Public .env files and symlinks are excluded. Preserve the original APP_KEY; it decrypts stored destination credentials and TOTP secrets.

## Passkeys

Registration, list, renaming and password-confirmed removal are available on Your profile. Sign in with a passkey uses a discoverable credential, so it does not ask for an email or disclose whether an account exists. Registration requires the current account password. Device verification and user presence are required; the maintained `lbuchs/webauthn` library checks challenge, RP hash, origin, signatures and signature counters. Pharos additionally checks the exact configured origin (including scheme/port), rejects cross-origin ceremonies, binds the returned user handle to the credential's account and atomically consumes an expiring database challenge. Existing enabled TOTP remains a separate required sign-in step; passkeys do not satisfy or disable an administrator's TOTP enrollment requirement.

Configure `PHAROS_WEBAUTHN_ORIGIN` to the exact administrator HTTPS origin, defaulting to APP_URL. RP ID is its hostname. HTTPS with a hostname is required outside localhost. IP origins are not valid WebAuthn RP IDs (W3C §5.1.3/§5.1.4 allow only the domain form of host); an HTTPS IP address alone is insufficient. An installation reached over plain HTTP or by IP address keeps password sign in, but cannot register or use passkeys: give the administrator origin an HTTPS hostname with a trusted certificate, for example `https://status.example.com`, and set APP_URL to that administrator origin because central administration deliberately rejects other hosts. A Chromium insecure-origin-as-secure override alone does not bypass the server's HTTPS origin verification. Changing the RP hostname requires registering credentials for the new RP. Backup your existing account recovery path before removing a device.

## Primary dependency references

- [WebAuthn verifier and API](https://github.com/lbuchs/WebAuthn)
- [W3C registration and assertion requirements](https://www.w3.org/TR/webauthn-3/)
- [Flysystem SFTP v3 adapter](https://flysystem.thephpleague.com/docs/adapter/sftp-v3/)
- [Flysystem S3 v3 adapter](https://flysystem.thephpleague.com/docs/adapter/aws-s3-v3/)

Added direct dependencies: lbuchs/webauthn 2.2.0, league/flysystem-aws-s3-v3 3.35.3, league/flysystem-sftp-v3 3.36.0. Release 1.5 adds bacon/bacon-qr-code 3.1.1 (BSD 2 clause) for the two factor QR code, drawn on the server. Existing dependency versions were preserved. All support the project's PHP 8.3 requirement.
