#!/bin/sh
# Pharos server agent. Linux only.
#
# Sends CPU, RAM, disk and temperature of this server, and the Docker containers on it,
# to a Pharos status page once a minute. It only sends out: it opens no port, and it
# reads from Docker without ever starting, stopping or changing a container.
#
#   curl -fsSL https://status.example.com/agent | sudo sh -s -- pa_KEY     install (or install a new key)
#   curl -fsSL https://status.example.com/agent | sh -s -- once pa_KEY     one report, nothing installed
#   pharos-agent once        send one report now and print what was sent
#   pharos-agent uninstall   remove the agent, its timer and its key
#
# Installed, it is /usr/local/bin/pharos-agent, its key is in /etc/pharos-agent.conf
# (readable by root only), and systemd runs it every minute (cron where there is no systemd).
set -u
# Plain ASCII and a decimal point, whatever the locale of whoever runs it.
LC_ALL=C
export LC_ALL

# Written in by the status page that served this file.
PHAROS_URL=''
PHAROS_KEY=''

BIN=/usr/local/bin/pharos-agent
CONF=/etc/pharos-agent.conf
UNIT=/etc/systemd/system/pharos-agent
CRON=/etc/cron.d/pharos-agent
CRONTAB=/etc/crontabs/root
CRONLINE="* * * * * $BIN run >/dev/null 2>&1"

say() { printf '%s\n' "$*"; }
fail() { printf 'pharos-agent: %s\n' "$*" >&2; exit 1; }

# Runs a command for at most $1 seconds where timeout(1) exists.
limited() {
  limit=$1; shift
  if command -v timeout >/dev/null 2>&1; then timeout "$limit" "$@"; else "$@"; fi
}

valid_key() { printf '%s' "$1" | grep -Eq '^pa_[A-Za-z0-9]{32}$'; }

# Address and key from the installed configuration; the address written into this file wins
# only while nothing is installed.
read_conf() {
  [ -r "$CONF" ] || return 0
  conf_url=$(sed -n "s/^PHAROS_URL='\\(.*\\)'\$/\\1/p" "$CONF")
  conf_key=$(sed -n "s/^PHAROS_KEY='\\(.*\\)'\$/\\1/p" "$CONF")
  [ -n "$conf_url" ] && PHAROS_URL=$conf_url
  [ -n "$conf_key" ] && PHAROS_KEY=$conf_key
  return 0
}

# ---- what it reads ------------------------------------------------------------------
#
# Every number leaves awk through printf "%.0f" (or "%.1f"), never print or %d: the mawk
# of Debian and Ubuntu prints a number above 2^31 as 4.16545e+09 and clamps %d at
# 2147483647, and busybox awk turns %d above 2^31 negative. Jiffies pass 2^31 after a
# few weeks of uptime, and a disk above 2 TiB has more KiB than that.

# Percent of all cores together, from two readings of /proc/stat a second apart.
cpu_percent() {
  first=$(awk '/^cpu /{printf "%.0f %.0f\n", $2+$3+$4+$5+$6+$7+$8+$9, $5+$6; exit}' /proc/stat)
  sleep 1
  second=$(awk '/^cpu /{printf "%.0f %.0f\n", $2+$3+$4+$5+$6+$7+$8+$9, $5+$6; exit}' /proc/stat)
  printf '%s %s\n' "$first" "$second" | awk '{t=$3-$1; i=$4-$2; if (t <= 0) {print "0.0"} else {v=(t-i)*100/t; if (v < 0) v=0; if (v > 100) v=100; printf "%.1f\n", v}}'
}

# Total and used memory in KiB; used is what is not available, as free(1) counts it.
memory_kib() {
  awk '/^MemTotal:/{t=$2} /^MemAvailable:/{a=$2; have=1} /^MemFree:/{f=$2} /^Buffers:/{b=$2} /^Cached:/{c=$2}
       END{if (!have) a=f+b+c; if (a > t) a=t; printf "%.0f %.0f\n", t, t-a}' /proc/meminfo
}

