#!/usr/bin/env bash
# Restore a backup into a database. Refuses to touch the live DB unless told to.
# Usage: restore.sh <backup file> <target-db> [config.php to take host/user/pass from]
# Example (staging): restore.sh /var/backups/hogline/hogline-2026....sql.gz hogline_staging /var/www/staging/config/config.php
. "$(dirname "$0")/lib.sh"
FILE="${1:?backup file}"; TARGET="${2:?target database}"; CFG="${3:-}"
[ -f "$FILE" ] || { echo "no such file $FILE"; exit 1; }

LIVE_NAME="$(load_db_cfg "$APP_DIR/config/config.php" 2>/dev/null && echo "$DB_NAME" || true)"
load_db_cfg "${CFG:-$APP_DIR/config/config.php}"
if [ "$TARGET" = "$LIVE_NAME" ] && [ "${I_KNOW_THIS_IS_LIVE:-}" != yes ]; then
  echo "Refusing: '$TARGET' is the live database. Set I_KNOW_THIS_IS_LIVE=yes if you truly mean it."; exit 1
fi
CNF="$(mk_mycnf "$DB_USER" "$DB_PASS" "$DB_HOST" "$DB_PORT")"; trap 'rm -f "$CNF"' EXIT

[ -f "$FILE.sha256" ] && { ( cd "$(dirname "$FILE")" && sha256sum -c "$(basename "$FILE").sha256" >/dev/null ) && log "checksum ok"; }
case "$FILE" in
  *.gpg) READER=(bash -c "gpg --batch -d '$FILE' | zcat") ;;
  *.gz)  READER=(zcat "$FILE") ;;
  *)     READER=(cat "$FILE") ;;
esac
"$SQLCLI" --defaults-extra-file="$CNF" -e "DROP DATABASE IF EXISTS \`$TARGET\`; CREATE DATABASE \`$TARGET\` CHARACTER SET utf8mb4;"
"${READER[@]}" | "$SQLCLI" --defaults-extra-file="$CNF" "$TARGET"
log "restored into $TARGET"
"$SQLCLI" --defaults-extra-file="$CNF" -N "$TARGET" -e \
 "SELECT 'users',COUNT(*) FROM users UNION ALL SELECT 'seasons',COUNT(*) FROM seasons UNION ALL
  SELECT 'games',COUNT(*) FROM games UNION ALL SELECT 'picks',COUNT(*) FROM picks"
