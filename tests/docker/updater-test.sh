#!/bin/sh
# The host updater (docker/updater.sh) against a fake `docker` that records every call.
#
#   sh tests/docker/updater-test.sh        exit 0 when every case passes
#
# Runs on the shell the CI and the release machine have (dash) and on the BusyBox of the
# docker:cli image. Each case gets a fresh project directory, storage volume and updater volume.
set -u
HERE=$(cd "$(dirname "$0")" && pwd)
SCRIPT="$HERE/../../docker/updater.sh"
ROOT=$(mktemp -d "${TMPDIR:-/tmp}/pharos-updater-test.XXXXXX")
trap 'rm -rf "$ROOT"' EXIT
failures=0
passes=0

# ---------- the fake docker ----------
mkdir -p "$ROOT/bin"
cat > "$ROOT/bin/docker" <<'FAKE'
#!/bin/sh
# Answers the calls the updater makes, from the state files in $FAKE. Every call is logged.
S="$FAKE/state"
echo "$*" >> "$FAKE/calls.log"
env_version() { sed -n 's/^PHAROS_VERSION=//p' "$FAKE/project/.env" | tail -n 1; }
image_for() { echo "${UPDATER_IMAGE_SEEN:-ghcr.io/solutionmax/pharos}:$1"; }
case "$1" in
  inspect)
    shift; [ "$1" = -f ] || exit 1; format=$2; id=$3
    case "$format" in
      *com.docker.compose.project.working_dir*) [ "$id" = updater1 ] && cat "$S/working_dir" ;;
      *com.docker.compose.project.config_files*) [ "$id" = updater1 ] && cat "$S/config_files" ;;
      *com.docker.compose.project.environment_file*) [ "$id" = updater1 ] && cat "$S/environment_file" 2>/dev/null; true ;;
      *com.docker.compose.project*) [ "$id" = updater1 ] && cat "$S/project" ;;
      *State.Status*) printf 'running %s %s\n' "$(cat "$S/health")" "$(cat "$S/app_image")" ;;
      *.Image*) cat "$S/app_image" ;;
      *) exit 1 ;;
    esac ;;
  ps) cat "$S/app_id" ;;
  image)
    shift; [ "$1" = inspect ] || exit 1; shift
    format=; [ "$1" = -f ] && { format=$2; shift 2; }
    ref=$1
    case "$ref" in
      sha256:old) id=sha256:old; v=$(cat "$S/old_version") ;;
      sha256:new|*:1.5.1) id=sha256:new; v=1.5.1 ;;
      *) exit 1 ;;
    esac
    [ -f "$S/no_local_image" ] && [ "$id" = sha256:new ] && exit 1
    case "$format" in
      *Config.Env*) printf 'PATH=/usr/bin\nPHAROS_VERSION=%s\n' "$v" ;;
      *.Id*) echo "$id" ;;
      *) echo '[]' ;;
    esac ;;
  run) [ -f "$S/next_script" ] && cat "$S/next_script" && exit 0; exit 1 ;;
  compose)
    shift
    while [ $# -gt 0 ]; do
      case "$1" in --project-directory|-p) shift 2 ;; *) break ;; esac
    done
    echo "COMPOSE_FILE=${COMPOSE_FILE:-}" >> "$FAKE/compose-env.log"
    case "$1" in
      config)
        # The process environment wins over .env, as in Compose itself.
        v=${PHAROS_VERSION:-$(env_version)}; v=${v:-latest}
        [ -f "$S/pinned" ] && v=1.5.0
        image_for "$v"; image_for "$v" ;;
      pull) [ -f "$S/pull_fails" ] && { echo 'manifest unknown' >&2; exit 1; }; exit 0 ;;
      up)
        v=$(env_version)
        if [ "$v" = 1.5.1 ]; then echo sha256:new > "$S/app_image"; else echo sha256:old > "$S/app_image"; fi
        if [ -f "$S/bad_version" ] && [ "$v" = "$(cat "$S/bad_version")" ]; then echo unhealthy > "$S/health"; else echo healthy > "$S/health"; fi
        exit 0 ;;
      *) exit 1 ;;
    esac ;;
  *) exit 1 ;;
esac
FAKE
chmod +x "$ROOT/bin/docker"

