# Updates

Every hour Pharos asks `https://pharos.solutionmax.net/releases/latest.json` for the newest
release. That manifest is signed; Pharos installs nothing whose signature it cannot check, and
nothing older than what runs. **Updates** in the admin shows the release, its notes and an
**Install** button.

## Shared hosting and a server of your own

Install downloads the release zip, checks its signed checksum, keeps a copy of the current code
and database in `storage/app/backups`, puts the new files in place and runs the migrations.
**Roll back** on the same screen puts a copy back. `php artisan pharos:update` does the same from
a shell.

## Docker

The code comes from the image, so the app cannot replace its own files, and it does not hold the
Docker socket. The `updater` service in `compose.yaml` does the work on the host. With it running,
Install on the Updates screen goes like this:

1. Pharos checks the signed manifest and that the release is newer than the one that runs.
2. It copies the database to `storage/app/backups/<version>-<date>` (SQLite, or MySQL with
   `mysqldump`; for any other database take a dump yourself first).
3. It writes the release number, and nothing else, to `storage/app/ota/update-request.json`.
4. The updater picks it up within a few seconds. It accepts only a plain `x.y.z` newer than the
   release of the running image, sets `PHAROS_VERSION` in `.env` (the line is added when it is
   missing; every other line stays as it was), pulls `ghcr.io/solutionmax/pharos:<x.y.z>` and
   recreates `app` and `scheduler`.
5. It waits up to three minutes for the new app container to report healthy. If it does not, it
   puts the old `.env` back, starts the old release again and reports why.

The screen follows each step and reloads once the new version answers. The app is away for about
a minute while its container is replaced. `php artisan pharos:update` in the container asks the
updater the same way:

```bash
docker compose exec -u www-data app php artisan pharos:update
```

### What the updater reports

The updater writes three files into its own volume, `pharos-updater`, which the app mounts read
only at `/var/lib/pharos-updater`:

| File | What is in it |
|------|---------------|
| `updater.json` | A heartbeat every 30 seconds, and the problem that would stop an update, if any |
| `update-progress.json` | The step of the current or last update: check, pull, restart, health, rollback, done |
| `updater.log` | What it did, at most 64 KB; the same lines are in `docker compose logs updater` |

Without a heartbeat of the last two minutes the Updates screen shows no Install button but the
one time step below and the command to update by hand. When the updater runs but reports a
problem (no `.env`, a `compose.yaml` that names a fixed tag instead of `${PHAROS_VERSION}`, a
project started with `--env-file`), the screen names it and offers no button.

### An install from before 1.5.1

It has no updater service yet. In the directory with your `compose.yaml` and `.env`, take the
current `compose.yaml` once and start it:

```bash
# installed with the installer: run it again
curl -fsSL https://pharos.solutionmax.net/get | sh
# a clone of the repository
git pull && docker compose pull && docker compose up -d
# only compose.yaml and .env
curl -fsSLo compose.yaml https://raw.githubusercontent.com/Solutionmax/pharos/main/compose.yaml
docker compose pull && docker compose up -d
```

If your `.env` has a `PHAROS_VERSION=` line, set it to the newest release first, or remove it:
the updater reads its script from the image that line names, and releases before 1.5.1 do not
carry one. The installer does this for you.

From then on a new release brings its own updater along: the script is part of the image
(`/usr/local/bin/pharos-updater`, from `docker/updater.sh`), and after an update the updater hands
over to the one in the new image when that is a newer version.

### The Docker socket

The updater mounts `/var/run/docker.sock`. Whoever controls that socket controls the host, so the
updater is written as if the web app could be taken over:

- It reads one thing from the app: a file of at most 256 bytes that must be exactly
  `{"version":"x.y.z"}`. Anything else, a link instead of a file, or a link on the way to it, is
  refused. The content is never run, sourced or passed to a shell.
- The release must be newer than the one in the running image; the app's word is not taken for
  that.
- The image name is fixed (`ghcr.io/solutionmax/pharos`). Only the updater's own environment can
  change it (`PHAROS_UPDATER_IMAGE`), never the request.
- What it writes goes into its own volume, which the app can only read.
- It has no network of its own (`network_mode: none`); Docker pulls the image.
- It trusts the registry, as a manual `docker compose pull` does: what
  `ghcr.io/solutionmax/pharos` holds under a newer release number is what runs.

To run without it, switch it off in a `compose.override.yaml` next to `compose.yaml`, which a new
`compose.yaml` leaves alone:

```yaml
services:
  updater:
    profiles: [manual]
```

Then `docker compose rm -sf updater`, and update by hand:

```bash
docker compose pull && docker compose up -d
```

If `PHAROS_VERSION` is set in `.env`, change it to the new release first.
