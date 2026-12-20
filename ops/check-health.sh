#!/usr/bin/env bash
# Is the site up, is there disk space, is last night's backup fresh? Run every 5 minutes by hogline-health.timer.
# Exit 0 = healthy, 1 = a problem (the timer's service then shows as failed in `systemctl --failed`).
#
# Alerts, all optional (set in /etc/hogline/ops.env):
#   ALERT_EMAIL=you@example.com        emails you when something goes wrong and again when it recovers
#                                      (uses the app's own mail settings; one email per problem, repeated every 6 hours)
#   HEALTHCHECK_PING_URL=https://hc-ping.com/your-uuid   a "dead man's switch" (healthchecks.io): pinged on every good run,
#                                      so you are alerted even when the whole machine, power or internet is down
#   HEALTH_LOCAL_URL / DISK_MAX         see below
# An outside monitor on https://YOUR-SITE/health.php (UptimeRobot, Better Stack...) is still the best check of the
# whole path, because this script cannot notice that its own computer is off.
. "$(dirname "$0")/lib.sh"
ALERT_EMAIL="${ALERT_EMAIL:-}"; PING_URL="${HEALTHCHECK_PING_URL:-}"; DISK_MAX="${DISK_MAX:-85}"
STATE="$BACKUP_DIR/health.state"
CONFIG="$APP_DIR/config/config.php"
problems=(); notes=()

# --- 1. does the site answer?  Ask Apache on this machine, as if we were the public site.
base="$(php -r '$c = require $argv[1]; echo $c["app"]["base_url"] ?? "";' "$CONFIG" 2>/dev/null || true)"
host="$(printf '%s' "$base" | sed -E 's#^https?://([^/:]+).*#\1#')"
local_url="${HEALTH_LOCAL_URL:-http://127.0.0.1/health.php}"
body="$(curl -s --max-time 10 -H "Host: $host" -w '\n%{http_code}' "$local_url" 2>/dev/null || true)"
code="${body##*$'\n'}"
if [[ "$code" =~ ^30[0-9]$ ]]; then          # Apache sends plain http to https: follow it on this machine
  body="$(curl -sk --max-time 10 --resolve "$host:443:127.0.0.1" -w '\n%{http_code}' "https://$host/health.php" 2>/dev/null || true)"
  code="${body##*$'\n'}"
fi
if [ "$code" != "200" ] || ! printf '%s' "$body" | grep -q '"status":"ok"'; then
  problems+=("The site did not answer correctly (HTTP ${code:-none}) at $host/health.php. Apache, PHP or the database may be down.")
fi

# --- 2. disk space on the app, the database and the backups
for path in / "$BACKUP_DIR" /var/lib/mysql; do
  [ -d "$path" ] || continue
  used="$(df -P "$path" 2>/dev/null | awk 'NR==2 {gsub("%","",$5); print $5}')"
  if [ -n "$used" ] && [ "$used" -ge "$DISK_MAX" ]; then
    problems+=("Disk holding $path is ${used}% full (limit ${DISK_MAX}%).")
  fi
done

# --- 3. last night's backup
if ! out="$("$APP_DIR/ops/check-backup.sh" 2>&1)"; then problems+=("Backup: $out"); fi

# --- 4. things worth knowing, which do not raise an alert
[ -f /var/run/reboot-required ] && notes+=("A reboot is waiting (security updates installed).")
if command -v apt-get >/dev/null 2>&1; then
  sec="$(apt-get -s upgrade 2>/dev/null | grep -c '^Inst.*-security' || true)"
  [ "${sec:-0}" -gt 0 ] && notes+=("$sec security update(s) are waiting: sudo apt update && sudo apt upgrade")
fi

# --- report
now="$(date +%s)"; prev="$(cat "$STATE" 2>/dev/null || echo ok)"
if [ "${#problems[@]}" -eq 0 ]; then
  log "OK${notes:+ (notes: ${notes[*]})}"
  if [ "${prev%%:*}" = "fail" ] && [ -n "$ALERT_EMAIL" ]; then
    php "$APP_DIR/bin/alert.php" "$ALERT_EMAIL" "Hog Line: recovered" "The checks pass again at $(date '+%F %T')." || true
  fi
  echo ok > "$STATE" 2>/dev/null || true
  [ -n "$PING_URL" ] && curl -fsS --max-time 10 -o /dev/null "$PING_URL" || true
  exit 0
fi
for p in "${problems[@]}"; do log "PROBLEM: $p"; done
[ -n "$PING_URL" ] && curl -fsS --max-time 10 -o /dev/null "${PING_URL%/}/fail" || true
last=0; [ "${prev%%:*}" = "fail" ] && last="${prev#fail:}"
if [ -n "$ALERT_EMAIL" ] && [ $(( now - last )) -ge 21600 ]; then
  msg="$(printf '%s\n' "${problems[@]}")"
  php "$APP_DIR/bin/alert.php" "$ALERT_EMAIL" "Hog Line: ${#problems[@]} problem(s) on $(hostname)" "$msg" && echo "fail:$now" > "$STATE" || echo "fail:$last" > "$STATE"
else
  [ "${prev%%:*}" = "fail" ] || echo "fail:$now" > "$STATE" 2>/dev/null || true
fi
exit 1
