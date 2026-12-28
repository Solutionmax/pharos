# Changelog

All notable changes to Pharos. The format follows [Keep a Changelog](https://keepachangelog.com/);
versions follow [SemVer](https://semver.org/). The signed manifest at
`https://pharosstatus.app/releases/latest.json` points at the newest published release.

## [Unreleased]

## [1.6.0] — 2026-12-28

### Security
- **masterminds/html5 2.15.1**, the HTML parser behind the PDF of the monthly report. It fixes an advisory about HTML with very deeply nested tags, which takes so long to write out that it can keep a server busy (PKSA-bhsb-cczp-5nys, medium). Pharos gives this library only its own report: the layout has a fixed depth and every name in it is escaped, so a visitor cannot feed it such HTML. Two more advisories in this library, about reading deeply nested tags (PKSA-7dv8-vm1j-5q8t, high) and misread closing tags (PKSA-6wck-thwd-6py1, medium), do not reach Pharos.
- **Four more libraries with a fix for something Pharos does not use or already stops:** egulias/email-validator 4.0.7 (PKSA-q5t3-8g8c-p7t9 and PKSA-vkg8-98zx-4wms, high), league/commonmark 2.12.0 (PKSA-xfng-ksst-nh51, medium), nesbot/carbon 3.17.0 (PKSA-b3p7-s4gx-q5h5, medium, and PKSA-nd2j-dhbc-377c, low) and nette/utils 4.1.7 (PKSA-n1cr-865k-z8y6, low). What each one means for Pharos is on [pharosstatus.app/security](https://pharosstatus.app/security).
- **es-toolkit 1.54.0**, part of an optional terminal tool for developers. It fixes CVE-2026-144776 (high); neither the release zip nor the Docker image installs it.

### Added
- **Maintenance can repeat.** The form for scheduled maintenance has a **Repeat** choice: every week or every month. **Which weeks** makes that every week, every 2 or every 4 weeks; a month can go by the date, by the second Tuesday for example, or by the last one. It lists the next windows, and any of them can be skipped. The clock time stays the same when summer time starts or ends. In the list you can skip the next window, put it back or stop repeating, and saving a change asks whether it is for that window only or for all later ones too. Visitors, the feed and the API see the next window only, with "Repeats every week"; every window is announced once. The API has a new read only field `repeat` on maintenance. Windows you scheduled before do not change.
- **The status page as JSON.** `/status.json` gives scripts and other websites the whole page in one answer without a token: the overall status, every group and component with its status and since when, open incidents with their latest update, and maintenance that runs or comes next. It holds only what a visitor sees, the status words never change with the language and times are in UTC. A private page answers with its key only. See [docs/public-features.md](docs/public-features.md#status-as-json).
- **Text messages for subscribers.** One text when a public incident is reported and one when it is resolved, through your own Twilio account, per status page. Under **Subscribers**, **Text message** you choose who gets them: people you add yourself in groups (the default, and visitors see nothing of it), or everyone who signs up on the page with a code by text. A text is always a single segment, numbers are stored encrypted and only their last four digits are shown, and a monthly limit (500 to start with) keeps the bill in hand. Off until you set it up; part of the Supported plan. Tested against a simulated Twilio, not yet with a live account, so try it with your own number first. See [docs/text-messages.md](docs/text-messages.md).
- **Request options for HTTP checks.** A check can now send HEAD, POST or PUT instead of GET, with your own headers and a body, and you choose which status codes count as up: add 401 for a page behind a login, or 301 to check a redirect itself. Header values are stored encrypted, never shown again, and never sent along with a redirect to another host. **Try it now** runs the check once with what is filled in, without saving it. Existing checks keep doing exactly what they did. A probe location needs Pharos 1.6 as well to run a check with these options; until then it is left out of the vote on that check, and the location page says so.
- **Ping checks.** For a machine without a web page or a port to ask: fill in a host name or an IP address, and Pharos sends 3 pings each time. One answer is enough to count as up. The form says whether this server can send pings. When it cannot, as on most shared hosting, no component is marked down for it. The Docker image now has the ping program, and `compose.yaml` shows two lines for a host that does not allow it. A probe location that cannot ping is left out of the vote on that check.
- **Checks from the command line.** `php artisan pharos:check web-01` measures one component, by name or ID, and `--json` prints the results for your own scripts and monitoring. The exit code says it as well: 0 is up, 1 is down, 2 is a request that cannot work. Asking for one component writes nothing: no history, no alerts, and the scheduler is not counted as running because of it. Without these options the command does what it did.
- **Follow a remote backup, and see what is there.** **Back up now** on **Scheduler and backups** shows the step it is at and how many megabytes are over; you can leave the page while it goes on. Every destination shows how many backups lie there and how large they are together, the last 30 nights at a glance, and a history with size, duration and the reason of a failure. Your older backups are in it as well, with their date and size, once the first backup after this update is in.
- **Choose how long remote backups stay.** Per destination 7, 14, 30 or 90 days, or everything. Old ones go only after a new backup has arrived and was checked, and the 7 newest always stay. The card says what goes and when, and **Change** sets another term. An existing destination keeps everything until you choose; a new one starts at 30 days. Backups that were there already go only when you tick the box for it.
- **See how fast your page answers from outside.** With our Outside watch the screen of that name shows the response time of the last 24 hours, measured every minute by the watch.

### Changed
- **New incident and maintenance mails.** Each mail opens with a coloured head that says where things stand, such as "We are investigating" or "Resolved after 15 min". Under it are the course of the incident as a line, the newest message, what it affects, a button to the incident itself and up to five earlier messages. Maintenance shows when it is and how long it takes. Below the mail it says why it came and which time zone its times are in. Wording of your own from the Brand pack stays as you saved it and gets the new frame; resetting a template gives you the new default, and the new tags `{headline}`, `{timeline}` and `{earlier}` work in your own wording as well.
- **The preferences page of a subscriber is easier to use.** Choose every service or only some, with services under their group, and see what arrives and when. The page says how many services you follow before you save, and it works on a phone, in dark mode and without JavaScript.
- **Expected HTTP text on a check that opens a private page.** On a private address an installation administrator approved, a page editor can no longer change the text the check looks for: one yes or no after another would read a page they cannot open. They can still clear it, and administrators can change it.
- **The Channels card under Subscribers says less.** A row says what subscribers get and whether it is on or off.
- **Reports has its own icon** in the menu. It shared the document with the audit log.
- **Outside watch has its own screen**, under **Installation**; it was a card on Scheduler and backups. An address you saved keeps working. The menu entry gets a dot when a check in failed or the scheduler has gone quiet. The makers of Pharos offer such a service too (paid, included with Supported and Commercial), and the screen and Branding say so with the price; `PHAROS_WATCH_ORDER_URL=` in `.env` takes that out. Any other heartbeat service keeps working just as well.

### Fixed
- **A remote backup no longer fails now and then on an SQLite install.** A file SQLite keeps for the length of one write could be packed and be gone before the archive was closed. When an archive cannot be made, such as without `mysqldump`, the screen now names the reason; it pointed at the log.
- **Your own time zone also counts on Scheduler and backups, Locations and Outside watch.** These screens showed the time of the installation.
- **No false outages after Pharos itself was away.** When the server or the scheduler had been off for a while, jobs that call in, servers with an agent and their containers could turn red as soon as it came back: nobody had been able to report. They now get their normal time to report again first. An outage that was already open stays open, and a scheduler that runs every five minutes works as before.
- **Pharos installs on MariaDB before 10.10 again**, such as the 10.5 and 10.6 many hosts run. Setting up the database stopped at "Invalid default value for 'ends_at'" since 0.7. On an install that began on such a version, the start of an incident also moved with every later change to it; that stops with this update.
- **On MySQL and MariaDB the order of services no longer changes by itself.** Services that share a position, as new ones do, could stand in another order from one visit to the next, on the status page and in the admin. They now stand in the order they were made, and so does maintenance that starts at the same moment.
- **Remote backups work with `DB_CONNECTION=mariadb`.** They stopped at an unsupported database. The web installer writes `mysql` for both, and that always worked.
- **Installing the server agent on systemd no longer starts with a failed run.** The first report and the timer went out at the same moment, and Pharos stores one report of a server at a time.
- **New times for announced maintenance are announced again,** to subscribers and destinations, as the form already said. Nothing went out.
- **No more failed task in the log every hour.** The daily version signal has nothing to send in most hours, and Laravel wrote that down as `Scheduled command [] failed with exit code [1]`. Nothing was wrong; the line is gone.
- **An outage is no longer hidden by planned work.** With one component under maintenance and another down, `/status.json`, the widget, group badges and the Overview said Under maintenance, and so did the headline of the page as long as no incident was reported. The worst trouble now counts first. The same goes for an incident with both in it, and for the status a component goes back to when one of several incidents is solved.
- **Get notified keeps the services you choose.** All services stayed ticked while you picked some, and then you were subscribed to all of them. Picking a service now unticks it. The window also fits on a phone and closes with Escape or a click beside it.
- **Unsubscribed stays unsubscribed.** The link in a confirmation mail works for 24 hours, and opening it again after leaving, as mail scanners do, signed the address up once more. Only a link from after that moment does so now.
- **An encrypted remote backup of a Docker install holds APP_KEY.** The screen said so, but a container has no `.env` file, so the key was missing and the encrypted fields (two factor secrets, mail and backup credentials) could not be read after a restore without your own copy of it. The archive now carries the key itself. **Make a new backup after this update.**
- **"Checked at" is when the checks last ran.** It was the time the page was drawn, so it kept running when nothing was checked any more.
- **Tapping a day in the chart shows what happened that day,** as the hint under it already said.
- **Changing your email address asks for your password.** An open session was enough to move an account to another address.
- **Times name their offset.** The page of an incident says which one its times are in, and the status page names both when its log goes back past a change of the clocks.
- **A service without components stays off the public API and badges,** as it does on the page.
- **A failed backup or test, and the limit on status pages, show as an error.** They came up under Saved.
- **An SFTP folder that does not exist or cannot be written to is named as the reason** a backup failed.
- **German and Dutch address you one way.** German mixed du and Sie, Dutch je and u. The upload hints under Branding and the access of an API token are translated now, and small grey text on the sign in page and the incident strip is easier to read.
- **A search or tab address with a list in it** (`?q[]=`) no longer ends in an error page in the admin.

## [1.5.7] — 2026-12-22

### Security
- **league/commonmark 2.11.1**, the library that turns the Markdown of incident messages, postmortems and email templates into HTML. It fixes one advisory (PKSA-pfdn-kcbw-n4m7, medium): the limit on filled in table cells counted per table instead of per text, so a short text with many small tables could use up the memory PHP is allowed to use, and the status page or incident page that shows it failed with a memory error. It concerns installs where other people have an Editor or Page admin account, or a write API token. Visitors cannot send Markdown to Pharos, and the flaw does not expose data or run code. Updating is recommended.

### Added
- **The end of security support is in the admin.** Updates says how long Pharos receives security fixes (until at least December 2032). Once that date has passed, every admin screen says so in an amber notice that each person can hide. The date comes with the signed release information Pharos already fetches every hour, so nothing new is sent or asked.
- **Outside watch.** Pharos cannot tell anyone that its own server or scheduler stopped. Under **Scheduler and backups** an installation administrator can now give the scheduler an outside address: after every check run Pharos sends it one GET request, and a heartbeat service there can alert you when the requests stop. Any heartbeat service works. The request holds no version, domain or ID, the address must be public and use HTTPS, and it is stored encrypted. The card shows the last check in and has a **Check in now** button. Off until an address is saved.

### Changed
- **The monthly report in the admin is easier to read.** Services stand under their group, a service says how many incidents began that month, and a click on its row opens it. Two arrows step through the months and a picked month opens by itself. A new figure, **Measured**, says how much of the month was measured. The columns Up and Coverage left the page; they are still in the CSV.
- **Scheduler and backups has its own icon** in the menu. It shared the gear with Settings.

### Fixed
- **Appearance, Layout: the live preview no longer covers the settings.** Since 1.5.5 the headline styles were too wide for their column, so Line and Core disappeared under the preview.
- **Branding calls the mark by its name.** Three texts still spoke of the lighthouse Pharos had before 1.0, and seven texts on that screen were always in English.
- **An update on a bad connection gives up sooner.** The attempts of one download now share twenty minutes, where each could take an hour and kept the update lock all that time. What a killed update left in `storage/app` is cleared by the next one.
- **Overview and Settings wait less often for a registration server that does not answer:** once an hour instead of every ten minutes.

## [1.5.6] — 2026-12-21

### Security
- **phpseclib 3.0.60**, the SSH library Pharos uses for SFTP backup destinations. It fixes 13 advisories; seven of them reach installs with an SFTP destination under **Remote backups** or with the fallback copy pointed at one, two of those rated high. Installs without an SFTP destination are not affected. Updating is recommended.
  - The SFTP server, or someone on the network path, could present an oversized RSA or DSA host key that ties up the CPU for seconds to minutes before Pharos compares the pinned fingerprint (PKSA-n28x-2d63-y9w8, high).
  - A hostile SFTP server could send data on an SSH agent channel that was never opened and abort the transfer with a PHP error, so the backup or copy was recorded as failed (PKSA-wjtf-vg87-7581, high). Pharos uses no SSH agent, so no keys were exposed.
  - Packets that arrived before the key exchange could later be handled as if they came over the encrypted connection, such as a false login success, when the server does not use strict key exchange (PKSA-xyp7-8jsb-snn4).
  - One small compressed packet could fill the memory of the backup, the copy run or the **Test** request (PKSA-tkst-59hc-x22x).
  - A bad AES-GCM authentication tag could crash the backup (PKSA-s4gf-fjby-xh2x), and crafted data could stall it in a slow regular expression (PKSA-xks1-43v4-4r48).
  - Ed25519 point addition could give the same result for two different points in the SSH handshake with a server that signs with an Ed25519 host key (PKSA-2s18-zh62-vrhg, low). Pharos checks its own licence and update signatures with PHP's sodium extension, not with phpseclib.

  The other six concern parts of phpseclib that Pharos does not use: X.509 certificates, the ASN.1 decoder, SSH agent forwarding, Poly1305 outside ChaCha20 and `SFTP::get()` with a file name from the server. Every advisory and what it means for Pharos is on [pharosstatus.app/security](https://pharosstatus.app/security).
- **Vite 8.3.7**, a development tool in the source repository. It fixes CVE-2026-140097 (critical) in the Vite development server, which only runs on a developer's machine; nothing of Vite ships in an install.

## [1.5.5] — 2026-12-18

### Security
- **Guzzle 7.19.1**, the HTTP client Pharos uses for checks, webhooks and updates. It fixes one advisory (PKSA-m2sm-vwsc-j9wy): on PHP servers such as RoadRunner or Laravel Octane a visitor's `Proxy` header could choose the proxy for outgoing requests. Pharos runs under Apache, PHP-FPM, CGI or LiteSpeed and is not affected; the update keeps the audit clean.
- Checks never reach the cloud metadata services outside the link local range either (Alibaba, Oracle, AWS over IPv6 and the Azure wireserver), not even from a check that may reach the local network.

### Added
- The **Updates** screen links to [pharosstatus.app/security](https://pharosstatus.app/security), where every advisory and what it means for Pharos is listed. `PHAROS_SECURITY_URL` changes or (empty) hides the link.
- **Register an install to hear about security updates by email, if you want to.** The last step of the installer, the checklist on the **Overview** and **Settings › General** offer it, and all three show the same state. It sends the address of the status page, an email address and the version number to pharosstatus.app when an administrator presses **Register**, and counts once the link in the confirmation email was opened; your own mail server is not needed for it. We write about security updates and nothing else, every email has an unsubscribe link, and **Remove registration** deletes it from our side right away. Pharos works exactly the same without it. The daily heartbeat stays anonymous and is not linked to it. `PHAROS_REGISTER_URL=` (empty) takes it out of the admin.

### Changed
- **HTTP checks follow redirects, up to five.** Before, any 3xx answer counted as up, so a site that only sent visitors elsewhere stayed green. Now the last answer counts and must be a 2xx; the check history shows where a redirect ended. Every address along the way passes the same safety check as the first one: no redirect reaches this machine, the cloud metadata address, or a private network from a public site. A loop or more than five redirects is down, and the whole chain shares the check's timeout. With an https address along the way, the certificate that expires first is the one Pharos warns about.
- **The daily heartbeat says a little more, still nothing that tells installs apart.** Next to the version it now sends how Pharos was installed (Docker, zip, installer or Dokploy), its age since the first account (under a week, a month, three months, or longer) and its size (up to 5, up to 20, or more components). Each is one word from a short list and is counted on its own; no domain, no ID, no address. It stays off with the update check under **Settings › General**, and `PHAROS_HEARTBEAT_URL=` (empty) still turns off only the heartbeat. The installers and the Dokploy template name their type with `PHAROS_INSTALL_TYPE`.
- **Pharos has its own address: [pharosstatus.app](https://pharosstatus.app).** The update check, the downloads, the docs and the buy links use it from this release on. The update moves those links in your `.env` when they still point at pharos.solutionmax.net; an address you set yourself stays. The old address keeps working for every release, so an install that does not update carries on as before.

### Fixed
- **A slow connection no longer breaks an update.** Pharos gave the download two minutes in all; now only standing still counts as a failure. A download that stalls or drops starts over, three times in all, the screen shows the megabytes, and when it still fails it says why and that nothing was installed. When a proxy in front of Pharos stops waiting, the screen keeps following the update instead of calling it failed.
- **Texts that stayed English or read like loose words now read as sentences in all seven languages:** the questions before something is deleted, resolved or installed, the steps of an update, backup or rollback, the summary on the **Overview**, the licence term, the impact of an incident, the unsubscribe page your visitors see, and the rest of the admin: profile, settings, page mail, the audit log, the Updates screen, the test mail and the messages after saving. The screen that asks for a sign in code is in the language of its account.
- The monthly report and the preferences of a subscriber list services in the order of the status page.
- A service whose uptime is switched off on the status page no longer shows in the public monthly report or its downloads. The report in the admin still has it.
- The question before a mail template is reset names the template on screen; it always named the last one in the list.
- Importing from Cachet shows Services, Components, Incidents and Subscribers instead of raw field names.
- Status badges are rounded on both sides.
- The settings for mail are called **Central mail** everywhere.
- On Docker, the warning that nothing is being checked points at the scheduler container and `docker compose ps` instead of a cron line.
- **Docker: checks no longer pause for up to ten minutes after an update or a restart.** A scheduler stopped in the middle of a check left that check's lock behind, so the admin said nothing was being checked until the lock ran out. The scheduler container now clears old locks when it starts.
- **The export of webhook subscribers names only the host of each address.** The rest of an address can carry the receiver's token, and an export gets passed around. The file now has the columns `host`, `status` (active, failing or paused), `paused_at` and `subscribed_at`, and lists paused webhooks too.
- In the **Line** headline the label of now no longer runs into the label of planned work on a screen around 800 to 1000 pixels wide.
- With the **Services list** switched off, the headline names no service either: **Core** gives way to the classic headline, and **Horizon** draws its line without the name of the service it measures.

## [1.5.4] — 2026-12-16

### Security
- **Symfony 7.4.27** for the request, mail, routing and error handling parts Laravel builds on. It fixes 24 advisories; seven of them reach Pharos, four rated high. Updating is required.
  - A crafted upload request could make Pharos tell whether a file exists on the server, or open an FTP connection to a host the sender chose (CVE-2026-149603). Pharos never read such a file.
  - Three ways a mail header could make sending a mail slow or use a lot of memory (CVE-2026-149604, CVE-2026-149605, CVE-2026-149606). The text Pharos puts in its mail headers is far too short to set them off; the update closes them all the same.
  - An account address with angle brackets in its quoted part could send invitation and password reset mails to another domain (CVE-2026-149607).
  - Behind a proxy that adds the forwarded header as a separate line, with `TRUSTED_PROXIES` set, a client could choose the IP address that the sign in limits and the audit log see (CVE-2026-149622).
  - Mail over SMTP gets the fix for bare line feeds (CVE-2026-149610); Pharos mail never contains one.

  The other 17 concern parts of Symfony that Pharos does not use. Every advisory and what it means for Pharos is on [pharosstatus.app/security](https://pharosstatus.app/security).

## [1.5.3] — 2026-12-14

### Added
- **French, Portuguese (Brazil) and Italian.** The admin, the public pages, the mails, the PDF report and the dates now come in seven languages. Each account picks its own under **Profile**, and each status page under **Appearance › Layout**.
- **Headline styles.** Under **Appearance › Layout** each status page picks how its headline looks, next to the switch for the overall status banner:
  - **Classic** is the headline as before.
  - **Line** draws the past 12 hours as one line that runs into now, coloured where something happened, with the next planned maintenance after it.
  - **Horizon** shows the response time of the past 24 hours under the headline, coloured from the moment an incident or maintenance began. It needs a service that shows its response time; without one the page shows Classic.
  - **Core** draws a line from the status to every service and group, each with its state, and the next planned maintenance as the last one.

  The live preview has **Operational**, **Incident** and **Maintenance** buttons that show the headline with an example, which is never saved and never reaches subscribers. Every style keeps working with the 30 second refresh, on a phone and with reduced motion.

### Security
- Laravel 12.77.0, which fixes [GHSA-4829-mfp9-g3rr](https://github.com/advisories/GHSA-4829-mfp9-g3rr). Pharos does not pass user input to the helpers it affects; the update closes it all the same.
- masterminds/html5 2.13.0, used to read the HTML of the monthly report PDF, which fixes two parser advisories.

### Changed
- Laravel Sanctum 4.5, Laravel Tinker 3.2, the AWS SDK for S3 backups and a few smaller libraries are on their latest release. None of these updates is a security fix.

### Fixed
- Docker containers no longer show as "no longer on its server" when Docker on the server answers too slowly for one report, for example during a backup. A container keeps its last known state until Docker has been silent as long as "No report for" allows; after that it goes down as "Docker on its server does not answer".

## [1.5.2] — 2026-12-09

### Changed
- **The web installer has a new look** that matches the admin: the steps in a sidebar with a line that fills as you go, the server check as one list with a count at the top, failing checks first with the fix for your control panel right below them, and the download, the database and the cron line with live progress. It follows your light or dark setting, works on a phone, keeps working without JavaScript and moves less when your system asks for reduced motion. What it does is unchanged.

### Fixed
- Web installer: the cron line no longer runs off the edge of the page, and the sidebar no longer stops halfway down on long steps.

## [1.5.1] — 2026-12-09

### Added
- **Docker: Install on the Updates screen updates the container too**, through the new `updater` service in `compose.yaml`. Install checks the signed manifest, copies the database to `storage/app/backups` and hands the release number to the updater, which sets `PHAROS_VERSION` in `.env`, pulls `ghcr.io/solutionmax/pharos:<version>` and restarts the app and the scheduler. When the new release does not turn healthy within three minutes it starts the old one again, and the Updates screen says why. `pharos:update` inside the container asks the updater the same way. The updater holds the Docker socket, so it takes nothing from the app but a plain version number newer than the one that runs, and pulls no other image; the README says how to leave it out. See [docs/updates.md](docs/updates.md).
- **One step for an existing Docker install**: take the new `compose.yaml` once (run the installer again, `git pull`, or download it), then `docker compose pull && docker compose up -d`. Until then the Updates screen shows that step and the command to update by hand, as before.

## [1.5.0] — 2026-12-09

### Added
- A published postmortem now shows in the incident log on the status page, folded under the messages, with a Postmortem label next to Resolved that opens it. Incident titles carry an arrow, so it is clear they lead to the incident page.
- **Private status pages**, with the Supported plan and up. Switch on **Private page** on a status page and give it a password: the page, its incidents and history, the reports, the RSS feed, the badges and widget, the public API and the subscribe form then open only for people who have it. A visitor types the password once on a lock screen that names nothing of the page, and is remembered for 30 days, a day or until the browser closes. The feed, badges and widget take the page's key instead, listed under **Reports › Share your status**. Admins who are signed in open the page without the password, and a violet **Private** badge marks the page in **Status pages** and the page picker. With a private default page the sign in screens of the admin show none of its name, logo or favicon. See [docs/private-pages.md](docs/private-pages.md).
- **Webhook subscribers.** Besides email, a visitor can subscribe their own system with an `https://` address. Pharos confirms it with a signed test call that the receiver answers with a code, then posts every public incident update, maintenance announcement and sent postmortem to it in the Generic JSON format, signed with that subscriber's own secret. Calls go only to public addresses and follow no redirects; an address that fails 10 times in a row is paused until an admin resumes it. **Subscribers** has a **Channels** card to switch email and webhooks on and off; webhooks start off. See [docs/subscribers.md](docs/subscribers.md#webhook-subscribers).
- **Server agent.** A server can be a component of its own. A small Linux agent, installed with one line from the component's edit screen, sends CPU, memory, disks and temperature once a minute; Pharos never connects to the server, so nothing has to be open on it. Each measure has a Degraded and an Outage limit, and after a number of minutes above one Pharos changes the status and can open an incident by itself; a server that stops reporting counts as down. The edit screen has a chart per measure for 24 hours, 7 days and 30 days, the Components screen a strip per server, and the public page can show the numbers (off by default). The line with the key is shown once, when the key is made. Free in every plan. See [docs/server-agent.md](docs/server-agent.md).
- Server agent: with **Show the numbers on the public page** ticked, a server shows its CPU and RAM of the last 24 hours as two lines instead of 90 days of uptime bars, with the numbers of now beside them. Point at the chart, or use the arrow keys, to read any five minutes.
- **Docker containers.** Where Docker runs, the agent also reports the containers. Tick the ones that should be components: a stopped container is an outage, a restarting or unhealthy one is degraded. A new container never becomes a component by itself.
- **Pages pack**: three extra status pages, bought once, on top of any plan with a limit on pages, and kept when a yearly plan ends. It is ordered from **Appearance › Branding**, and from **Status pages** when the limit is reached, in the same window as the plans. `pharos:license:sign` takes `--extra-pages` for a key signed by hand.
- Pushover destinations show the Pushover logo.
- **Updates** shows a small badge under the installed version: Pharos is open source, with a link to star it on GitHub.
- With the Brand pack the monthly report PDF carries your logo at the top of every page, the light one from **Appearance › Branding**. Without a key, or without an uploaded logo, the name of the status page stands there. A PNG or WebP logo is drawn with PHP's GD extension, which the Docker image now includes. On a server whose PHP has no GD the name stands there instead; a JPEG logo works everywhere.
- **Test** on every backup destination: Pharos connects, writes a 1 KB file, reads it back and removes it, without making a backup. The result stays under the name of the destination: when, how long it took, or why it failed.
- **Log an incident after the fact.** A new incident with status **Resolved** gets a **Resolved at** time, so the history shows how long it really lasted, and **Log only** keeps it from subscribers, webhooks and destinations. Its components keep their current status; the history keeps what the incident hit.
- Setting up two factor shows a **QR code** to scan, drawn on the server itself; the key and the link to type by hand are folded away under **Enter the key by hand**. New recovery codes can be copied at once, downloaded as a text file with the account and the date, or printed on their own.
- A passkey can be **renamed** on Your profile, without the password; removing one still asks for it.

### Changed
- Sign out is an icon next to your name at the foot of the menu, one row instead of two.
- The component edit screen shows only the fields of the chosen source. An **Uptime Kuma** or **API** component shows the address that sets its status, with the step in Kuma or the call to make, in place of a target and limits that did nothing there. A heartbeat keeps its interval, an HTTP check no longer shows the DNS fields, and a TCP check no longer shows the expected text.
- The colour of an incident mail follows its status: **Monitoring** is blue and **Resolved** green; while an incident is investigated or identified, a major outage is red and anything else orange. A red "Monitoring" read as a step back.
- The tick under a postmortem reads **Send it once to subscribers**, because webhook subscribers receive it too.
- A new passkey carries the name from **Branding → Name**, so a password manager files it under your name instead of "Pharos". Passkeys added before keep their name and keep working.
- The monthly report PDF has a new design in the style of the **Reports** screen: the month as four figures (uptime, downtime, services and incidents), then per service its uptime, a strip with one cell per day and the columns written as time (`1 h 27 min`) instead of seconds. The exact seconds stay in the CSV. A visitor's copy counts only the public incidents.

### Fixed
- An update or a roll back no longer stops halfway on a file in `bootstrap/cache` that the web user cannot replace, as after a cron job that ran as root. The release leaves that folder to the installation, and before anything is copied Pharos checks that it can replace every file; if it cannot, it names the files and installs nothing. The README now shows the cron line for the web user.
- A change that holds a list, such as the access of a page, reads as text on the **Audit log** and in its CSV. The CSV export could fail on it.
- On a phone the buttons at the top of a screen wrap instead of running off it, and wide tables scroll inside their card.
- The order buttons under **Appearance › Branding** did nothing in Chrome when the shop could not be reached (since 1.4.2). The link to the website opens again.
- Status page: pointing at a day no longer draws the day column across a service's response time card.
- Docker: an update to a new image runs the new database changes again. The `compose.yaml` of earlier releases put the database volume over the whole `database` folder, so a container kept the migrations of the image it started with, said "Nothing to migrate" and then failed on every page. The container now puts the migrations of its own image back before it migrates, and never touches the database file. The new `compose.yaml` mounts the volume on `database/data`; an existing volume works with it as it is, so keep its name.
- Docker: remote backups to S3 or SFTP work with a MySQL database. The image now includes `mysqldump` from MySQL 8.4, and the dump restores into MySQL 8.4. The same backup works with the MariaDB client that most hosting has.
- A remote backup that fails says why on the destination card: `mysqldump` missing or its error, the SFTP server refusing the login, a host key that does not match, a destination that cannot be reached or the error code of the storage. It used to say "Verify destination, credentials and server access." for every cause and log nothing. The server log now has the full error, without passwords or secrets, and `pharos:backup-remote` prints the reason per destination.
- Docker: the scheduler and every command the container runs at start run as `www-data` instead of root. Files root made, such as the log of the day and compiled views, kept the website from writing its log for the rest of that day. A restart gives such files back to `www-data`.
- Docker: the scheduler container is no longer "unhealthy" all the time. Its healthcheck looks at its last check run instead of a web server it does not have, so `docker compose ps` shows both containers as healthy (#1).
- README: run your own commands in Docker with `docker compose exec -u www-data app php artisan …`, and read the installation key with `docker compose exec -u www-data app cat storage/app/private/setup-key`. As root, the command left a key file the installer could not open.
- Opening the subscribe form a few times no longer blocks the first sign-up with "Slow down for a moment". Every limit on a form now counts on its own: the subscribe form, the private page lock screen, the password reset, the invitation, search and feedback no longer use up each other's attempts. The numbers per form are unchanged.
- An uploaded logo or favicon no longer reaches visitors with the details the camera or image editor stored in it, such as the camera model and the GPS location, or with anything added after the picture. Pharos now saves a fresh copy of every PNG, JPEG and WebP upload with only the picture in it; transparency is kept, and a very noisy JPEG or WebP is saved at a lower quality rather than grow past the size limit. An ICO favicon is saved as sent. A picture that cannot be read is refused with a message, and so is a JPEG or WebP on a server whose PHP lacks GD support for it.
- Resolving an incident no longer sets a component to Operational while another open incident still affects it, so the status page cannot say Operational during an ongoing outage. The component takes the worst status of the incidents still open, and stays Under maintenance while a maintenance window runs. The same goes for a resolving update through the API. The message after **Resolve** names the components that stay affected.
- An incident can no longer start in the future, in the admin form or through the API. It went live and was mailed to every subscriber at once, and the page counted the days to the start as "so far". The form and the API now refuse a start more than a few minutes ahead and point to scheduled maintenance for planned work.
- An incident from a template is no longer published while a placeholder is still empty. A variable left out went public and to every subscriber as written, such as "SMTP is down for {{ who }}". **Report an incident** and the API now refuse it and name the placeholders that still need a value.
- Installer: a wrong installation key returns to the form with a message at the field, and the other fields keep what was typed. When the website cannot open its key file, as after a command ran as root in Docker, the form says what to do instead of showing a server error.
- The name typed at installation names the default status page too, so the feed, the widget, incident pages and reports no longer say "Status page". An installation whose default page still has that placeholder gets its brand name with this update.
- A brand name that already ends with "Status" is no longer titled "Status Status" on the page, its share card and its feed.
- **Check again**, **Install** and `pharos:update` ask the release server also when the automatic check is off; the **Updates** screen no longer promises an hourly check then.
- Docker: an upload up to 8 MB goes through. PHP's own limit of 2 MB was below the 4 MB the Cachet import promises. A file above the server's limit gets a message that names the limit, and a whole form above it a page that says nothing was saved, instead of a PHP warning on top of the page.
- **Settings › Mail**: an emptied SMTP host and port fall back to `MAIL_HOST` and `MAIL_PORT` in `.env` again, as the note under the form says. The form refused them, so the old server stayed in use.
- SQLite: saving an incident while the scheduler writes waits for the database instead of failing with "database is locked". Applies with PHP 8.4 and later, which the Docker image runs.
- The time a component was last changed is right when it changed twice within one second: it was stored an hour early in a zone east of UTC, and the API answered UTC wall time with the local offset.
- `POST /api/v1/maintenance` answers the default lead time of 1440 minutes, as `GET` does, instead of `null`.
- Webhook payloads give the status as the screen shows it: an incident being watched says `Monitoring`, not `Watching`. **docs/subscribers.md** describes the payload.
- The delivery log counts the attempts a message really had. A call refused at once read "6 attempts"; it says it gave up after one now.
- Alertmanager and Grafana: an alert with empty or no `labels` is ignored, as the docs say, instead of failing the whole call with a server error.
- A bare `{unsubscribe}`, `{preferences}` or `{link}` in a mail template is one whole link. Only the start of the address was clickable.
- A new heartbeat or agent check waits for its first call before it judges, so a job that has not run yet is no outage and no public incident.
- A check on this machine or a link local address, such as `127.0.0.1`, `localhost` or `169.254.169.254`, is refused when it is saved, for every role. Such checks always failed when they ran.
- A TCP check needs a port from 1 to 65535. Port 0 or 99999 was saved and failed with a PHP message.
- The order arrows under **Services** move a service one step, also in a long list where several had the same position. It could jump to the other end.
- Response time and server charts: **Above the limit** counts the real minutes above the limit. On the 7 and 30 day ranges every slow check counted as a whole bar.
- Feedback and quote requests count any success answer from Pharos support as delivered. A `200` read as "Could not reach Pharos support".
- A heartbeat address also takes `GET` and `HEAD`, so `curl https://…/heartbeat/…` from cron works. It answered 405.
- `/up` answers a plain `OK` instead of a full page that loaded fonts and scripts from other sites.
- Docker: **Updates** no longer offers a code backup or **Roll back**; in Docker the image is the code.
- The authenticator app lists two step sign in under your brand name, not "Laravel", also when `APP_NAME` is not set.
- `php artisan pharos:user` makes a new account an administrator and asks for a password of at least 12 characters.
- An automatic incident is titled by its cause, such as "HTTP 503", "Expected text missing" or "DNS record does not match", instead of always "unreachable".
- Destinations: one run of `pharos:notify` sends more than ten messages, newest first. With several destinations, messages waited many minutes.
- **Send test to me** for a mail template fills `{preferences}`, as the real mail does, and puts `[Test]` before the subject.
- A page's test mail that fails tells an installation admin the reason the mail server gave.
- A refused passkey says why, as the server wrote it, such as "The password is incorrect." or "Passkeys require an HTTPS hostname.", instead of "Registration failed".
- A Signal bridge behind a path prefix, such as `https://host/signal/v2/send`, is accepted.
- Saving preferences without a service ticked, and a draft postmortem with **Send it once to subscribers** ticked, get a plain message.
- The page for too many requests names the real wait, such as "Try again in 58 minutes", and keeps you on the form. `/cron/run` answers in JSON.
- Admin texts, error messages and audit lines go through the translator: Dutch, German and Spanish cover the sign in, the lockout, field errors and about 300 admin texts that were still English. A field error names the field as the form does ("Interval (seconds)"), and a sentence no longer ends with two full stops.
- A refused action shows the Pharos error page with its reason instead of a bare 403.
- A backup that cannot start because another one runs says so. An S3 endpoint that is not `https://` says that instead of "must be a valid URL", and a host key mismatch says which key Pharos compares.
- A refused logo or favicon gets one error instead of three.
- The installer no longer tries to make the `public/storage` link, which failed in Docker; uploads are served by Pharos itself.
- **Audit log**: the CSV runs newest first, as the screen, and has a column for the status page. A change of page access names the page and the role ("Harbor: Read only"), and a setting reads as words ("Update: keep backups") with its first value.
- Status page: a **Skip to content** link for keyboard users, and darker time stamps.
- Two services on one page can no longer have the same name.
- **Status pages**: the heading without a page limit is translated.
- A backup no longer carries its own lock into the archive. Restored, that lock blocked **Back up now** for ten minutes without a word. The README and the hosting docs no longer tell you to run `storage:link`.

### Security
- DOMPurify 3.5.1 in the incident editor. It closes GHSA-qm7q-q8h9-jg8q and GHSA-hrxw-jjj6-2g2j, two ways around the `SAFE_FOR_TEMPLATES` option. The editor does not use that option, so no installation was open to them; the bundle now carries the fixed version anyway. `npm audit` and `composer audit` report no advisories.
- Laravel 12.76.0. It closes GHSA-584h-q53v-xhgf, GHSA-mgcq-m6gm-6rf9 and GHSA-ghf7-h74p-xxrm (an `X-Forwarded-Prefix` header from a trusted proxy could point generated links, password reset mail among them, at another host) and GHSA-95r9-r7qm-3h5q (memory exhaustion through placeholders in array keys during validation). The one place Pharos uses `wherePivot()` now names its operator, so GHSA-4829-mfp9-g3rr never applies.
- phpseclib 3.0.59 for SFTP backups. It closes GHSA-q4pw-cp3q-jxmp (a ChaCha20-Poly1305 tag that was not checked on the libsodium engine), GHSA-ppfw-fv95-5g26 (a reconnect that replayed the login) and GHSA-24cm-f9f7-mpgm.
- Guzzle 7.17.4, for GHSA-q8xj-qg45-4pvq (response header lines read as separate headers).
- The Docker image is built on PHP 8.5.13 and OpenSSL 3.5.9.

## [1.4.2] — 2026-12-04

### Added
- An update notice at the top of every admin screen, for the people who may open **Updates**. It has three levels. Red, **Security update · required**: a release closes a high or critical issue that affects this installation; it cannot be closed and stays until the installation runs the fixed version. Amber, **Recommended update**: a release closes a medium or low issue. Blue, **Update available**: an ordinary new release. Amber and blue can be closed with the ×; that is remembered per person and per version, so it stays closed after a reload and after signing out and in, and comes back with the next release. The dot next to **Updates** in the menu takes the colour of the level and stays after closing. Visitors of the status page never see any of it. See [docs/licensing.md](docs/licensing.md#security-releases-and-the-update-notice).
- **Updates** lists what a security release closes: per advisory its number, what it is, what it means for this installation and how severe it is. The information comes with the signed release manifest Pharos already fetches every hour, so nothing new is sent or asked.
- The response time chart on a component's edit screen is new: one bar per quarter of an hour with a scale in milliseconds and the time of day, five figures above it (now, average, the value 95% of the time stays under, slowest, and how long it was above the slow limit), bars above the slow limit in amber, a mark where nothing was measured, and a readout when you point at a bar or move through it with the arrow keys. **24 h**, **7 d** and **30 d** switch the period.
- The response time chart on the public status page is new as well: the average as a line with the fastest and slowest check around it as a band, a scale, four figures and the same readout. It still shows 24 hours and never the slow limit.
- **Reports** shows a strip per service with one cell per day of the month, and the name of a service opens that component.
- ntfy destinations show the ntfy logo.
- **Get this page ready** on the Overview has a cross. Closed stays closed for that person on that status page, also after signing in again; **Profile** lists it under the hidden notes and brings it back.

- A plan can be ordered from **Appearance › Branding**. An installation administrator presses **Order Brand pack** or **Order Supported** and gets a window in two halves: on the left the step from the current plan to the new one with what changes line by line, on the right the price, with the address of the installation and who the key is for. Payment runs on Stripe's page; back in the admin the new key is fetched and activated by itself, and it still arrives by email. An installation that already has a Brand pack pays less for the first year of Supported: the Brand pack comes off, and the window shows that as its own line. Pharos sends the licence key and the address of the installation to pharos.solutionmax.net to work out the price, only when the button is pressed, and the window says so. An installation without a public address, or one that cannot reach the shop, keeps the link to the website.
- **Appearance › Branding** has **Request a quote** for a commercial licence as a window of its own: organisation, where we answer, the number of status pages and a note. It is sent the way **Feedback** is, only when **Send request** is pressed, and it used to open the mail program.

### Changed
- **Reports** in the admin follows the calm layout of the other screens. The table is aligned with the page, the figures above it are uptime, downtime, services and incidents of the month, and the columns read as time (`1 h 27 min`) instead of seconds. Hover a figure for the exact seconds; the CSV and PDF are unchanged.
- The **Audit log** leaves the Change column empty for a line that has no fields, such as a sign-in or something created or deleted. It used to say "No field details" on each of them.
- A hidden update notice is listed on **Profile** as "Update notice" under Updates, not under its internal name.
- The **Overview** shows the components as a row of lamps where the ring was: one lamp per component, clustered per service in the order of the Services card, with the figure above it (`11/12`). A component that is not operational takes its status colour and a ring, and is named under the lamps with its status; with more than three the rest is counted. Point at a lamp for the name, the service and the status, click it to open the component. When everything is up the sentence beside it reads "Visitors see a green page."
- In the mails to subscribers the status is a label in the colour of the state, as on the status page: orange for an open incident, red for a major outage, green once resolved. It used to be a plain word. With your own wording (Brand pack) it works the same as long as `{status}` stands on a line of its own; the plain text version of the mail is unchanged.
- The mail about scheduled maintenance is blue, the colour the status page gives maintenance. It was amber. A postmortem is grey, because it is not a state.
- **Email › Templates**: each template has its own icon in the colour of what it reports.
- **Appearance › Branding** shows the plans as one ladder under **Your plan**: Free, Brand pack, Supported and Commercial on a line that is blue up to the plan the installation has. A plan it has carries ticks and its state (for example "Active · no end date" or the end date with the pages in use); a plan above it shows what it adds and a button. The list of three rows above the four small cards is gone.

### Fixed
- The terms of the plans under **Appearance › Branding** (Always, One time, Yearly) are translated in Dutch, German and Spanish. They stayed in English.
- The services table on **Reports** ran up against both edges of its card.
- On the **Overview** two hover texts showed at once on every day bar and on the ring: a dark one line bar and the block with a title. Only the block shows now. The bar still answers on the screens that use it, such as **Components** and **Services**.

## [1.4.1] — 2026-12-03

### Security
- Laravel moves to 12.75.0, past two advisories published on 3 December 2026: a denial of service through a crafted JSON request body (CVE-2026-142612, high) and a validation bypass with an empty array key (CVE-2026-142611, medium). A status page answers requests from the internet, so update soon.

### Changed
- Symfony, Guzzle, Monolog and the other libraries Laravel builds on move to their current patch releases.
- The `ws` package in the development tooling moves to 8.23.1 (CVE-2026-140009). It was never part of an install.

## [1.4.0] — 2026-12-03

### Added
- A slow limit on HTTP and TCP checks. Under **How it is checked** a component gets three fields: **Slow above (ms)**, **Slow checks in a row** and **Then show**. Enough answers above the limit in a row put the component on Degraded performance (or Partial outage) and open an incident, "*name* is responding slowly", that closes by itself after three fast answers. It is judged on the response time every check stores already: a check still makes one request per interval and a slow answer is never asked again, so a server that limits connections per address sees no difference. Off until you fill in a limit. See [docs/monitoring.md](docs/monitoring.md#slow-limit).
- The response time chart on the component's edit screen draws the slow limit as a dashed line and colours the part above it.
- A postmortem under a resolved incident: **What happened**, **Root cause** and **What we change**, written on the incident in the admin. A draft until you publish it. Published, it shows under the messages on the public incident page, as its own item in the RSS feed, as a link on the public monthly report and as the `postmortem` object in the API. See [docs/public-features.md](docs/public-features.md#postmortems).
- A published postmortem can be mailed once to the subscribers of the affected services. It is a sixth mail template (**Email → Templates → Postmortem**), editable like the other five, in all four languages.
- Pushover as a destination under **Integrations & API → Send out**. A new partial or major outage can arrive as an emergency that keeps sounding until someone acknowledges it; updates, resolutions, maintenance and certificate warnings arrive as a normal message, and so does an incident opened by a slow limit. See [docs/notifications.md](docs/notifications.md#pushover-notifications).
- ntfy as a destination, on your own server or on ntfy.sh, with an optional access token and its own priority for a new outage. See [docs/notifications.md](docs/notifications.md#ntfy-notifications).
- The demo shows a postmortem on the web-06 outage and a slow spell on web-03.

### Changed
- `GET /api/v1/incidents` and the other incident responses carry a `postmortem` field. It is `null` unless a postmortem is published.

### Security
- Pushover keys, the ntfy token and the ntfy topic are stored encrypted, shown masked in the list of destinations and kept out of the form after a validation error. On a server without logins the topic name is all that protects an ntfy topic, so Pharos treats it as a password.

## [1.3.1] — 2026-12-02

### Changed
- The daily heartbeat still sends only the version number. Our server now also counts from which country the signals come: the country Cloudflare names for the connection, kept as a separate count per day per country. No IP address is stored. The line under Settings → General and "What Pharos sends out" in the README say so.

### Security
- symfony/http-kernel 7.4.25, symfony/mailer 7.4.24 and symfony/routing 7.4.24 close five advisories published on 25 November 2026: CVE-2026-133743 (forwarded headers could change generated addresses), CVE-2026-133751 and CVE-2026-133755 (a mail server connection that requires TLS could be weakened by someone in the middle), CVE-2026-133746 and CVE-2026-133754 (a generated address could point at another host).

## [1.3.0] — 2026-12-02

### Added
- A Feedback button for administrators, at the bottom of the menu. It opens a short form (what it is about, the message, the reply address) that reaches the Pharos team as a support ticket. Nothing is sent until you press Send; version, plan and address of the installation go along only with the box ticked, and the form shows those values. If support cannot be reached, the text stays in the form. `PHAROS_FEEDBACK_URL=` (empty) removes the button.
- A daily heartbeat: once a day Pharos sends only its version number, so we can count how many installations run which version. No domain, no ID, no e-mail address; the server keeps a count per day per version and no IP address. It follows the update check: off there (Settings → General, or `PHAROS_UPDATE_CHECK=false`) means off here. `PHAROS_HEARTBEAT_URL=` (empty) switches off only the heartbeat. See "What Pharos sends out" in the README.
- A switch for the RSS feed under Appearance → Layout. Switched off, the link leaves the footer and `/feed.xml` answers "not found". On by default.
- Maintenance that is over now stays in the incident log on the day it ran, among the incidents of that day, with a green check, "Completed" in its header and the line "The maintenance is over." above the original message. Before, it left the status page the moment it ended, and a day of planned work read "No incidents". Cancelled maintenance stays off the page, and the feed and the API are unchanged.
- Maintenance under way says how long is left, in its header ("until 17:59 · 31 min left") and under "Now" on its strip, and the strip marks where it started.
- The maintenance form says what it means when no component is ticked: the status page will then not show any service as under maintenance.

### Changed
- With a Brand pack, "This page runs on Pharos" is now hidden by default. Until now the box under Branding → Footer credit had to be ticked by hand, and every save of the Branding screen stored it as unticked, so this update clears that stored value once and the new default applies. Untick the box to show the credit again.
- A resolved incident no longer looks as if it is still down. Its strip ends the outage at the fix and runs on in green for the time it has been back, with what it was at the start ("Unreachable", "Degraded") and "Back online" above the line, and how long the outage lasted and the time of the fix under it. The dot on the timeline becomes a green check, and "Resolved" follows the duration in green. Open incidents look as before.

### Fixed
- Bold text in a message on the status page and on the incident page took the colour and the small size of the message label, so it looked like a link, red in an incident. It now stays text.
- "In progress", "Completed" and "Cancelled" for maintenance showed in English on German, Dutch and Spanish pages and in the admin.
- In the log, an incident or maintenance that ran past midnight shows its times with the date in a column wide enough for them, instead of running into the message beside them.
- The status page showed a popup such as "Website: Operational" when only an uptime figure moved, for example after one missed check, while nothing had changed. The popup now comes only for a changed status, a new incident update or a maintenance that starts or ends; the rest of the page updates quietly.
- A check or mail run that was stopped halfway, for example by a restart, left its lock behind for 24 hours, so checks and subscriber mail stopped for a day. The lock now lasts at most 10 minutes.
- The status page of an installation with many incidents (about a thousand in 90 days) took minutes to build and ended in an error. A setting that was never set, such as the time zone, was read from the database again for every moment on the page. It now opens in about two seconds on that amount of data.

## [1.2.4] — 2026-11-18

### Added
- A switch for the monthly reports under Appearance → Layout, next to the other parts of the page. Switched off, the link leaves the footer and the report page with its CSV and PDF downloads answers "not found" for visitors. The reports in the admin stay. On by default, so nothing changes until you switch it off.
- Pinning an incident now does what it says. A pinned incident stays at the top of the incident log under "Pinned", also after it is resolved and outside the days the page shows, until you unpin it. The incident list in the admin has Pin and Unpin on every incident. Before, the pin on the form was stored and never used, and there was no way to take it off.

### Changed
- A status page with no incidents in the days it shows no longer puts the last incident under the log. Alone on a calm page it read as an incident that was still open. The log is now one line: "No incidents in the past N days" in its head, also on a phone, with "Older incidents" beside it, which opens the part of the log that holds the last one. Open incidents and planned work show as before.
- "Older incidents" and "Newer incidents" on the status page now go straight to the nearest part of the log that holds an incident. With a few days per page, walking back meant clicking through weeks in which nothing happened.
- An incident opened by a check now runs from the first failed check to the first good one. Before, it started at the check that made Pharos sure (the second failure by default) and ended after the three good checks that confirmed the recovery, so a site that hung for two minutes was on record for four. The automatic messages carry the same two moments. Incidents that are already closed keep their times.
- A check that was healthy and misses once is tried again on the spot, and only counts as failed when the second try fails too. Most single misses are a lost packet between Pharos and the service, and each one drew a brief blip in the uptime bar. A check that is already failing is not tried twice, and an outage is noticed as fast as before.

### Fixed
- In the incident log, a day without incidents sat one column too far to the right.

## [1.2.3] — 2026-11-17

### Added
- An OpenAPI 3.1 description of the whole API in `docs/openapi.json`, also published at https://pharos.solutionmax.net/assets/openapi.json. Load it in an API client or a code generator; a test keeps it in step with the routes.

### Fixed
- In the Docker image, `/.well-known/security.txt` was refused by the web server before Pharos could answer it, so the security contact from 1.2.2 did not show on Docker installs.
- A check that runs every minute could skip a minute. Cron starts the scheduler a second or two into each minute and never at the same second twice; when it started a moment earlier than the time before, the check was judged not yet due and waited for the next minute. On a server with a plain cron line about one run in three was missed, so an outage could be noticed a minute late. The interval now counts from the minute of the last run. Monthly reports show the missed time as lower coverage; past months keep that figure, because that time was not measured.

## [1.2.2] — 2026-11-15

### Added
- Fallback copy (Settings, General): every minute, when something changed, each published status page is saved as one static HTML file, without scripts or cookies, to an S3 or SFTP destination of your choice (`index.html`, `status/{slug}/index.html`). Serve that place as a website and visitors can still read the last state when this server is down. Backups no longer go to the destination used for the copy. `php artisan pharos:fallback-copy` runs it on demand.
- Prometheus Alertmanager and Grafana alerts can set component status: `POST /api/v1/alertmanager` and `POST /api/v1/grafana`, with the same token as the Uptime Kuma endpoint and the label `pharos_component`.
- Team destinations can receive "Certificate expiring", 14 and 3 days before a checked certificate runs out.
- A security contact (Settings, General) publishes `/.well-known/security.txt`.
- Page health names service names that look technical, and says why visitors cannot subscribe.
- The public page and incident pages carry a description, Open Graph tags and a canonical link, and the page title starts with the current state, so a shared link shows what is going on.

### Changed
- Days on the public chart and in the admin Overview are coloured by what happened, not by an uptime threshold: a brief blip (under 5 minutes, no incident) stays a calm light green, Slow is a degraded performance incident, Disruption a partial outage or 5 to 59 minutes lost, Outage a major outage or an hour or more. Before, one missed one minute check turned a day orange and was called "Slow".
- When nothing happened, the incident log says so in one line and shows the last incident, instead of a row per day.
- The incident page and the public monthly report use the style of the status page: duration, course strip and every message on the incident page; Service, Uptime, Downtime and Incidents on the report. The technical columns stay in the CSV.
- Automatic incident messages are written for visitors, in the language of the page: "Website did not answer within 10 seconds. We are looking into it."
- Public pages no longer set cookies for visitors without a session, and can be cached for 30 seconds. The subscribe form fetches its token when it opens.
- Service groups can be read through the API without a token, like components; only groups the public page shows.
- Links use a darker or lighter shade of the brand colour when that is needed for readable contrast.
- Error pages (404, 405, 419, 429, 500, 503) have the look of the status page; the 404 page is about 6 KB instead of 51 KB.

### Fixed
- Inside an older container image, the Updates screen showed the image's version instead of the installed one and offered the same update again. It now reads the version from the code and says which image to pull.
- After an expired form, administrators are sent back to sign in again instead of seeing an error page.

## [1.2.1] — 2026-11-15

### Fixed
- Popups in the admin, such as "Install update?", the update progress and the service window on a component, were see-through since 1.1.0: the calmer style took the background off every panel, the one inside a popup too. They have their card again, in light and dark.

## [1.2.0] — 2026-11-15

### Added
- A new public status page. One chart shows the last 90 days of every service at once: the height of a day grows with the time lost, the colour says how bad it was, and a short note names the services that had trouble. Below it, incidents and maintenance read as a timeline of cards, each with a strip that shows how the incident went from first message to resolved; older messages fold away. Open incidents and running maintenance stay at the top and update live.
- Two sign in pages: Simple, as before, and With status, which shows the state of your services next to the form. An administrator chooses under Profile, Preferences, next to Theme and Navigation.
- An installation can require two factor for administrators (Settings, General, Sign in). An administrator without it is sent to set it up before anything else. Off by default.
- Remote backups can be encrypted with a passphrase (Scheduler and backups). Without a passphrase, a remote backup no longer contains the `.env` file with the APP_KEY: keep that key somewhere safe yourself. `php artisan pharos:backup:decrypt` opens an encrypted backup.
- Webhooks get a timestamp and a second signature over timestamp and body (`X-Pharos-Timestamp`, `X-Pharos-Signature-V2`), so a receiver can refuse a replayed delivery. The old `X-Pharos-Signature` still goes out. The signing secret is stored encrypted and masked in the admin.
- A setting to let page editors check addresses on a private network (Settings, General). Until now any editor could; now only an installation administrator can, unless you switch this on.

### Changed
- Sessions are encrypted by default. Everyone is signed out once after the update.
- "Remember me" now lasts 30 days.
- The public monthly reports are cached.
- Laravel 12.72.0 and Symfony 7.4.23.

### Fixed
- An incident opened by a check for a service in a hidden group, or a switched off service, was public: its name and outage showed on the public page. It is now internal. The update makes existing ones from the last 90 days internal too.
- An open incident that started on an earlier day now says on which day.

### Security
- Sign in is limited per IP address as well as per account, and a two factor code cannot be used twice.
- "Forgot password" and the subscribe form answer in the same time for known and unknown addresses, so they do not tell who has an account or a subscription.
- At most one subscribe confirmation mail per address in ten minutes and three a day, and a limit per page, so the form cannot be used to flood someone's inbox.
- Every call to the subscriber API needs a write token; a read token could list subscribers.
- The logo in mails is built from the configured URL, not from the Host header of the request.
- A Content-Security-Policy with a nonce for every script, and basic security headers on every response. The API answers one plain 404 for anything it does not know.
- Badges, the feed, the widget and other machine reads no longer start a session or set a cookie.
- Outgoing requests read a public address one strict way (NAT64 and 6to4 included). A page SMTP host is checked again on every send and the mail goes to the checked address.
- One update at a time, and the updater refuses a release manifest older than the newest one it has seen.
- Uploads served by Apache get nosniff and a sandbox, dotfiles are refused and the server version is not shown.
- laravel/framework 12.72.0 (CVE-2026-128083), symfony/http-foundation, http-kernel, routing and filesystem 7.4.23 (CVE-2026-121619, CVE-2026-118514, CVE-2026-118516, CVE-2026-123339), phpseclib 3.0.58, league/commonmark 2.10.7 and guzzle 7.16.1.

## [1.1.0] — 2026-11-01

### Added
- The admin menu can sit in the sidebar, as before, or in a top bar with six sections (Overview, Services, Incidents, Audience, Appearance, Setup) and the screens of the open section on a second row. Choose under Profile, Preferences, next to Theme. Every screen also has a quick switch next to the theme switch; like the theme, that choice is remembered in the browser until you save a preference. On a phone the menu stays a drawer. Both menus follow the same rules, so a user never sees a screen in one that the other would hide.

### Changed
- A calmer admin: thin lines instead of boxed cards, the numbers of a screen in one row instead of tiles, a status as a dot and a word instead of a coloured pill, grey icons with one accent colour, a compact page picker and no banner repeating which page you are on. The information is the same; the screens are quieter.

### Security
- symfony/mime 7.4.22 closes CVE-2026-45070 (header injection through characters in a MIME parameter name).
- vite 8.3.5 in the development tooling; not part of a release.

## [1.0.1] — 2026-10-22

### Security
- The Docker image now runs PHP 8.5.12 instead of PHP 8.3. PHP 8.5.12, 8.4.27 and 8.3.36, released on 21 October 2026, fix two critical vulnerabilities (CVE-2026-109618 and CVE-2026-109619) that allow remote code execution without signing in; the PHP team rates Apache with mod_php, which the image uses, as the most exposed. Docker installs get the fix by pulling this image. On cPanel, DirectAdmin or Plesk, Pharos runs on the PHP of your host: make sure it is one of those versions or newer.

### Changed
- Laravel 12.70.0, with the matching Symfony 7.4 components.
- DOMPurify 3.4.17 in the editor: the HTML that editors paste is cleaned with several upstream hardening fixes.
- Every change is now tested on PHP 8.3, the lowest version Pharos supports, and on PHP 8.5.

### Fixed
- The subscriber and audit log CSV exports and the webhook delivery log no longer raise deprecation notices on PHP 8.5. A quote that follows a backslash in those exports is now doubled like any other quote (RFC 4180), as the monthly report CSV already did, so a spreadsheet reads the cell back as it was typed.

## [1.0.0] — 2026-10-09

### Added
- Certificate expiry warnings and keyword checks on HTTP monitors, DNS checks for A, AAAA, CNAME, MX and TXT records, and a 24 hour latency chart per service.
- Remote probe locations: other Pharos installs run the same checks and a strict majority decides, so one broken route does not publish an outage.
- Public SVG badges, an RSS feed, a page per incident and a status widget to embed on another site.
- Subscriptions per service: visitors follow every service or only the ones they pick.
- Monthly uptime reports as a page, CSV and PDF.
- More of the API: component groups, maintenance windows, subscribers, creating and deleting components, deleting incidents and `ping`, all also under `/api/v1/pages/{slug}`. Authenticated Prometheus metrics at `/metrics`.
- A Cachet 2.x importer with a preview before anything is written. The same export cannot be imported twice into the same page.
- English, Dutch, German and Spanish, chosen per account and per public page, including the default mail, dates and validation messages.
- Passkeys for signing in. They need an HTTPS hostname; an install on plain HTTP or on an IP address keeps password sign in.
- Remote backups to your own S3 or SFTP storage, with encrypted credentials and an upload that is downloaded again and checked.
- A token protected web cron, as a fallback for hosts where a cron job is not available.
- A flat hosting archive with a VERSION file and a local Composer repository, and a written procedure for installing and rolling back on Plesk. That procedure has not been run on a live Plesk server yet.
- Uptime for services whose status is written from outside. Until now only the checks Pharos runs itself produced uptime, so a service fed through the API (Zabbix, n8n, a script) or by Uptime Kuma showed grey cells for ever. Every minute, Pharos now counts the time such a service spends in its reported status: Operational and Degraded performance count as up, Partial outage and Major outage count as down, and Under maintenance counts as neither, so maintenance is never an outage. A long gap, for example a stalled scheduler, is credited for at most two minutes. History starts with this update and earlier days stay grey. Services set by hand stay unmeasured and say "Not measured", and reported days are marked "reported" in the admin.
- The first time the API or the Uptime Kuma endpoint writes a status for a service that has no enabled check of its own, Pharos marks the service as set from outside by itself, with the time and the API token that reported it. The service list shows "via" and the token name to people who may edit the page. A status set by hand in the admin changes nothing, and a service with its own check is left alone. The same goes for a status that comes in through an incident in the API (a components map, the Cachet component_id and component_status pair, an update, or the resolve that puts components back to Operational), so a service fed that way, as with Zabbix, gets its label and its uptime too. Services stored with the old source "api" now read "webhook".
- The Components screen now says how much is watched at all: "Watched 47/47", with how many Pharos checks itself and how many are reported from outside, and next to it how many are set by hand. Before, "Checked by Pharos 13/47" read like a failing score while the other 34 were watched through the API.

### Changed
- A two factor code that was right but already used now says "That code has already been used. Wait for the next one." instead of "That code did not match." It still counts as a failed attempt.
- The README no longer lists Plesk in the supported panels badge, and marks the Plesk install row as documented but not yet verified on a live Plesk server. cPanel and DirectAdmin are the verified hosts.
- The README no longer links to the website source repository, which is not public.

### Fixed
- Raw check results are now pruned once a day. The table grew for ever: about 140,000 rows and a 15 MB database after 33 days with five checks. Results older than 40 days go (set `PHAROS_CHECK_RESULT_DAYS` to change that), in small batches so the first run on a large table does not block the checks, and the newest result of every component always stays, so a paused check keeps its last run. Uptime figures and the 90 day bar come from the daily rollup and do not change. The beat strip on the component screen reads the last 40 runs; 40 days is what 40 runs of the slowest allowed interval (one day) need. An existing SQLite file does not shrink, it stops growing: the freed space is reused by new results.
- The log is now one file per day and the last 14 days are kept (`storage/logs/laravel-YYYY-MM-DD.log`). Before, everything went into a single `laravel.log` that was never trimmed: one install with an error that repeated every minute had written 635 MB in a month. An existing `laravel.log` stays where it is and can be deleted. Set `LOG_STACK=single` to keep the old behaviour, or `LOG_DAILY_DAYS` to keep more or fewer days.
- The incident form no longer offers "Signed in users only". Pharos has no sign in for visitors, so it behaved exactly like "Internal: team only". Incidents stored with that value and API clients that still send `authenticated` keep working, and such an incident stays off the public page.

### Security
- Bound report/feed/import workloads; protect subscriber data with current page administrator authority; enforce probe issuer revocation, DNS pinning and SFTP host key verification.
- Exclude overlapping started maintenance intervals from new uptime observations while retaining raw evidence and legacy totals. Include separately hosted public files in backups; restrict server diagnostics to installation administrators.
- Incident messages and update messages are limited to 20,000 characters, in the admin and in the API (a longer one is refused with a validation error, 422 in the API). They were unbounded and are rendered as Markdown on every page view, so one multi megabyte message could make every view slow. Messages already stored keep rendering as before.
- Updated `laravel/framework` to 12.69.3 (XSS in the debug page, CVE-2026-102279) and `league/commonmark` to 2.10.3 (a bypass of the disallowed raw HTML filter and a quadratic time denial of service in the table extension). `composer audit` reports no advisories again.
- Updated the DOMPurify that is bundled with the incident editor to 3.4.16, and the build tools that carried advisories (`shell-quote`, `source-map-js`). `npm audit` reports no advisories.

## [0.7.2] — 2026-10-04

### Added
- Status pages can be deleted. On Status pages every page except the default one has a delete button next to Archive; the confirmation names how many services, incidents and subscribers go with it. Deleting removes the page with everything it owns (services and their history, incidents, maintenance, subscribers, notification destinations, API tokens, settings and uploaded branding) and cannot be undone. Nothing is sent to subscribers or destinations, and the audit log keeps its lines and gains one for the deletion. Archive remains the way to keep a page's history.
- An address that does not exist now shows a Pharos page instead of a bare "404 Not Found": the sign in layout with the digits standing out of the wall of uptime cells, in the brand colour and in the light or dark theme. It says the same for a page that was deleted, archived, unpublished or never there. Someone signed in on an old admin link gets a button back into the admin. Without WebGL the wall stays flat, and with reduced motion it stands still.

## [0.7.1] — 2026-09-23

### Fixed
- The test mail says where it was sent from (Settings, Central mail or Email, Delivery for the page) and which transport it used (the central mail transport or the page's own SMTP server) in plain words. It no longer shows the internal mailer name.
- The user invitation and the password reset mail use the installation branding like every other mail: brand name, logo, accent and footer. Before, they used the default layout and signed with the application name.

### Security
- Choosing TLS (STARTTLS) for central or page SMTP now requires STARTTLS. Before, a server that did not offer it got the mail and the SMTP password in plain text. An install set to TLS whose server has no STARTTLS now fails with a clear error; pick None or SSL there.
- Opening an unsubscribe link no longer unsubscribes at once. It shows a confirmation page with an Unsubscribe button, so a mail security scanner that follows links cannot unsubscribe anyone. The one click unsubscribe of mail clients (List-Unsubscribe-Post) and links in mails sent earlier keep working.
- A page administrator can no longer point the page's own SMTP server at an internal address: hosts that are, or resolve to, loopback, private, link local, CGNAT or other non public addresses are refused, and Send test checks the host again. Global administrators can still use an internal relay. Send test on the Delivery screen is limited to 5 per minute per user.

## [0.7.0] — 2026-09-23

Several status pages from one installation, each with its own roles and API tokens; a rebuilt admin with an Overview and global search; scheduled maintenance; and a new installer journey.

### Added
- Multiple status pages from one installation. Each page has its own services, components, incidents, subscribers, branding, email settings, mail templates and notification destinations. The first page keeps `/` and every existing API and subscription link; extra pages live at `/status/{slug}` and can be draft, published or archived. Archiving keeps the data and stops publishing, monitoring and notifications for that page. A page can have its own domain; DNS and TLS are set up outside Pharos.
- Page roles: give a user Read only, Editor or Page admin on each page, next to global administrators. Read only users never see check targets or integration credentials. Lowering or removing a role takes effect at once, also in sessions that are already open.
- API tokens belong to one owner and one page and have Read or Write access. Page scoped routes live under `/api/v1/pages/{slug}/`; the existing `/api/v1/` routes keep serving the first page. Write tokens also need the owner's current edit rights, and revoking page access revokes the token's rights with it.
- Page limit per plan: Free and Brand pack run 1 status page, Supported up to 5, the Commercial licence has no limit. The Status pages overview says how many pages are in use before you reach the limit. When a yearly key lapses, branding and the pages that are already active keep working; creating or reactivating pages beyond 1 is blocked.
- New admin navigation grouped into This page and Installation, with expandable sections that only list what you may open, breadcrumbs, and a page selector that shows each page's current status in words. Status pages are shown as cards with live status, 90 day uptime, open incidents and subscribers.
- Overview, the new landing screen per page: live status, key figures, 90 day availability, services, the open incident, page health and a Get this page ready checklist.
- Global search as a command palette (Ctrl K or Cmd K): pages, services, components, incidents, maintenance windows, users (administrators only), admin screens by keyword and quick actions, grouped with status and limited to the pages you hold a role on. It remembers recent searches per account and opens as a full screen sheet on phones.
- Scheduled maintenance per page with affected components. Subscribers and destinations get an announcement a chosen time ahead, the components switch to Under maintenance at the start and go back to their previous status at the end, unless someone changed them in the meantime. Cancelling a running window restores them too. Failing checks do not open outages during a running window. The public page lists upcoming and ongoing maintenance, and a new mail template carries the announcement.
- Incidents workspace: open incidents lead as cards with status, impact, affected components and the latest updates, with Post update inline and a one click Resolve; resolved incidents follow as searchable history. Reporting an incident takes three steps with a live preview of the public card and can start from a template. Incident templates can be created, edited and deleted in the admin and share their slug with the API.
- Components grouped by service, with 30 day cells, uptime and who sets each status: checked by Pharos (HTTP, TCP or heartbeat) or set from outside (Uptime Kuma, API, upstream). Editors change a status right in the row; every change is recorded in the audit log.
- Integrations split into four screens: Send out, Bring in, API tokens and Delivery log. Send out adds a destination in numbered steps with save and test and shows the health of each destination; Bring in has ready to copy instructions for n8n, Uptime Kuma, scripts and heartbeats that follow the chosen component and status; a new token is shown once; the Delivery log has counters and filters by destination, channel and result. The old Integrations address redirects to the matching screen.
- Choose which events each destination receives: incident opened, update posted, resolved, and maintenance. Destinations saved before this release keep receiving every event, maintenance included.
- Uptime Kuma endpoint `POST /api/v1/integrations/kuma/{component}` (plus a page scoped variant) that maps Kuma's states: up to Operational, down to Major outage, maintenance to Under maintenance; pending leaves the component alone. The previous Kuma address keeps working.
- Official partner logos: the Slack and Microsoft Teams marks are shown unaltered, and Discord, Telegram, Signal, n8n and Uptime Kuma get their real glyphs.
- Users screen with search, filter chips, role, two factor state, page roles and last seen. New accounts can be invited by email with a set password link that is valid for three days and can be resent; typing a password yourself still works. Administrators can require an account to turn on two factor at its first sign in.
- Profile with the devices you are signed in on: sign out one session or all others. Plus a Light, System or Dark theme preference and a personal time zone for the admin screens; public pages, emails, webhooks and the API keep the installation time zone.
- New sign in and two factor screens: floating labels, show password, a stay signed in switch, six digit code boxes and a recovery code toggle. Without JavaScript every form posts as before, and nothing from your status data is shown on these public screens.
- Branding screen with a live preview of the browser tab, the page header in light and dark and the email header, drop zones for logos and the favicon, and a plan card that shows what this installation has and where to buy a plan or request a commercial quote. Locked Brand pack sections say what unlocks them.
- The web installer follows a seven step journey (Unlock, Check the server, Download, Configure, Scheduler, Your account, Done) with live progress. Pharos itself now finishes steps 6 and 7: name the page and create the first administrator with a password strength meter, then a done screen with version, address, database and scheduler state. The installer notices the first scheduler run by itself.
- Audit log filters by person, page and action; the CSV export follows the same filters, and each change reads as the old value, an arrow and the new value.

### Changed
- Settings, Subscribers and Updates follow the new navigation and use the shared cards, counters and state pills; Settings sections moved from tabs into the sidebar.
- New pages start with subscriptions off; existing pages keep their setting. The Subscribers switch names the page it applies to.
- Tokens created in the admin default to Read. Existing tokens and tokens made with `php artisan pharos:token` keep Write, and tokens without an owner only work on the first page.
- Interface text, default email subjects and default email bodies no longer use dashes or hyphenated words (email, sign in, two factor, built in).
- Signing in, or opening the sign in page while signed in, lands on the Overview.

### Fixed
- An ICO favicon was always refused on upload.
- An expired licence no longer shows as running out soon with a negative number of days.
- Activating a key names the plan it unlocks instead of always saying Brand pack activated.
- The quick theme toggle no longer flashes the system theme before applying your choice, on the admin, installer and public status pages.
- SQLite now waits up to 5 seconds for another writer instead of failing at once with "database is locked" (for example an API call arriving while checks run). Set `DB_BUSY_TIMEOUT` to change it.

### Security
- HSTS: `Strict-Transport-Security` with a one year max age is sent on HTTPS requests only, without `includeSubDomains` or `preload`. Behind a TLS proxy this needs `TRUSTED_PROXIES`; a header the proxy sets itself still wins.
- Session fixation: with two factor on, the session id is now renewed right after the password step instead of only after the code.
- Signing out other sessions also rotates the remember token, and sessions are addressed by a hash, never by their raw id.
- Page scope is enforced on routes, model binding, background jobs, notifications and API tokens, not only in the interface.

### Upgrade
- Ten new database migrations: status pages, page tags, page roles, token scopes, delivery page and events per destination, maintenance windows, user theme, time zone and two factor requirement, and invitation tokens. Existing data moves to a published default page; ids, monitoring history, users, legacy API tokens and subscription links are kept.
- Updating from the Updates screen (or with the `get` script, which hands over to the same updater) runs `php artisan migrate --force` by itself and puts the previous version back if a migration fails. The Docker image migrates on start. After a manual update (git pull or unpacking the zip by hand), run `php artisan migrate --force` yourself.
- Back up files, database, uploads and APP_KEY together first. Rolling back means restoring the matching backups; do not run a down migration after creating extra pages.
- Keep the scheduler running every minute: it now also announces, starts and ends maintenance windows.
- The sessions list and last seen need `SESSION_DRIVER=database`, the default in `.env.example`. Optional new settings: `PHAROS_PORTAL_BUY_URL`, `PHAROS_QUOTE_URL`, `DB_BUSY_TIMEOUT`, and `DB_JOURNAL_MODE=wal` for installations on a local disk (leave it off on shared hosting with a network file system).

## [0.6.0] — 2026-09-09

### Added
- Provider-specific integration fields, examples and setup guides, with separate incoming monitoring and outgoing notification flows.
- Interactive n8n and Uptime Kuma instructions with component-specific URLs, valid incident examples and copy controls.
- Account password recovery using one-time, expiring email links, rate limits, generic request responses and unchanged two-factor requirements. Resetting a password invalidates old remembered logins and authenticated sessions.
- Shared, clearly highlighted section navigation for Settings and Mail templates.
- Accessible, colour-coded status choices for reporting incidents and posting updates.
- Locally bundled WYSIWYG editor with Markdown mode and a plain-text fallback. Messages remain Markdown in storage and notifications.
- Incident cards with the latest update, affected components, visibility, source and repeat counts.
- Service availability bars with day tooltips and measured uptime, plus visible component bars on mobile.
- Public status refresh every 30 seconds while the tab is visible. Real changes trigger a dismissible notification and a brief highlight, respecting reduced-motion preferences.
- Connection-loss feedback and automatic retry without discarding the last loaded status.

### Changed
- Service bars, percentages and status labels align in a fixed area on the right. Expanded component bars use the same height, spacing and 30-day display as their service; percentages still cover 90 days.
- The visual editor and formatting toolbar use more compact dimensions.
- The displayed incident status Watching is now Monitoring. The stored value 3 and the existing Watching API name remain compatible; Monitoring is accepted as an alias.
- Saved-action notifications appear at the bottom right. Delivery success is never inferred from an update being posted.
- Incident timelines and status headers use the existing status colours in light and dark themes.
- Fonts are self-hosted, and editor usage statistics are disabled.

### Fixed
- Editor initialization no longer runs before its textarea exists; failed validation preserves the selected status and message.
- Missing or empty uptime samples show No data and are excluded from averages.
- Reopening an incident clears its previous resolution timestamp.

### Upgrade
- No new database migration or environment setting is required. Built editor assets are included; Node.js is only needed to rebuild them.

## [0.5.10] — 2026-09-08

### Changed
- The Update link on an incident is now a proper button with a pencil icon, placed before the status label. On a mouse it appears when you hover the incident, so a signed-out visitor's view stays uncluttered; on touch it is always visible, and keyboard focus brings it back. A long incident title now wraps instead of pushing the button off the card.

## [0.5.9] — 2026-09-08

### Added
- Signed-in users can open an incident update directly from the public status page.
- Telegram notifications with a bot token and chat ID, encrypted credentials, test delivery, and queued retries.

## [0.5.8] — 2026-09-08

### Fixed
- A note's dismiss button no longer brings its own `<form>`. When a note sits inside another form — the Status page screen, or a component's heartbeat note — the nested form was invalid HTML, and the browser silently closed the outer form at that point. That detached everything after the note (theme, incident days, Save/Undo) from the real form, so the Status page settings screen showed no live preview and neither Save nor any toggle did anything whenever no service group existed yet.
- Reporting an incident no longer fails with "The components.N field must be an integer" when a component is left on "— leave unchanged —". Every component's status selector posted a value, even the placeholder one, so picking a real status for one component while leaving any other unchanged rejected the whole report.
- Settings → Mail's "Send test e-mail" now shows the failure when the test can't actually be sent (bad host, refused connection, ...) instead of silently redirecting back with nothing to see — the same information the button already collects, just never rendered.
- Mail templates no longer tells an install without the brand pack to "press Save" on a screen that has no Save button.
- Reporting an incident that fails validation for an unrelated reason (a missing title, say) no longer resets every component's status back to "— leave unchanged —"; the choices you made are kept so you don't have to redo them.

## [0.5.7] — 2026-09-07

### Fixed
- Built-in logos and icons use content-versioned URLs after PHP updates. Logo theme selection is scoped consistently, and the fixed dark setup panel always uses the white variant.
- Docker updates no longer offer a non-functional pull-and-restart button or report success after writing an unconsumed trigger. The Updates screen explains host-side Compose updates and version pins; direct update requests fail explicitly and cannot replace container files.

## [0.5.6] — 2026-09-07

### Changed
- Updated the built-in Pharos logos, light/dark variants, browser icon and default email logo from the new brand kit. Custom installation names and uploaded branding remain supported.

## [0.5.5] — 2026-09-06

### Fixed
- Services: the empty state uses the same layout as Components. Creating a service from the component dialog reports session, validation and server errors separately.
- Browser requests and live previews retain the public origin behind HTTPS proxies, including installations in a subdirectory. The status-page preview follows the form's theme without overwriting the visitor's preference; mail preview failures are visible.
- Proxy trust now loads after the environment and works with cached configuration. Docker Compose forwards `TRUSTED_PROXIES`, so configured HTTPS proxies produce correct form actions and redirects.
- Self-updates and rollbacks reset the web OPcache after replacing files, including recovery from failed updates. Hosts that restrict the reset API receive a restart warning; command-line updates explicitly require checking/restarting the separate web PHP cache.

### Upgrade notes
- The updater running in 0.5.4 does not include this fix. The first upgrade from 0.5.4 may still require a one-time PHP service or container restart. Docker image updates already recreate the container.

## [0.5.4] — 2026-09-06

### Added
- Discord notifications, with mentions disabled and rate-limit-aware retries.
- Signal notifications through your own authenticated HTTPS bridge. An optional Docker Compose and gateway configuration is included; linking a Signal account is still required.
- A persistent notification outbox with bounded retries and delivery history, so a temporary delivery failure does not silently lose an incident notification.
- Optional automatic cron setup through DirectAdmin or cPanel, plus `php artisan pharos:cron --install` for hosts with shell access. Existing tasks are read first, preserved and checked after installation.
- A dedicated authenticated Uptime Kuma status webhook for manually managed components.

### Fixed
- Installer: detects versioned CLI PHP installations for DirectAdmin, cPanel, CloudLinux and Plesk and distinguishes web PHP from cron PHP. Restricted filesystem access produces an explicit warning instead of a false success.
- Installer: a private installation key protects the initial setup; CSRF checks and installation locks prevent unintended configuration changes. Existing installations and APP_KEY are preserved, and database passwords retain special characters.
- MySQL: setting changes no longer fail because the audit log expected a numeric ID for a text setting key.
- Updates and rollback: copied public files follow the exact release or backup; tracked obsolete release files are removed without deleting uploads or custom files. Symlink destinations are refused, and failed backups or migrations stop the update.
- Monitoring: DNS resolution fails closed and TCP checks use the same validated address throughout. Failed scheduler runs no longer appear as successful checks.
- Notifications: connection credentials are stored encrypted and excluded from delivery errors. Signal credentials are not rendered back into the page.
- Integrations: clearer heartbeat and Kuma instructions and long API addresses that fit mobile screens.
- Shell installer: unverified releases, non-empty installation directories and unsafe pinned-version overwrites are refused. Older releases receive manual cron instructions when automatic setup is unavailable.

### Upgrade notes
- Back up your installation and database, then run `php artisan migrate --force` after updating. Keep the scheduler running every minute for checks and notification retries.
- Discord requires a channel webhook. Signal requires a linked bridge, HTTPS endpoint and bearer token; it is not hosted by Pharos.
- Cron availability depends on hosting permissions. Plesk can use Scheduled Tasks or the CLI command. A saved cron task is only confirmed operational after a successful scheduler run.
- MySQL database backups and restores remain operator-managed. Public files from before the new ownership manifest are not deleted automatically.

## [0.5.3] — 2026-09-02

### Added
- Status page: the incident history is paged. *Days of incident history* now sets how many days one page shows; *Older incidents* and *Newer incidents* at the bottom of the list walk through the earlier days, and the Older link only appears when there is something earlier to see. Open incidents that outlive the first page stay pinned there and are not repeated on later pages.

## [0.5.2] — 2026-09-01

### Fixed
- Updates: when a migration or the file copy fails halfway, the version that was just backed up is put back automatically — files the new release added are removed first — instead of leaving new code on an old database. The message names the backup either way.
- Backups and the Updates screen no longer need the `intl` PHP extension to show a size; hosts and the Docker image without it saw a backup "fail" right after it had been written.
- HTTP and TCP checks go through the same guard as webhooks and single sign-on: a check can watch your own network, but never this machine, `169.254.169.254` or another link-local address, and it follows no redirects — the response code is the result. Names are resolved once and the connection pinned to that address.
- CSV exports (subscribers, audit log) neutralise cells that a spreadsheet would run as a formula, such as an address starting with `=`.
- The public status page fetched uptime twice per component; it is one query for the whole page now.
- Session cookies are marked `Secure` automatically when `APP_URL` is https; set `SESSION_SECURE_COOKIE` to override.
- A test that compared "1 August" with "31 August" failed on the first day of a month.

### Added
- `TRUSTED_PROXIES` in `.env` (addresses, or `*`) for installs behind Cloudflare or a Docker reverse proxy, so rate limits and the audit log see the visitor's address rather than the proxy's.
- Docker: the image carries a `HEALTHCHECK` on `/up`, and the scheduler container waits for the app to be healthy.
- Release page: canonical URL and social-sharing tags.

### Changed
- The README's cron line redirects output, as the installers already did; without it a control panel mails the scheduler's output every minute.
- "Cachet 2.x compatible" is now described as what it is: components and incidents in Cachet's shape, without `ping`, `version`, groups, metrics, subscribers or schedules.
- Release archives no longer include `.phpunit.result.cache` and the release-page generator.

## [0.5.1] — 2026-08-30

### Fixed (added to the same release later that day)
- A fresh install showed the "Get notified" form before any mail settings existed, and a visitor who used it got a server error. The form now stays off the public page until Settings → Mail has an SMTP host, the Subscribers screen says so, and a mail transport that fails answers with a message instead of a 500.
- Opening an incident with a component id that does not exist no longer fails with a database error; unknown ids are dropped.

### Added
- Updates: installing a release, making a backup and rolling back now open a dialog that shows each step as it happens (download, checksum, unpack, backup, install, migrate) with a live file count, instead of a bare button that returns when everything is over.

### Fixed
- Release archives left out `resources/views/vendor/` (the Pharos pagination view): the Audit log returned a 500 as soon as it had more than one page. Fresh installs of 0.5.0 are affected; installs updated from an older checkout were not.
- Installers: DirectAdmin support — the cron line is pinned to `/usr/local/php<MM>/bin/php`, and `DirectoryIndex index.php` keeps the panel's placeholder `index.html` from shadowing the status page.
- `/get` verifies the release manifest with PHP's sodium first; hosts whose OpenSSL cannot do Ed25519 one-shot verification (CloudLinux 1.1.1k without `-rawin`) refused every manifest.

## [0.5.0] — 2026-08-29

First packaged release: this is the version installers and the Updates screen download.

### Added
- Signed release manifests (Ed25519) with one-click updates, automatic backups, rollback and retention.
- Licence keys tied to the status page domain given at checkout; a **Remove key** button on Branding.
- Zabbix → Pharos incident webhook: opens an incident on a trigger, adds updates, resolves when every check on the host recovers.
- Ongoing block on the public page for incidents older than the history window.
- New sign-in screen: the network of checks, white-label under a Brand pack.
- CI: Pint, Larastan (level 5), PHPUnit and `composer audit` on every push.

### Changed
- The Brand pack outlives a lapsed Supported key; branding is checked when shown, not only when saved.
- The public API hides what the page hides (disabled components, invisible services); a valid token sees internal incidents.
- The "Buy the brand pack" button opens the pricing page.

### Fixed
- Headline and service pills followed the first component instead of the worst one.
- Hidden services no longer turn the public headline red.
- `env()` calls that returned null once the config was cached (licence signing, version pin).
