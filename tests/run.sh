#!/usr/bin/env bash
# One command: ./tests/run.sh
# Copies the app to a temp folder, builds a throwaway database (hogline_test) with its own
# throwaway DB user, starts PHP's built-in server on 127.0.0.1:8099, runs the checks, cleans up.
# It never touches your live database or config.
# Needs MySQL admin rights to create the temp DB: on the server run it as  TEST_MYSQL="sudo mysql" ./tests/run.sh
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"; APP_SRC="${APP_SRC:-$(cd "$HERE/.." && pwd)}"
MYSQL_ADMIN="${TEST_MYSQL:-mysql}"; PORT="${TEST_PORT:-8099}"; DB=hogline_test; DBUSER=hogline_test
PASS="$(head -c 18 /dev/urandom | base64 | tr -dc 'A-Za-z0-9')"
WORK="$(mktemp -d)"; PHP_PID=""
cleanup(){ [ -n "$PHP_PID" ] && kill "$PHP_PID" 2>/dev/null || true
  $MYSQL_ADMIN -e "DROP DATABASE IF EXISTS $DB; DROP USER IF EXISTS '$DBUSER'@'127.0.0.1'; DROP USER IF EXISTS '$DBUSER'@'localhost';" 2>/dev/null || true
  rm -rf "$WORK"; }
trap cleanup EXIT

command -v php >/dev/null && command -v python3 >/dev/null || { echo "need php and python3"; exit 1; }
echo "== building throwaway app + database"
mkdir "$WORK/app"; cp -r "$APP_SRC"/{src,public,bin,db} "$WORK/app/"; mkdir "$WORK/app/config"
cat > "$WORK/app/config/config.php" <<PHP
<?php return ['db'=>['host'=>'127.0.0.1','port'=>3306,'name'=>'$DB','user'=>'$DBUSER','pass'=>'$PASS'],
'app'=>['name'=>'Test','base_url'=>'http://127.0.0.1:$PORT','timezone'=>'America/Chicago','default_lock_time'=>'20:45','games_per_week'=>8]];
PHP
$MYSQL_ADMIN -e "DROP DATABASE IF EXISTS $DB; CREATE DATABASE $DB CHARACTER SET utf8mb4;
  CREATE USER '$DBUSER'@'127.0.0.1' IDENTIFIED BY '$PASS'; CREATE USER '$DBUSER'@'localhost' IDENTIFIED BY '$PASS';
  GRANT ALL ON $DB.* TO '$DBUSER'@'127.0.0.1'; GRANT ALL ON $DB.* TO '$DBUSER'@'localhost';"
$MYSQL_ADMIN "$DB" < "$WORK/app/db/schema.sql"
( cd "$WORK/app" && php bin/seed_demo.php >/dev/null && php bin/create_admin.php "Test Admin" admin@example.com testpass123 >/dev/null )
# week 1 locked (in the past), week 2 open (future); both published
$MYSQL_ADMIN "$DB" -e "UPDATE weeks SET is_published=1, lock_at=DATE_SUB(NOW(), INTERVAL 2 DAY) WHERE week_number=1;
                       UPDATE weeks SET is_published=1, lock_at=DATE_ADD(NOW(), INTERVAL 2 DAY) WHERE week_number=2;"
( cd "$WORK/app/public" && export PHP_CLI_SERVER_WORKERS=8 && exec php -S 127.0.0.1:$PORT >"$WORK/server.log" 2>&1 ) & PHP_PID=$!
for i in $(seq 1 30); do curl -s -o /dev/null "http://127.0.0.1:$PORT/login.php" && break; sleep 0.3; done

echo "== unit tests: daylight saving and time zones"
RC=0; php "$HERE/tz_test.php" | tail -3 || RC=1
echo "== integration tests (one league: the St. Paul experience)"
TEST_BASE="http://127.0.0.1:$PORT" TEST_MYSQL="$MYSQL_ADMIN" TEST_DB="$DB" TIME_MODE=utc python3 -I "$HERE/run_tests.py" || RC=1
echo "== isolation tests (two clubs, several leagues)"
TEST_BASE="http://127.0.0.1:$PORT" TEST_MYSQL="$MYSQL_ADMIN" TEST_DB="$DB" python3 -I "$HERE/isolation.py" || RC=1
echo "== role tests (platform, club and league admins; delegation; email visibility; audit log)"
TEST_BASE="http://127.0.0.1:$PORT" TEST_MYSQL="$MYSQL_ADMIN" TEST_DB="$DB" python3 -I "$HERE/roles.py" || RC=1
echo "== phase 4 tests (closed seasons, exports, club management, invitations)"
TEST_BASE="http://127.0.0.1:$PORT" TEST_MYSQL="$MYSQL_ADMIN" TEST_DB="$DB" python3 -I "$HERE/phase4.py" || RC=1
echo "== branding unit tests (colour contrast)"
php "$HERE/branding_test.php" | tail -3 || RC=1
echo "== phase 5 tests (logos, brand colours, themes)"
TEST_APP="$WORK/app" TEST_BASE="http://127.0.0.1:$PORT" TEST_MYSQL="$MYSQL_ADMIN" TEST_DB="$DB" python3 -I "$HERE/phase5.py" || RC=1
echo "== visitor-address unit tests (who is the visitor behind Cloudflare)"
php "$HERE/ratelimit_test.php" | tail -3 || RC=1
echo "== phase 6 tests (throttling, privacy, export, deletion, retention, health, onboarding)"
TEST_APP="$WORK/app" TEST_BASE="http://127.0.0.1:$PORT" TEST_MYSQL="$MYSQL_ADMIN" TEST_DB="$DB" python3 -I "$HERE/phase6.py" || RC=1
echo "== phase 7: home page, contact form, demo league"
TEST_APP="$WORK/app" TEST_BASE="http://127.0.0.1:$PORT" TEST_MYSQL="$MYSQL_ADMIN" TEST_DB="$DB" python3 -I "$HERE/phase7.py" || RC=1
echo "== server health-check script"
bash "$HERE/ops_test.sh" "http://127.0.0.1:$PORT" "$WORK/app" | tail -4 || RC=1
echo "== migration test (a Phase 1 database becomes St. Paul / Metro League)"
TEST_APP="$WORK/app" TEST_MYSQL="$MYSQL_ADMIN" TEST_PASS="$PASS" TEST_DBUSER="$DBUSER" HERE="$HERE" python3 -I "$HERE/migration_test.py" || RC=1
if [ -n "${LOAD_USERS:-}" ]; then
  echo "== load test ($LOAD_USERS members)"; mkdir -p "$WORK/app/tests"; cp "$HERE/seed_loadtest.php" "$WORK/app/tests/"; ( cd "$WORK/app" && php tests/seed_loadtest.php "$LOAD_USERS" "${LOAD_LEAGUES:-1}" "${LOAD_WEEKS:-0}" )
  python3 -I "$HERE/load.py" --base "http://127.0.0.1:$PORT" --users "$LOAD_USERS" --concurrency "${LOAD_CONCURRENCY:-40}" || RC=1
fi
grep -iE "PHP (Warning|Notice|Fatal|Deprecated)" "$WORK/server.log" | sort | uniq -c | head -10 && { echo "FAIL: PHP warnings in server log (above)"; RC=1; } || true
exit $RC