# ---------- one case ----------
setup() { # a fresh world: project with .env, the app's storage, the updater's own volume
  CASE="$ROOT/case.$((passes + failures))"
  rm -rf "$CASE"; mkdir -p "$CASE/project" "$CASE/storage/app/ota" "$CASE/out" "$CASE/state" "$CASE/work"
  printf 'APP_KEY=base64:keep-me\nPHAROS_PORT=8080\n' > "$CASE/project/.env"
  echo 'services: {}' > "$CASE/project/compose.yaml"
  printf '%s' pharos-test > "$CASE/state/project"
  printf '%s' "$CASE/project" > "$CASE/state/working_dir"
  printf '%s' "$CASE/project/compose.yaml" > "$CASE/state/config_files"
  echo appid > "$CASE/state/app_id"
  echo sha256:old > "$CASE/state/app_image"
  echo 1.5.0 > "$CASE/state/old_version"
  echo healthy > "$CASE/state/health"
  : > "$CASE/calls.log"
}
request() { printf '%s' "$1" > "$CASE/storage/app/ota/update-request.json"; }
run_updater() {
  FAKE="$CASE" PATH="$ROOT/bin:$PATH" HOSTNAME=updater1 \
  PHAROS_UPDATER_STORAGE="$CASE/storage" PHAROS_UPDATER_DIR="$CASE/out" PHAROS_UPDATER_PROJECT="$CASE/project" \
  PHAROS_UPDATER_WORK="$CASE/work" PHAROS_UPDATER_ONCE=1 PHAROS_UPDATER_INTERVAL=0 PHAROS_UPDATER_HEALTH_POLL=0 \
  PHAROS_UPDATER_HEALTH_TIMEOUT=2 "$@" sh "$SCRIPT" > "$CASE/stdout.log" 2>&1
}
progress() { cat "$CASE/out/update-progress.json" 2>/dev/null; }
calls() { cat "$CASE/calls.log"; }

ok() { passes=$((passes + 1)); printf 'ok   %s\n' "$1"; }
fail() { failures=$((failures + 1)); printf 'FAIL %s: %s\n' "$1" "$2"; sed 's/^/     | /' "$CASE/stdout.log" 2>/dev/null | tail -n 15; }
check() { # name, then a shell condition
  name=$1; shift
  if eval "$*"; then return 0; fi
  fail "$name" "$*"; return 1
}

# ---------- cases ----------
setup; request '{"version":"1.5.1"}'; run_updater
name='a newer version is pulled and started, in that order, with only PHAROS_VERSION changed'
check "$name" 'grep -q "config --images app scheduler" "$CASE/calls.log"' &&
check "$name" '[ "$(grep -E " (pull|up) " "$CASE/calls.log" | sed -E "s/.* (pull|up) .*/\1/" | tr "\n" " ")" = "pull up " ]' &&
check "$name" 'grep -q "pull --quiet app scheduler" "$CASE/calls.log" && grep -q "up -d app scheduler" "$CASE/calls.log"' &&
check "$name" '[ "$(cat "$CASE/project/.env")" = "$(printf "APP_KEY=base64:keep-me\nPHAROS_PORT=8080\nPHAROS_VERSION=1.5.1")" ]' &&
check "$name" 'progress | grep -q "\"state\":\"done\""' &&
check "$name" 'progress | grep -q "\"version\":\"1.5.1\"" && progress | grep -q "\"from\":\"1.5.0\""' &&
check "$name" '[ ! -e "$CASE/storage/app/ota/update-request.json" ]' &&
check "$name" 'grep -q "\"seen_at\":[0-9]" "$CASE/out/updater.json" && grep -q "\"updater_version\":1" "$CASE/out/updater.json"' &&
check "$name" 'grep -q "\"problem\":\"\"" "$CASE/out/updater.json"' &&
check "$name" 'grep -q "1.5.1" "$CASE/out/updater.log"' &&
check "$name" 'grep -q "COMPOSE_FILE=$CASE/project/compose.yaml" "$CASE/compose-env.log"' && ok "$name"

setup; printf 'APP_KEY=x\nPHAROS_VERSION=1.5.0\nTRUSTED_PROXIES=10.0.0.1\n' > "$CASE/project/.env"; request '{ "version": "1.5.1" }'; run_updater
name='an existing PHAROS_VERSION line is replaced and nothing else moves'
check "$name" '[ "$(cat "$CASE/project/.env")" = "$(printf "APP_KEY=x\nPHAROS_VERSION=1.5.1\nTRUSTED_PROXIES=10.0.0.1")" ]' &&
check "$name" 'progress | grep -q "\"state\":\"done\""' && ok "$name"