# Local filesystems only: no network shares (a hung share would hang df), no pseudo or
# container layers. One line per device: "<used KiB> <size KiB> <mount>", at most 32.
disk_lines() {
  awk '$3 ~ /^(ext2|ext3|ext4|xfs|btrfs|zfs|f2fs|jfs|reiserfs|vfat|exfat|ntfs|ntfs3|fuseblk|bcachefs)$/ &&
       $2 !~ /^\/(proc|sys|dev|run|snap|var\/lib\/docker|var\/lib\/containers|var\/lib\/kubelet)(\/|$)/ &&
       !seen[$1]++ {print $2}' /proc/mounts | head -n 32 | while IFS= read -r raw; do
    # /proc/mounts writes a space as \040.
    mnt=$(printf '%b' "$(printf '%s' "$raw" | sed 's/\\\([0-7][0-7][0-7]\)/\\0\1/g')")
    limited 5 df -P -k "$mnt" 2>/dev/null | awk -v m="$raw" 'NR==2 && $3+$4 > 0 {printf "%.0f %.0f %s\n", $3, $3+$4, m}'
  done
}

# The hottest CPU sensor in degrees, or nothing: most virtual machines have none.
temperature() {
  for dir in /sys/class/hwmon/hwmon*; do
    [ -r "$dir/name" ] || continue
    case $(cat "$dir/name" 2>/dev/null) in
      coretemp|k10temp|zenpower|cpu_thermal|cpu-thermal|soc_thermal|x86_pkg_temp) ;;
      *) continue ;;
    esac
    for f in "$dir"/temp*_input; do [ -r "$f" ] && cat "$f" 2>/dev/null; done
  done | awk 'BEGIN{m=""} $1 ~ /^-?[0-9]+$/ {v=$1/1000; if (v > -50 && v < 150 && (m == "" || v > m)) m=v} END{if (m != "") printf "%.1f\n", m}' > "$work/temp"
  if [ ! -s "$work/temp" ]; then
    for zone in /sys/class/thermal/thermal_zone*; do
      [ -r "$zone/temp" ] || continue
      case $(cat "$zone/type" 2>/dev/null) in
        x86_pkg_temp|*cpu*|*soc*|acpitz) cat "$zone/temp" 2>/dev/null ;;
      esac
    done | awk 'BEGIN{m=""} $1 ~ /^-?[0-9]+$/ {v=$1/1000; if (v > -50 && v < 150 && (m == "" || v > m)) m=v} END{if (m != "") printf "%.1f\n", m}' > "$work/temp"
  fi
  cat "$work/temp"
}

