#!/usr/bin/env bash
# Tests ops/check-health.sh and bin/alert.php against the throwaway test server.
# Usage: tests/ops_test.sh http://127.0.0.1:8099 /path/to/test/app
set -uo pipefail
BASE="$1"; APP="$2"; HERE="$(cd "$(dirname "$0")/.." && pwd)"
PASS=0; FAIL=0
ok()   { PASS=$((PASS+1)); echo "  ok    $1"; }
bad()  { FAIL=$((FAIL+1)); echo "  FAIL  $1 ${2:-}"; }
check(){ if [ "$2" = "0" ]; then ok "$1"; else bad "$1" "${3:-}"; fi; }

T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
mkdir -p "$T/backups"; : > "$T/backups/LAST_OK"
# ops/check-backup.sh lives next to check-health.sh in the real tree and finds lib.sh there, so run from a copy of ops/
mkdir -p "$T/app/ops" "$T/app/bin"; cp "$HERE"/ops/*.sh "$T/app/ops/"; cp "$HERE/bin/alert.php" "$T/app/bin/"
ln -s "$APP/src" "$T/app/src"; ln -s "$APP/config" "$T/app/config"; ln -s "$APP/public" "$T/app/public"
run2() { env -i PATH="$PATH" HOME="$T" OPS_ENV=/nonexistent APP_DIR="$T/app" BACKUP_DIR="$T/backups" HEALTH_LOCAL_URL="$BASE/health.php" "$@" bash "$T/app/ops/check-health.sh" 2>&1; }

echo "healthy"
out="$(run2)"; rc=$?
check "all good exits 0 and says OK" $([ $rc -eq 0 ] && echo "$out" | grep -q ' OK' && echo 0 || echo 1) "$out"
check "state file says ok" $([ "$(cat "$T/backups/health.state")" = ok ] && echo 0 || echo 1)

echo "the site is down"
out="$(run2 HEALTH_LOCAL_URL=http://127.0.0.1:1/health.php)"; rc=$?
check "exit 1" $([ $rc -eq 1 ] && echo 0 || echo 1) "$out"
check "it says the site did not answer" $(echo "$out" | grep -q 'PROBLEM: The site did not answer' && echo 0 || echo 1) "$out"
check "state records the failure" $(grep -q '^fail:' "$T/backups/health.state" && echo 0 || echo 1)

echo "recovery"
out="$(run2)"; rc=$?
check "back to healthy exits 0" $([ $rc -eq 0 ] && echo 0 || echo 1) "$out"
check "state is ok again" $([ "$(cat "$T/backups/health.state")" = ok ] && echo 0 || echo 1)

echo "backups"
touch -d '3 days ago' "$T/backups/LAST_OK"
out="$(run2)"; rc=$?
check "a stale backup is a problem" $([ $rc -eq 1 ] && echo "$out" | grep -q 'Backup: STALE' && echo 0 || echo 1) "$out"
rm -f "$T/backups/LAST_OK"
out="$(run2)"; rc=$?
check "no backup record is a problem" $([ $rc -eq 1 ] && echo "$out" | grep -q 'NO BACKUP RECORD' && echo 0 || echo 1) "$out"
: > "$T/backups/LAST_OK"

echo "disk"
out="$(run2 DISK_MAX=1)"; rc=$?
check "a full disk is a problem" $([ $rc -eq 1 ] && echo "$out" | grep -q 'Disk holding' && echo 0 || echo 1) "$out"

echo "alerts"
echo ok > "$T/backups/health.state"
out="$(run2 ALERT_EMAIL=ops@example.com HEALTH_LOCAL_URL=http://127.0.0.1:1/health.php)"; rc=$?
check "a problem with alerts on but mail unconfigured still reports and exits 1" $([ $rc -eq 1 ] && echo "$out" | grep -q 'PROBLEM' && echo 0 || echo 1) "$out"
check "a failed alert is retried next time (not recorded as sent)" $([ "$(cat "$T/backups/health.state")" = "fail:0" ] && echo 0 || echo 1) "$(cat "$T/backups/health.state")"
out="$(cd "$T/app" && php bin/alert.php ops@example.com "Subject" "Body" 2>&1)"; rc=$?
check "alert.php says plainly that mail is not configured (exit 2)" $([ $rc -eq 2 ] && echo "$out" | grep -q 'not configured' && echo 0 || echo 1) "$out"
out="$(cd "$T/app" && php bin/alert.php not-an-address "S" "B" 2>&1)"; rc=$?
check "alert.php refuses a bad address (exit 1)" $([ $rc -eq 1 ] && echo 0 || echo 1) "$out"
echo ok > "$T/backups/health.state"
out="$(run2 HEALTH_LOCAL_URL=http://127.0.0.1:1/health.php)"; echo "fail:$(date +%s)" > "$T/backups/health.state"
out="$(run2 ALERT_EMAIL=ops@example.com HEALTH_LOCAL_URL=http://127.0.0.1:1/health.php)"
check "a problem already alerted in the last 6 hours is not alerted again" $(grep -q '^fail:[1-9]' "$T/backups/health.state" && echo 0 || echo 1)

echo; echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
