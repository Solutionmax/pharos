# Server agent: CPU, RAM, disk, temperature and Docker containers

A server can be a component of its own. A small agent on the server sends its CPU, memory,
disks and temperature to Pharos once a minute, and, where Docker runs, the containers on it.
You choose which containers become components too. The agent is free in every plan.

The agent only sends out. Pharos never connects to the server, so nothing has to be open on it,
and it works behind NAT and with Pharos on shared hosting.

**Linux only.** The agent is a POSIX `sh` script that reads `/proc` and `/sys`. There is no agent
for Windows or macOS.

## Add a server

1. **Components → Add a component.** Give it the name of the server, pick a service (for example
   Servers) and set **Source** to **Server agent**. Save.
2. The edit screen of the new component shows **Agent on this server** with one line, for example:

   ```
   curl -fsSL https://status.example.com/agent | sudo sh -s -- pa_7Kq2xR9mVd4LbN8cTwHs3eJpQ6yZaF1u
   ```

3. Run that line once on the server. The first report arrives within a minute, and the edit screen
   says when it came and from which machine. Signed in as root, or on a server without `sudo`
   (a minimal Debian or a container), leave out the word `sudo`.

The key in the line (`pa_` and 32 letters and digits) belongs to this one component. Anyone with
the key can send numbers for this server, so treat the line like a password. **Make a new key**
on the edit screen gives a new line; the old key stops working at once and the agent stops
reporting until you run the new line on the server.

The line is shown once, on the screen right after the key is made. Copy it then. Pharos keeps
only the SHA 256 hash of the key, like an API token, so it cannot show the line again. Lost it, or
want the agent on a server again? **Make a new key** and run the new line.

The address in the line is the installation URL (`APP_URL`), where the API answers. It has to be
reachable from the server.

### Try it first without installing

```
curl -fsSL https://status.example.com/agent | sh -s -- once pa_YOURKEY
```

This sends one report, prints exactly what it sent and what Pharos answered, and installs nothing.
Root is not needed, but without it the agent may not be allowed to read Docker.

## What it installs

| Path | What |
|---|---|
| `/usr/local/bin/pharos-agent` | The agent itself, downloaded again from your Pharos. |
| `/etc/pharos-agent.conf` | The Pharos address and the key, readable by root only. |
| `/etc/systemd/system/pharos-agent.service` and `.timer` | Runs the agent every minute. |
| `/etc/cron.d/pharos-agent` | Only where there is no systemd: the same, every minute. |
| A line in `/etc/crontabs/root` | Alpine and other BusyBox systems without `/etc/cron.d`: the same, every minute. |

Without systemd, a cron daemon has to run for the reports to go out. The installer says so when it
sees none (`service cron start` on Debian, `rc-service crond start` on Alpine).

Commands on the server:

```
sudo pharos-agent once        # send one report now and print it
sudo pharos-agent uninstall   # remove the agent, its timer and its key
```

Uninstall also works without the installed file:
`curl -fsSL https://status.example.com/agent | sudo sh -s -- uninstall`.

Needed on the server: `sh`, `curl`, `awk`, `sed`, `df` and the other standard tools of any Linux
distribution. For containers, the `docker` command. Nothing is compiled and nothing else is installed.

## What it reads and sends

One JSON object a minute to `POST /api/v1/agent/report`, with the key as `Authorization: Bearer`.
Sizes are in KiB. This is the whole report; nothing else is read or sent.

