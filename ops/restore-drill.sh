#!/usr/bin/env bash
# The restore drill: proves the newest backup actually restores, by loading it into a scratch
# database and comparing every table's row count with the live database.
# Usage: restore-drill.sh [scratch-db-name]   (default hogline_drill; the DB user needs rights on it)
. "$(dirname "$0")/lib.sh"
SCRATCH="${1:-hogline_drill}"
FILE="$(ls -t "$BACKUP_DIR"/hogline-*.sql.gz "$BACKUP_DIR"/hogline-*.sql.gz.gpg 2>/dev/null | grep -v sha256 | head -1 || true)"
[ -n "$FILE" ] || { echo "FAIL: no backup files in $BACKUP_DIR"; exit 1; }
log "newest backup: $FILE"
"$(dirname "$0")/restore.sh" "$FILE" "$SCRATCH" >/dev/null

load_db_cfg; CNF="$(mk_mycnf "$DB_USER" "$DB_PASS" "$DB_HOST" "$DB_PORT")"; trap 'rm -f "$CNF"' EXIT
fail=0
q(){ "$SQLCLI" --defaults-extra-file="$CNF" -N "$@"; }
TABLES="$(q "$DB_NAME" -e 'SHOW TABLES' 2>&1)" || { echo "FAIL: cannot list tables in live database '$DB_NAME': $TABLES"; exit 1; }
[ -n "$TABLES" ] || { echo "FAIL: live database '$DB_NAME' shows no tables for user '$DB_USER'"; exit 1; }
RTABLES="$(q "$SCRATCH" -e 'SHOW TABLES' 2>&1)" || { echo "FAIL: cannot list tables in '$SCRATCH': $RTABLES"; exit 1; }
[ -n "$RTABLES" ] || { echo "FAIL: restore produced no tables in '$SCRATCH'"; exit 1; }
echo "comparing live '$DB_NAME' with restored '$SCRATCH' ($(echo "$TABLES" | wc -l) tables)"
for t in $TABLES; do
  live=$(q "$DB_NAME" -e "SELECT COUNT(*) FROM \`$t\`")
  rest=$(q "$SCRATCH" -e "SELECT COUNT(*) FROM \`$t\`" 2>/dev/null || echo MISSING)
  # Live may be slightly ahead of the dump; restored must never be AHEAD or missing.
  if [ "$rest" = MISSING ] || [ "$rest" -gt "$live" ]; then st=FAIL; fail=1; elif [ "$rest" = "$live" ]; then st=same; else st="behind by $((live-rest)) (ok: activity since the dump)"; fi
  printf '  %-16s live=%-7s restored=%-7s %s\n' "$t" "$live" "$rest" "$st"
done
"$SQLCLI" --defaults-extra-file="$CNF" "$SCRATCH" -e "DROP DATABASE \`$SCRATCH\`" 2>/dev/null || true
[ $fail = 0 ] && { echo "DRILL PASSED"; date -u +%FT%TZ > "$BACKUP_DIR/LAST_DRILL_OK"; } || { echo "DRILL FAILED"; exit 1; }