# The containers as a JSON array, through the docker command, read only. Nothing when
# Docker is not there or does not answer in time.
containers_json() {
  command -v docker >/dev/null 2>&1 || return 1
  [ -S /var/run/docker.sock ] || [ -n "${DOCKER_HOST:-}" ] || return 1
  limited 10 docker ps -aq --no-trunc > "$work/ids" 2>/dev/null || return 1
  if [ ! -s "$work/ids" ]; then
    printf '[]'
    return 0
  fi
  # shellcheck disable=SC2046
  # .State as JSON: newer Docker refuses .State.Health on a container without a HEALTHCHECK.
  limited 15 docker inspect --format '{{.Id}}	{{.Name}}	{{.Config.Image}}	{{.State.Status}}	{{.RestartCount}}	{{.State.StartedAt}}	{{.HostConfig.Memory}}	{{json .State}}' $(head -n 200 "$work/ids") > "$work/inspect" 2>/dev/null || return 1
  limited 20 docker stats --no-stream --no-trunc --format '{{.ID}}	{{.CPUPerc}}	{{.MemUsage}}' > "$work/stats" 2>/dev/null || : > "$work/stats"
  awk -F '	' -v cores="$cores" '
    function kib(s,   n, u) {
      n = s; sub(/[A-Za-z]+$/, "", n); u = s; sub(/^[0-9.]+/, "", u)
      if (u == "B") return n / 1024
      if (u == "KiB" || u == "kB") return n * (u == "kB" ? 1000 / 1024 : 1)
      if (u == "MiB") return n * 1024
      if (u == "MB") return n * 1000000 / 1024
      if (u == "GiB") return n * 1048576
      if (u == "GB") return n * 1000000000 / 1024
      if (u == "TiB") return n * 1073741824
      if (u == "TB") return n * 1000000000000 / 1024
      return -1
    }
    function epoch(s,   y, m, d, era, yoe, doy, doe) {
      if (s !~ /^[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]T[0-9][0-9]:[0-9][0-9]:[0-9][0-9]/) return "null"
      y = substr(s, 1, 4) + 0; m = substr(s, 6, 2) + 0; d = substr(s, 9, 2) + 0
      if (y < 1971) return "null"
      y -= (m <= 2); era = int(y / 400); yoe = y - era * 400
      doy = int((153 * (m > 2 ? m - 3 : m + 9) + 2) / 5) + d - 1
      doe = yoe * 365 + int(yoe / 4) - int(yoe / 100) + doy
      return sprintf("%.0f", (era * 146097 + doe - 719468) * 86400 + substr(s, 12, 2) * 3600 + substr(s, 15, 2) * 60 + substr(s, 18, 2))
    }
    function str(s) { gsub(/[\\"]/, "", s); gsub(/[^ -~]/, "", s); return "\"" s "\"" }
    FILENAME == ARGV[1] {
      c = $2; sub(/%$/, "", c)
      split($3, mem, " / "); used = kib(mem[1])
      if (c ~ /^[0-9.]+$/ && c + 0 <= cores * 100) cpu[$1] = sprintf("%.1f", c)
      if (used >= 0) memory[$1] = sprintf("%.0f", used)
      next
    }
    {
      name = $2; sub(/^\//, "", name)
      if (name !~ /^[A-Za-z0-9][A-Za-z0-9_.-]*$/ || length(name) > 128) next
      limit = ($7 ~ /^[0-9]+$/ && $7 > 0) ? sprintf("%.0f", ($7 - $7 % 1024) / 1024) : "0"
      # The first "Status" after "Health":{ is the health; the log inside has none.
      health = "none"
      if ((at = index($8, "\"Health\":{")) > 0 && match(substr($8, at), /"Status":"[a-z]+"/)) {
        health = substr(substr($8, at), RSTART + 10, RLENGTH - 11)
        if (health !~ /^(starting|healthy|unhealthy)$/) health = "none"
      }
      printf "%s{\"name\":%s,\"image\":%s,\"state\":%s,\"health\":%s,\"restarts\":%.0f,\"started\":%s,\"cpu\":%s,\"mem\":%s,\"mem_limit\":%s}", (n++ ? "," : ""), str(name), str(substr($3, 1, 255)), str($4), str(health), $5, epoch($6), ($1 in cpu ? cpu[$1] : "null"), ($1 in memory ? memory[$1] : "null"), limit
    }
  ' "$work/stats" "$work/inspect" > "$work/containers" || return 1
  printf '[%s]' "$(cat "$work/containers")"
}

# The whole report as one JSON object, sizes in KiB.
build_report() {
  host=$(cat /proc/sys/kernel/hostname 2>/dev/null || hostname 2>/dev/null || echo server)
  host=$(printf '%s' "$host" | sed 's/[^A-Za-z0-9.-]/-/g; s/^[^A-Za-z0-9]*//' | cut -c1-253)
  [ -n "$host" ] || host=server
  os=''
  [ -r /etc/os-release ] && os=$(sed -n 's/^PRETTY_NAME=//p' /etc/os-release | tr -d '\\"' | tr -cd ' -~' | cut -c1-120)
  cores=$(getconf _NPROCESSORS_ONLN 2>/dev/null || grep -c '^processor' /proc/cpuinfo)
  case $cores in ''|*[!0-9]*|0) cores=1 ;; esac
  uptime=$(awk '{printf "%.0f", $1 - $1 % 1}' /proc/uptime)
  mem=$(memory_kib)
  cpu=$(cpu_percent)
  disks=$(disk_lines | awk '{m=$0; sub(/^[0-9]+ [0-9]+ /, "", m); gsub(/\\040/, " ", m); gsub(/[\\"]/, "", m); printf "%s{\"mount\":\"%s\",\"total\":%.0f,\"used\":%.0f}", (n++ ? "," : ""), m, $2, $1}')
  temp=$(temperature)
  printf '{"v":1,"host":"%s","os":"%s","cores":%s,"uptime":%s,"cpu":%s,"mem":{"total":%s,"used":%s},"disks":[%s]' \
    "$host" "$os" "$cores" "$uptime" "$cpu" "${mem% *}" "${mem#* }" "$disks"
  [ -n "$temp" ] && printf ',"temp":%s' "$temp"
  if containers=$(containers_json); then printf ',"containers":%s' "$containers"; fi
  printf '}\n'
}

# Sends the report; prints the HTTP status. The key goes to curl on stdin, never as an argument.
send_report() {
  printf 'header = "Authorization: Bearer %s"\n' "$PHAROS_KEY" | limited 30 curl -sS -K - -o /dev/null -w '%{http_code}' \
    --max-time 25 -H 'Content-Type: application/json' -H 'Accept: application/json' -A 'pharos-agent/1' \
    --data-binary "@$work/report" "$PHAROS_URL/api/v1/agent/report" 2>"$work/curl" || true
}

report() {
  mode=$1
  [ "$(uname -s)" = Linux ] || fail 'the agent runs on Linux only.'
  [ -n "$PHAROS_URL" ] || fail 'no Pharos address. Download the agent from your status page.'
  valid_key "$PHAROS_KEY" || fail 'no valid key. Copy the line again from the component in Pharos.'
  work=$(mktemp -d "${TMPDIR:-/tmp}/pharos-agent.XXXXXX") || fail 'cannot make a temporary folder.'
  trap 'rm -rf "$work"' EXIT INT TERM
  build_report > "$work/report"
  code=$(send_report)
  if [ "$mode" = once ]; then
    say 'Sent to '"$PHAROS_URL"':'
    cat "$work/report"
    case $code in
      204) say 'Pharos stored the report.' ;;
      401) say 'Pharos does not know this key. Copy the line again from the component in Pharos.' ;;
      403) say 'Pharos refused the report: the status page of this server is archived.' ;;
      413|422) say 'Pharos refused the report. Download the agent again from your status page.' ;;
      429) say 'Too many reports this minute. The next one goes through.' ;;
      000) say "Pharos could not be reached: $(cat "$work/curl")" ;;
      *) say "Pharos answered HTTP $code." ;;
    esac
  fi
  [ "$code" = 204 ]
}

