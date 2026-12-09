#!/bin/sh
# Pharos host updater. Runs in the `updater` service of compose.yaml, next to app and scheduler.
#
# Install on the Updates screen writes storage/app/ota/update-request.json, which holds one
# version number and nothing else. This script takes that number, checks that it is a plain
# x.y.z newer than the release that runs, sets PHAROS_VERSION in the project's .env, pulls
# ghcr.io/solutionmax/pharos:<x.y.z> and recreates app and scheduler. When the new app does not
# turn healthy it puts the old .env back and starts the old release again.
#
# It holds the Docker socket: whoever controls it controls Docker on this host. So it takes
# nothing from the web app but that number. The number is matched against a fixed pattern
# before it is used anywhere; the file is never sourced, executed or followed when it is a
# link; the image name comes from this container's environment, never from the request. What
# this script writes for the app to read (heartbeat, progress, log) goes into a volume of its
# own that the app mounts read only, so the app cannot plant a link where it writes.
#
# The image ships this file as /usr/local/bin/pharos-updater; compose.yaml runs it in docker:cli.
set -uf
umask 022

UPDATER_VERSION=1
IMAGE="${PHAROS_UPDATER_IMAGE:-ghcr.io/solutionmax/pharos}"
STORAGE="${PHAROS_UPDATER_STORAGE:-/storage}"
OUT="${PHAROS_UPDATER_DIR:-/var/lib/pharos-updater}"
PROJECT="${PHAROS_UPDATER_PROJECT:-/project}"
WORK="${PHAROS_UPDATER_WORK:-/tmp/pharos-updater-work}"
INTERVAL="${PHAROS_UPDATER_INTERVAL:-5}"
HEALTH_TIMEOUT="${PHAROS_UPDATER_HEALTH_TIMEOUT:-180}"
HEALTH_POLL="${PHAROS_UPDATER_HEALTH_POLL:-3}"
ONCE="${PHAROS_UPDATER_ONCE:-0}"
SELF="${HOSTNAME:-$(hostname)}"
HEARTBEAT_EVERY=30
RECHECK_EVERY=600
LOG_MAX=65536
# A hang guard for every compose call; `up` waits for a healthy app when compose.yaml says so.
COMPOSE_TIMEOUT=600
REQUEST="$STORAGE/app/ota/update-request.json"
NUM='(0|[1-9][0-9]{0,5})'
STRICT="$NUM\\.$NUM\\.$NUM"

# Compose reads these from the process before .env: a value here would win over the edit below.
unset PHAROS_VERSION COMPOSE_FILE COMPOSE_PROJECT_NAME COMPOSE_PROFILES COMPOSE_ENV_FILES COMPOSE_PATH_SEPARATOR

PROBLEM=
TARGET=
FROM=
OLD_ID=
REASON=

# ---------- output for the app: its own volume, written whole and renamed ----------

clean() { # printable ASCII only, at most 300 characters, escaped for a JSON string
  printf '%s' "$1" | tr -cd ' -~' | cut -c1-300 | sed 's/\\/\\\\/g; s/"/\\"/g'
}

publish() { # file in $OUT, content
  tmp=$(mktemp "$OUT/.$1.XXXXXX") || return 1
  if printf '%s\n' "$2" > "$tmp" && chmod 644 "$tmp" && mv -f "$tmp" "$OUT/$1"; then return 0; fi
  rm -f "$tmp"
  return 1
}

log() {
  line="$(date -u +%Y-%m-%dT%H:%M:%SZ) $*"
  printf '%s\n' "$line"
  printf '%s\n' "$line" >> "$OUT/updater.log"
  if [ "$(wc -c < "$OUT/updater.log")" -gt "$LOG_MAX" ]; then
    tail -c $((LOG_MAX / 2)) "$OUT/updater.log" > "$OUT/.updater.log.cut" && mv -f "$OUT/.updater.log.cut" "$OUT/updater.log"
  fi
}

heartbeat() {
  publish updater.json "{\"seen_at\":$(date +%s),\"updater_version\":$UPDATER_VERSION,\"image\":\"$(clean "$IMAGE")\",\"problem\":\"$(clean "$PROBLEM")\"}"
}

progress() { # state, step, message
  publish update-progress.json "{\"state\":\"$1\",\"step\":\"$2\",\"version\":\"$TARGET\",\"from\":\"$FROM\",\"message\":\"$(clean "$3")\",\"at\":$(date +%s)}"
  log "$1 $2: $3"
}

# ---------- where this container belongs ----------

label() { docker inspect -f "{{index .Config.Labels \"com.docker.compose.$1\"}}" "$SELF" 2>/dev/null; }