for bad in '{"version":"1.5.1; rm -rf /"}' '{"version":"../x"}' '{"version":"1.5.0"}' '{"version":"latest"}' \
           '{"version":"1.4.9"}' '{"version":"1.5.1-beta.1"}' '{"version":"01.5.1"}' '{"version":"1.5.1","image":"evil/x"}' \
           '{"version":"$(touch /tmp/pwned)"}' 'not json at all' ''; do
  setup; cp "$CASE/project/.env" "$CASE/env.before"; request "$bad"; run_updater
  name="refused without a docker pull or up: $bad"
  check "$name" '! grep -Eq " (pull|up) " "$CASE/calls.log"' &&
  check "$name" 'cmp -s "$CASE/project/.env" "$CASE/env.before"' &&
  check "$name" 'progress | grep -q "\"state\":\"failed\""' &&
  check "$name" '[ ! -e "$CASE/storage/app/ota/update-request.json" ]' &&
  check "$name" '[ ! -e /tmp/pwned ]' && ok "$name"
done

setup; cp "$CASE/project/.env" "$CASE/env.before"; printf '{"version":"1.5.1"}' > "$CASE/elsewhere.json"
ln -s "$CASE/elsewhere.json" "$CASE/storage/app/ota/update-request.json"; run_updater
name='a request that is a symlink is never followed'
check "$name" '! grep -Eq " (pull|up) " "$CASE/calls.log"' &&
check "$name" 'cmp -s "$CASE/project/.env" "$CASE/env.before"' &&
check "$name" '[ -f "$CASE/elsewhere.json" ] && [ ! -L "$CASE/storage/app/ota/update-request.json" ]' && ok "$name"

setup; mkdir -p "$CASE/elsewhere"; printf '{"version":"1.5.1"}' > "$CASE/elsewhere/update-request.json"
rm -rf "$CASE/storage/app/ota"; ln -s "$CASE/elsewhere" "$CASE/storage/app/ota"; run_updater
name='a storage folder that is a link is not followed'
check "$name" '! grep -Eq " (pull|up) " "$CASE/calls.log"' &&
check "$name" '[ -f "$CASE/elsewhere/update-request.json" ]' &&
check "$name" 'grep -q "is a link" "$CASE/out/updater.log"' && ok "$name"

setup; mkdir -p "$CASE/storage/app/ota/update-request.json/x"; run_updater
name='a folder in place of the request is refused once and removed'
check "$name" '! grep -Eq " (pull|up) " "$CASE/calls.log"' &&
check "$name" '[ ! -e "$CASE/storage/app/ota/update-request.json" ]' &&
check "$name" 'progress | grep -q "not a plain file"' && ok "$name"

setup; chmod 600 "$CASE/project/.env"; request '{"version":"1.5.1"}'; run_updater
name='the .env edit keeps its mode and leaves no temporary file'
check "$name" 'progress | grep -q "\"state\":\"done\""' &&
check "$name" '[ "$(stat -c %a "$CASE/project/.env")" = 600 ]' &&
check "$name" '[ ! -e "$CASE/project/.env.pharos-updater" ]' && ok "$name"

setup; cp "$CASE/project/.env" "$CASE/env.before"; echo 1.5.1 > "$CASE/state/bad_version"; request '{"version":"1.5.1"}'; run_updater
name='a new version that does not turn healthy is rolled back to the old .env'
check "$name" '[ "$(grep -c " up -d app scheduler" "$CASE/calls.log")" = 2 ]' &&
check "$name" 'cmp -s "$CASE/project/.env" "$CASE/env.before"' &&
check "$name" '[ "$(cat "$CASE/state/app_image")" = sha256:old ]' &&
check "$name" 'progress | grep -q "\"state\":\"failed\"" && progress | grep -q "1.5.0 was put back"' && ok "$name"

setup; cp "$CASE/project/.env" "$CASE/env.before"; touch "$CASE/state/pinned"; request '{"version":"1.5.1"}'; run_updater
name='a compose file that does not take the tag from PHAROS_VERSION is refused before pulling'
check "$name" '! grep -Eq " (pull|up) " "$CASE/calls.log"' &&
check "$name" 'cmp -s "$CASE/project/.env" "$CASE/env.before"' &&
check "$name" 'grep -q "PHAROS_VERSION" "$CASE/out/updater.json"' && ok "$name"