# ---- install and uninstall ----------------------------------------------------------

# A cron file alone sends nothing: a minimal system or a container may have no daemon running.
cron_runs() {
  grep -qsxE 'cron|crond' /proc/[0-9]*/comm
}

install_agent() {
  key=$1
  [ "$(uname -s)" = Linux ] || fail 'the agent runs on Linux only.'
  [ "$(id -u)" = 0 ] || fail 'install as root: put sudo before sh.'
  valid_key "$key" || fail 'that is not an agent key. Copy the line again from the component in Pharos.'
  [ -n "$PHAROS_URL" ] || fail 'no Pharos address. Download the agent from your status page.'
  command -v curl >/dev/null 2>&1 || fail 'curl is needed.'

  # Piped into sh, this script has no file of its own: fetch it again to keep.
  tmp=$(mktemp) || fail 'cannot make a temporary file.'
  if ! curl -fsS --max-time 30 -o "$tmp" "$PHAROS_URL/agent" || ! sh -n "$tmp"; then
    rm -f "$tmp"
    fail "cannot download the agent from $PHAROS_URL/agent"
  fi
  mv "$tmp" "$BIN" || fail "cannot write $BIN"
  chmod 0755 "$BIN" || fail "cannot write $BIN"
  ( umask 077 && printf "PHAROS_URL='%s'\nPHAROS_KEY='%s'\n" "$PHAROS_URL" "$key" > "$CONF" ) || fail "cannot write $CONF"

  # Before the timer: it fires at once, and of two reports at the same moment Pharos refuses one.
  PHAROS_KEY=$key
  report once || true

  if [ -d /run/systemd/system ] && command -v systemctl >/dev/null 2>&1; then
    cat > "$UNIT.service" <<EOF
[Unit]
Description=Pharos server agent: one report to the status page
After=network-online.target
Wants=network-online.target

[Service]
Type=oneshot
ExecStart=$BIN run
Nice=10
NoNewPrivileges=yes
PrivateTmp=yes
ProtectHome=read-only
TimeoutStartSec=55
EOF
    cat > "$UNIT.timer" <<EOF
[Unit]
Description=Pharos server agent, every minute

[Timer]
OnBootSec=30
OnUnitActiveSec=60
AccuracySec=5s

[Install]
WantedBy=timers.target
EOF
    systemctl daemon-reload || fail 'systemd did not take the timer.'
    systemctl enable --now pharos-agent.timer >/dev/null 2>&1 || fail 'systemd did not start the timer.'
    rm -f "$CRON"
    say 'Installed. systemd runs the agent every minute (pharos-agent.timer).'
  elif [ -d /etc/cron.d ]; then
    printf '* * * * * root %s run >/dev/null 2>&1\n' "$BIN" > "$CRON"
    chmod 0644 "$CRON"
    say "Installed. cron runs the agent every minute ($CRON)."
    cron_runs || say 'No cron daemon runs here yet: start it (for example: service cron start), or no report arrives.'
  elif [ -d /etc/crontabs ]; then
    # Alpine and other BusyBox systems: crond reads one crontab per user.
    touch "$CRONTAB" || fail "cannot write $CRONTAB"
    # A crontab without a newline at its end would glue our line onto the last job.
    if [ -s "$CRONTAB" ] && [ -n "$(tail -c 1 "$CRONTAB")" ]; then printf '\n' >> "$CRONTAB"; fi
    grep -qxF "$CRONLINE" "$CRONTAB" || printf '%s\n' "$CRONLINE" >> "$CRONTAB" || fail "cannot write $CRONTAB"
    say "Installed. crond runs the agent every minute ($CRONTAB)."
    cron_runs || say 'No cron daemon runs here yet: start it (for example: rc-service crond start), or no report arrives.'
  else
    fail 'neither systemd nor cron is here to run the agent.'
  fi
}