identify() { # sets P, WD, DIR, FILES, ENVFILE; or PROBLEM
  P=$(label project) WD=$(label project.working_dir) files=$(label project.config_files) envfile=$(label project.environment_file)
  if ! printf '%s' "$P" | grep -Eqx '[a-z0-9][a-z0-9_-]{0,62}'; then
    PROBLEM="This container cannot read its own Compose labels, so it does not know which project to update. Is the Docker socket mounted?"
    return 1
  fi
  case "$WD" in
    /*) ;;
    *) PROBLEM="The Compose project has no usable working directory label."; return 1 ;;
  esac
  case "$WD$files" in
    *..*|*:*) PROBLEM="The project directory or a Compose file path contains '..' or ':'. Update by hand."; return 1 ;;
  esac
  # Compose resolves relative paths in compose.yaml against the host directory, so the
  # mounted project is made to appear under that same path in here.
  if [ "$WD" = "$PROJECT" ]; then DIR=$PROJECT
  elif [ -L "$WD" ] && [ "$(readlink "$WD")" = "$PROJECT" ]; then DIR=$WD
  elif [ ! -e "$WD" ] && mkdir -p "$(dirname "$WD")" && ln -s "$PROJECT" "$WD"; then DIR=$WD
  else DIR=$PROJECT
  fi
  FILES=
  oldifs=$IFS; IFS=,
  for f in $files; do
    case "$f" in
      "$WD"/*) FILES="$FILES${FILES:+:}$DIR/${f#"$WD"/}" ;;
      *) IFS=$oldifs; PROBLEM="A Compose file of this project lies outside its directory ($f), where the updater cannot see it."; return 1 ;;
    esac
  done
  IFS=$oldifs
  ENVFILE="$DIR/.env"
  if [ -n "$envfile" ] && [ "$envfile" != "$WD/.env" ]; then
    PROBLEM="This project was started with --env-file $envfile. The updater only edits .env in the project directory."
    return 1
  fi
  return 0
}

dc() { env COMPOSE_FILE="$FILES" COMPOSE_PATH_SEPARATOR=: timeout "$COMPOSE_TIMEOUT" docker compose --project-directory "$DIR" -p "$P" "$@"; }

preflight() { # whether an update could run at all, before anyone presses Install
  PROBLEM=
  if ! printf '%s' "$IMAGE" | grep -Eqx '[a-z0-9]([a-z0-9._/-]*[a-z0-9])?(:[0-9]{1,5}/[a-z0-9._/-]*[a-z0-9])?'; then
    PROBLEM="PHAROS_UPDATER_IMAGE must be an image name without tag or digest."
    return 1
  fi
  identify || return 1
  if [ ! -f "$ENVFILE" ]; then
    PROBLEM="There is no .env next to compose.yaml, so there is nowhere to set PHAROS_VERSION."
    return 1
  fi
  # The tag has to come from PHAROS_VERSION: try it with a value nobody uses.
  probe=$(PHAROS_VERSION=0.0.0-probe dc config --images app scheduler 2> "$WORK/config.err") && [ -n "$probe" ] || {
    PROBLEM="docker compose config failed: $(tail -n 1 "$WORK/config.err")"
    return 1
  }
  for line in $probe; do
    [ "$line" = "$IMAGE:0.0.0-probe" ] || {
      PROBLEM="compose.yaml runs $line for app or scheduler. The updater needs image: $IMAGE:\${PHAROS_VERSION} for both."
      return 1
    }
  done
  return 0
}

# ---------- what runs now ----------

app_container() {
  docker ps -aq --filter "label=com.docker.compose.project=$P" --filter label=com.docker.compose.service=app \
    --filter label=com.docker.compose.oneoff=False 2>/dev/null | head -n 1
}

image_version() { # the PHAROS_VERSION the image itself was built with
  docker image inspect -f '{{range .Config.Env}}{{println .}}{{end}}' "$1" 2>/dev/null | sed -n 's/^PHAROS_VERSION=//p' | head -n 1
}

running() { # sets FROM and OLD_ID from the app container's image, not from anything the app wrote
  id=$(app_container)
  [ -n "$id" ] || { REASON="there is no app container in project $P"; return 1; }
  OLD_ID=$(docker inspect -f '{{.Image}}' "$id" 2>/dev/null)
  v=$(image_version "$OLD_ID")
  printf '%s' "$v" | grep -Eqx "$STRICT(-[0-9A-Za-z.-]{1,40})?" || { REASON="the running image does not say which release it is"; return 1; }
  FROM=$v
}

newer() { # $1 strict x.y.z, $2 x.y.z or x.y.z-pre: true when $1 is the newer one
  core=${2%%-*}
  pre=; [ "$core" = "$2" ] || pre=1
  oldifs=$IFS; IFS=.
  # shellcheck disable=SC2086
  set -- $1 $core
  IFS=$oldifs
  [ "$1" -ne "$4" ] && { [ "$1" -gt "$4" ]; return; }
  [ "$2" -ne "$5" ] && { [ "$2" -gt "$5" ]; return; }
  [ "$3" -ne "$6" ] && { [ "$3" -gt "$6" ]; return; }
  [ -n "$pre" ]
}

# ---------- the request ----------

take_request() { # sets TARGET; true when there is a valid one. The file is gone afterwards.
  # The app owns storage: a folder on the way there that is a link could point anywhere in here.
  if [ -L "$STORAGE/app" ] || [ -L "$STORAGE/app/ota" ]; then
    [ -n "${LINKED:-}" ] || log "storage/app or storage/app/ota is a link; requests are ignored until it is a folder again"
    LINKED=1
    return 1
  fi
  LINKED=
  [ -L "$REQUEST" ] || [ -e "$REQUEST" ] || return 1
  TARGET= FROM=
  if [ -L "$REQUEST" ] || [ ! -f "$REQUEST" ]; then
    # rm -r: a folder left in its place would be refused again every few seconds.
    rm -rf "$REQUEST"
    progress failed check "The update request was refused: it is not a plain file."
    return 1
  fi
  body=$(timeout 5 head -c 256 "$REQUEST" 2>/dev/null | tr -d ' \t\r\n')
  rm -f "$REQUEST"
  # Exactly one key with one plain version: anything else, valid JSON or not, is refused.
  if ! printf '%s' "$body" | grep -Eqx "\\{\"version\":\"$STRICT\"\\}"; then
    progress failed check "The update request was refused: it must hold only a release number such as 1.5.1."
    return 1
  fi
  TARGET=$(printf '%s' "$body" | sed 's/^{"version":"\([0-9.]*\)"}$/\1/')
}

# ---------- the update ----------

# A copy that keeps owner and mode, filled and renamed over .env: a stop halfway never leaves half a file.
put_env() { # $1 the new content
  cp -p "$ENVFILE" "$ENVFILE.pharos-updater" && cat "$1" > "$ENVFILE.pharos-updater" && mv -f "$ENVFILE.pharos-updater" "$ENVFILE"
}

restore_env() { put_env "$WORK/env.orig"; }

set_version() {
  line='^[[:space:]]*(export[[:space:]]+)?PHAROS_VERSION[[:space:]]*='
  if grep -Eq "$line" "$ENVFILE"; then
    sed -E "s/$line.*/PHAROS_VERSION=$1/" "$ENVFILE" > "$WORK/env.new"
  else
    { cat "$ENVFILE"; [ -z "$(tail -c 1 "$ENVFILE")" ] || echo; echo "PHAROS_VERSION=$1"; } > "$WORK/env.new"
  fi
  put_env "$WORK/env.new"
}