setup; cp "$CASE/project/.env" "$CASE/env.before"; touch "$CASE/state/pull_fails" "$CASE/state/no_local_image"; request '{"version":"1.5.1"}'; run_updater
name='a failed pull without the image on the host stops before anything restarts'
check "$name" 'grep -q " pull " "$CASE/calls.log" && ! grep -q " up " "$CASE/calls.log"' &&
check "$name" 'cmp -s "$CASE/project/.env" "$CASE/env.before"' &&
check "$name" 'progress | grep -q "\"state\":\"failed\""' && ok "$name"

setup; request '{"version":"1.5.1"}'; UPDATER_IMAGE_SEEN=127.0.0.1:5000/pharos-test; export UPDATER_IMAGE_SEEN
run_updater env PHAROS_UPDATER_IMAGE=127.0.0.1:5000/pharos-test; unset UPDATER_IMAGE_SEEN
name='the image name comes from the updater environment only'
check "$name" 'progress | grep -q "\"state\":\"done\""' &&
check "$name" 'grep -q "\"image\":\"127.0.0.1:5000/pharos-test\"" "$CASE/out/updater.json"' && ok "$name"

for image in 'evil/x:latest' 'evil/x@sha256:abc' 'Evil Image'; do
  setup; request '{"version":"1.5.1"}'; run_updater env PHAROS_UPDATER_IMAGE="$image"
  name="an image name with a tag, digest or odd characters is refused: $image"
  check "$name" '! grep -Eq " (pull|up) " "$CASE/calls.log"' &&
  check "$name" '! grep -q "\"problem\":\"\"" "$CASE/out/updater.json"' && ok "$name"
done

setup; rm "$CASE/state/project"; request '{"version":"1.5.1"}'; run_updater
name='without its compose labels the updater reports a problem and changes nothing'
check "$name" '! grep -Eq " (pull|up) " "$CASE/calls.log"' &&
check "$name" 'grep -q "\"problem\":\"[^\"]" "$CASE/out/updater.json"' && ok "$name"

setup; printf '%s' "$CASE/other.env" > "$CASE/state/environment_file"; request '{"version":"1.5.1"}'; run_updater
name='an env file outside the project directory is not edited'
check "$name" '! grep -Eq " (pull|up) " "$CASE/calls.log"' &&
check "$name" 'grep -q "env" "$CASE/out/updater.json"' && ok "$name"

setup; printf '%s' "$CASE/hostside/pharos" > "$CASE/state/working_dir"; printf '%s' "$CASE/hostside/pharos/compose.yaml" > "$CASE/state/config_files"
request '{"version":"1.5.1"}'; run_updater
name='the host path of the project is made to point at the mounted project'
check "$name" '[ -L "$CASE/hostside/pharos" ] && [ "$(readlink "$CASE/hostside/pharos")" = "$CASE/project" ]' &&
check "$name" 'grep -q "COMPOSE_FILE=$CASE/hostside/pharos/compose.yaml" "$CASE/compose-env.log"' &&
check "$name" 'progress | grep -q "\"state\":\"done\""' && ok "$name"

setup; printf '%s\n' '#!/bin/sh' 'UPDATER_VERSION=99' 'touch "$PHAROS_UPDATER_WORK/adopted"' > "$CASE/state/next_script"
request '{"version":"1.5.1"}'; run_updater
name='after an update the updater hands over to the newer script in the new image'
check "$name" 'progress | grep -q "\"state\":\"done\""' &&
check "$name" '[ -f "$CASE/work/adopted" ]' && ok "$name"

setup; printf '%s\n' '#!/bin/sh' 'UPDATER_VERSION=1' 'touch "$PHAROS_UPDATER_WORK/adopted"' > "$CASE/state/next_script"; run_updater
name='a script that is not newer is not adopted'
check "$name" '[ ! -f "$CASE/work/adopted" ]' && ok "$name"

setup; for i in $(seq 1 3000); do echo "old line $i of the log, padded to make it long enough"; done > "$CASE/out/updater.log"; run_updater
name='the log stays bounded'
check "$name" '[ "$(wc -c < "$CASE/out/updater.log")" -le 65536 ]' && ok "$name"

echo
echo "$passes passed, $failures failed"
[ "$failures" = 0 ]