uninstall_agent() {
  [ "$(id -u)" = 0 ] || fail 'uninstall as root: put sudo before it.'
  if command -v systemctl >/dev/null 2>&1; then
    systemctl disable --now pharos-agent.timer >/dev/null 2>&1 || true
  fi
  if [ -f "$CRONTAB" ]; then
    { grep -vxF "$CRONLINE" "$CRONTAB" || true; } > "$CRONTAB.pharos" && cat "$CRONTAB.pharos" > "$CRONTAB"
    rm -f "$CRONTAB.pharos"
  fi
  rm -f "$UNIT.service" "$UNIT.timer" "$CRON" "$CONF" "$BIN"
  if command -v systemctl >/dev/null 2>&1; then
    systemctl daemon-reload >/dev/null 2>&1 || true
  fi
  say 'The agent is removed from this server. Delete the component in Pharos if you no longer need it.'
}

case ${1:-} in
  pa_*) install_agent "$1" ;;
  run) read_conf; report run ;;
  once)
    read_conf
    [ -n "${2:-}" ] && PHAROS_KEY=$2
    report once
    ;;
  uninstall) uninstall_agent ;;
  *)
    say 'Usage: pharos-agent pa_KEY | once [pa_KEY] | uninstall'
    say 'Copy the install line from the server component in Pharos.'
    exit 1
    ;;
esac