wait_healthy() { # true when the app runs image $want and is healthy
  deadline=$(($(date +%s) + HEALTH_TIMEOUT))
  state=
  while :; do
    id=$(app_container)
    if [ -n "$id" ]; then
      state=$(docker inspect -f '{{.State.Status}} {{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}} {{.Image}}' "$id" 2>/dev/null)
      # shellcheck disable=SC2086
      set -- $state
      case "${1:-} ${2:-}" in
        'running healthy'|'running none') [ "${3:-}" = "$want" ] && return 0 ;;
        *' unhealthy') REASON="the app container reports unhealthy"; return 1 ;;
      esac
    fi
    if [ "$(date +%s)" -ge "$deadline" ]; then
      REASON="the app was not healthy after ${HEALTH_TIMEOUT}s (${state:-no container})"
      return 1
    fi
    sleep "$HEALTH_POLL"
  done
}

rollback() { # $1 why the new release failed
  why=$1
  progress running rollback "$TARGET did not start: $why. Putting $FROM back."
  restore_env
  dc up -d app scheduler > "$WORK/rollback.log" 2>&1 || log "rollback: $(tail -n 1 "$WORK/rollback.log")"
  want=$OLD_ID
  if wait_healthy; then
    progress failed rollback "$TARGET did not start: $why. $FROM was put back and runs again."
  else
    progress failed rollback "$TARGET did not start: $why. Putting $FROM back did not bring it up either: $REASON. See docker compose logs app."
  fi
}