| Field | What | Read from |
|---|---|---|
| `v` | Version of the report, `1`. | |
| `host` | The host name. | `/proc/sys/kernel/hostname` |
| `os` | The name of the Linux distribution, such as `Ubuntu 24.04.1 LTS`. | `PRETTY_NAME` in `/etc/os-release` |
| `cores` | Number of CPU cores. | `getconf _NPROCESSORS_ONLN` |
| `uptime` | Seconds since the server started. | `/proc/uptime` |
| `cpu` | CPU use of all cores together, in percent, over one second. | `/proc/stat`, two readings a second apart |
| `mem.total`, `mem.used` | Memory, and memory in use (what is not available, as `free` counts it). | `/proc/meminfo` |
| `disks[]` | Per local filesystem: `mount`, `total`, `used`, as `df` reports them. At most 32. | `/proc/mounts` and `df -P -k` |
| `temp` | The hottest CPU sensor in °C. Left out when there is none, as on most virtual machines. | `/sys/class/hwmon`, else `/sys/class/thermal` |
| `containers[]` | Left out where there is no Docker. Per container, at most 200: | `docker ps`, `docker inspect`, `docker stats --no-stream` |
| | `name` and `image` | |
| | `state` (`running`, `restarting`, `exited`, `paused`, `created`, `removing`, `dead`) | |
| | `health` (`healthy`, `unhealthy`, `starting`, or `none` without a HEALTHCHECK) | |
| | `restarts` (Docker's restart count) and `started` (when it last started) | |
| | `cpu` (percent as `docker stats` shows it: 100 is one core), `mem` and `mem_limit` (0 when the container has no limit) | |

Local filesystems means ext2/3/4, XFS, Btrfs, ZFS, F2FS, JFS, ReiserFS, FAT, exFAT, NTFS and
bcachefs. Network shares are left out (a share that hangs would hang the report), and so are
`/proc`, `/sys`, `/dev`, `/run`, `/snap` and the layers of Docker, Podman and Kubernetes.

The report contains no process names, no user names, no file names, no IP addresses and no
contents of containers, environment variables or logs.

### What it never does

- It opens no port and listens on nothing.
- It never starts, stops, restarts or changes a container, and never changes anything else on the
  server. Towards Docker it only runs `docker ps`, `docker inspect` and `docker stats`.
- It writes only its own files listed above, and temporary files that it removes again.
- Once installed, the key never appears on a command line: it goes to curl on standard input. The install line itself carries it once, so it can show up in the shell history of whoever ran it.

## Limits and what happens above them

On the edit screen of the server, under **Limits**, each measure has two limits: **Degraded above**
and **Outage above**, in percent (temperature in °C). Leave a box empty to only show the number.

| Setting | Default | Meaning |
|---|---|---|
| CPU | 85% / 98% | All cores together. |
| RAM | 90% / 97% | Memory in use. |
| Disk | 90% / 98% | The disk under **Disk to watch**: one mount, or every disk, where the fullest counts. |
| Temperature | 80 °C / 90 °C | The hottest CPU sensor. A server without one has no Temperature row. |
| Too high for | 5 minutes | One busy moment changes nothing; this many minutes in a row above a limit does. |
| Then | Open an incident by itself | Or only change the status. |
| No report for | 3 minutes | Then the server counts as down. |

- Above **Degraded** for **Too high for** minutes, the server shows **Degraded performance**;
  above **Outage**, **Partial outage**. With **Open an incident by itself**, Pharos opens an incident
  such as "db-01: disk almost full", marked as by a check, and closes it once every measure has
  been under its degraded limit for 3 reports in a row.
- **No report for** minutes without a report and the server counts as down (Major outage), with
  an incident that closes on the next report: the agent or the whole machine has stopped.
- A server that never reported is not judged: nothing happens until the line ran on it.

These go through the same path as Pharos' own checks: subscribers and notification channels hear
about them, the uptime bar and the timeline show them, and an incident of a hidden component stays
off the public page.

On the Components screen each server has a strip with CPU, RAM, Disk and Temp: the number of now,
a bar with a mark where the limit is, and below it the limit, or in orange how long the measure has
been above it ("12 min above 90%").

## Docker containers

The panel **Containers on this server** on the edit screen lists every container the agent saw.
Tick the ones that should be components and save. They go into the service you choose (by default
a service called Containers, made when it is needed). A new container on the server appears in this
list, but **never becomes a component by itself**.

| The container is | Status |
|---|---|
| running (healthy, or without a HEALTHCHECK) | Operational |
| restarting, unhealthy or paused | Degraded performance |
| restarted more often in the last hour than **Restarts before it counts** (default 3) | Degraded performance |
| stopped (exited, dead, created) or gone from the server, for 2 reports in a row | **A stopped container is**: Major outage (default) or Partial outage, with an incident that closes after 3 good reports |
| on a server that stopped reporting, for 2 checks in a row | As for a stopped container |

Under each container the strip shows State, CPU, RAM (against the container's limit, or against the
memory of the server when it has none), Restarts and Health.

Untick a container and save to stop showing it: after a question, its component is deleted with its
history, the same way **Delete** does it. Deleting the server deletes its container components too.

## The public page

By default the public page shows a server like any other component: its name, its status and its
90 days of uptime. Tick **Show the numbers on the public page** to show its last 24 hours instead:

- In place of the uptime bars, a chart with two lines on one scale of 0 to 100%: CPU in the accent
  colour of the page, RAM in violet. Each point is the average of five minutes. Five minutes without
  a report leave a gap in the line; nothing is drawn across it.
- Beside it, where the uptime percentage stood, the numbers of now: "CPU 23%" and "RAM 61%".
- Under the name, "Disk 94% · Temp 54°C · Last 24 hours" (Temp only on a server with a sensor).
- Under the chart, its own time axis: four whole hours and "Now". The axis of the 90 days at the bottom
  stays as it is for every other row.
- Point at the chart, or tab to it and use the arrow keys (Page Up and Page Down jump an hour, Home
  and End go to the ends), to read the time and CPU and RAM at that moment. Times are in the time
  zone of the installation, as everywhere on the page.

The numbers of now and the numbers under the name show only while the agent reports; a server that
stopped keeps its chart, with the line ending where the reports stopped. The page brings the chart
and the numbers up to date with its refresh every 30 seconds, in place.

## History and storage

Each report is one row (CPU, RAM, the watched disk and temperature), about 76 bytes in SQLite with
its index. After two days each quarter hour keeps one row with the average of its reports, which
is all the 7 and 30 day charts show. Rows are kept as long as check results
(`PHAROS_CHECK_RESULT_DAYS`, 40 days by default); both happen every night. Twenty servers reporting
every minute come to about 130,000 rows, some 10 MB. The server and each ticked container also keep one check result per report, as a
check that runs every minute does.

The chart on the edit screen shows one measure over 24 hours (per 15 minutes), 7 days (per hour) or
30 days (per 6 hours).

## The endpoint

`POST /api/v1/agent/report` (see `docs/openapi.json`, operation `agentReport`):

- `Authorization: Bearer pa_…`, the key of one server component.
- Body at most 128 KiB; every field is bounded as in the table above, unknown fields are refused.
- 6 reports a minute per key, and 300 requests a minute per calling address.
- Answers: `204` stored; `401` unknown, renewed or malformed key (empty body); `403` the status page
  of the server is archived; `413` too large; `422` refused, without saying which field; `429` too many, or another report of the same server is being stored at that moment.
  Nothing that was sent is ever echoed back.

## When it does not report

Run `sudo pharos-agent once` on the server. It prints the report and what Pharos answered:

- *does not know this key*: the key was renewed or the component deleted. Copy the line again.
- *could not be reached*: the server cannot reach the address in the line (firewall, DNS, `APP_URL`).
- *refused the report*: download the agent again from your status page (the line does that).

`systemctl status pharos-agent.timer` shows whether the timer runs.