update() {
  progress running check "Checking the request for $TARGET"
  if ! preflight; then progress failed check "Nothing was changed: $PROBLEM"; return; fi
  if ! running; then progress failed check "Nothing was changed: $REASON."; return; fi
  if ! newer "$TARGET" "$FROM"; then
    progress failed check "$TARGET is not newer than $FROM, which runs now. Nothing was changed."
    return
  fi
  ref="$IMAGE:$TARGET"
  cp "$ENVFILE" "$WORK/env.orig" || { progress failed check "Could not read $ENVFILE. Nothing was changed."; return; }
  set_version "$TARGET"
  images=$(dc config --images app scheduler 2> "$WORK/config.err")
  if [ -z "$images" ]; then
    restore_env
    progress failed check "docker compose config failed: $(tail -n 1 "$WORK/config.err"). Nothing was changed."
    return
  fi
  for line in $images; do
    if [ "$line" != "$ref" ]; then
      restore_env
      progress failed check "compose.yaml resolves to $line instead of $ref. Nothing was changed."
      return
    fi
  done

  progress running pull "Pulling $ref"
  if ! out=$(dc pull --quiet app scheduler 2>&1); then
    if docker image inspect "$ref" > /dev/null 2>&1; then
      log "pull failed, using $ref that is already on this host: $(printf '%s' "$out" | tail -n 1)"
    else
      restore_env
      progress failed pull "Could not pull $ref: $(printf '%s' "$out" | tail -n 1). Nothing was changed."
      return
    fi
  fi
  want=$(docker image inspect -f '{{.Id}}' "$ref" 2>/dev/null)
  if [ "$(image_version "$ref")" != "$TARGET" ]; then
    restore_env
    progress failed pull "$ref says it is release '$(image_version "$ref")', not $TARGET. Nothing was changed."
    return
  fi

  progress running restart "Starting $TARGET"
  if ! dc up -d app scheduler > "$WORK/up.log" 2>&1; then
    rollback "docker compose up failed ($(tail -n 1 "$WORK/up.log"))"
    return
  fi
  progress running health "Waiting for $TARGET to answer"
  if ! wait_healthy; then
    rollback "$REASON"
    return
  fi
  rm -f "$WORK/env.orig"
  progress done done "Pharos $TARGET runs."
  ADOPT=$ref
}

# ---------- a newer updater ships with a newer image ----------

adopt() { # $1 image: when its updater script is newer than this one, hand over to it
  docker run --rm --network none --entrypoint cat "$1" /usr/local/bin/pharos-updater > "$WORK/next" 2>/dev/null || return 0
  next=$(sed -n 's/^UPDATER_VERSION=\([0-9]\{1,6\}\)$/\1/p' "$WORK/next" | head -n 1)
  [ -n "$next" ] && [ "$next" -gt "$UPDATER_VERSION" ] || return 0
  sh -n "$WORK/next" || { log "the updater script in $1 does not parse; keeping version $UPDATER_VERSION"; return 0; }
  log "updater $next from $1 takes over from $UPDATER_VERSION"
  exec sh "$WORK/next"
}

# ---------- the loop ----------

trap 'exit 0' TERM INT
mkdir -p "$OUT" "$WORK" && chmod 700 "$WORK" || { echo "pharos-updater: cannot write $OUT or $WORK" >&2; exit 1; }
log "updater $UPDATER_VERSION started for image $IMAGE"
preflight || log "not ready: $PROBLEM"
heartbeat
if [ -z "$PROBLEM" ] && [ ! -e "$REQUEST" ] && running; then adopt "$OLD_ID"; fi
next_beat=$(($(date +%s) + HEARTBEAT_EVERY))
next_check=$(($(date +%s) + RECHECK_EVERY))
while :; do
  if take_request; then
    log "request for $TARGET"
    # A pull and the health wait take minutes: the heartbeat goes on meanwhile, so the screen
    # keeps seeing a connected updater. Stopped before adopt(), whose exec would orphan it.
    ( while sleep "$HEARTBEAT_EVERY"; do heartbeat; done ) &
    beat=$!
    ADOPT=
    update
    kill "$beat" 2>/dev/null
    [ -z "$ADOPT" ] || adopt "$ADOPT"
    preflight || log "not ready: $PROBLEM"
    heartbeat
  fi
  now=$(date +%s)
  if [ "$now" -ge "$next_check" ]; then
    preflight || log "not ready: $PROBLEM"
    next_check=$((now + RECHECK_EVERY))
  fi
  if [ "$now" -ge "$next_beat" ]; then
    heartbeat
    next_beat=$((now + HEARTBEAT_EVERY))
  fi
  [ "$ONCE" = 1 ] && exit 0
  sleep "$INTERVAL" &
  wait $!
done
