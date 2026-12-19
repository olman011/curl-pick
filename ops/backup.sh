#!/usr/bin/env bash
# Nightly database backup: dump -> gzip -> (optional gpg) -> checksum -> rotate -> offsite.
# Run from cron or the systemd timer in ops/README.md. Safe to run twice (flock).
. "$(dirname "$0")/lib.sh"
umask 077
mkdir -p "$BACKUP_DIR"
exec 9>"$BACKUP_DIR/.lock"; flock -n 9 || { log "another backup is running"; exit 0; }

load_db_cfg
CNF="$(mk_mycnf "$DB_USER" "$DB_PASS" "$DB_HOST" "$DB_PORT")"; trap 'rm -f "$CNF"' EXIT

STAMP="$(date +%Y%m%d-%H%M%S)"; DOW="$(date +%u)"
BASE="$BACKUP_DIR/hogline-$STAMP"; [ "$DOW" = 7 ] && BASE="$BACKUP_DIR/hogline-weekly-$STAMP"
OUT="$BASE.sql.gz"
OK=0; trap 'rm -f "$CNF"; [ "$OK" = 1 ] || rm -f "$OUT" "$OUT.gpg"' EXIT

log "dumping $DB_NAME"
"$DUMPCLI" --defaults-extra-file="$CNF" --single-transaction --routines --triggers \
          --default-character-set=utf8mb4 "$DB_NAME" | gzip -9 > "$OUT"

# Sanity: gzip intact, and the dump finished (mysqldump writes this last line on success).
gzip -t "$OUT"
zcat "$OUT" | tail -n 3 | grep -q -- '-- Dump completed' || { log "dump looks truncated"; rm -f "$OUT"; exit 1; }
[ "$(stat -c %s "$OUT")" -gt 500 ] || { log "dump suspiciously small"; exit 1; }

FINAL="$OUT"
if [ -n "$GPG_RECIPIENT" ]; then
  gpg --batch --yes --trust-model always -r "$GPG_RECIPIENT" -o "$OUT.gpg" -e "$OUT"
  rm -f "$OUT"; FINAL="$OUT.gpg"
  # config.php holds the DB password, so it only ever leaves the machine encrypted.
  tar -C "$APP_DIR" -cz config/config.php | gpg --batch --yes --trust-model always -r "$GPG_RECIPIENT" \
      -o "$BACKUP_DIR/config-$STAMP.tar.gz.gpg" -e
fi
( cd "$BACKUP_DIR" && sha256sum "$(basename "$FINAL")" > "$(basename "$FINAL").sha256" )
log "wrote $FINAL ($(du -h "$FINAL" | cut -f1))"

# Rotation: dailies older than KEEP_DAILY days go; weeklies older than KEEP_WEEKLY weeks go.
find "$BACKUP_DIR" -maxdepth 1 -type f -name 'hogline-2*' -mtime +"$KEEP_DAILY" -delete
find "$BACKUP_DIR" -maxdepth 1 -type f -name 'hogline-weekly-*' -mtime +$((KEEP_WEEKLY*7)) -delete
find "$BACKUP_DIR" -maxdepth 1 -type f -name 'config-*' -mtime +"$KEEP_DAILY" -delete

if [ -n "$OFFSITE_CMD" ]; then
  log "offsite copy"; BACKUP_DIR="$BACKUP_DIR" bash -c "$OFFSITE_CMD" \
    || { log "OFFSITE FAILED"; exit 2; }
fi
OK=1; date -u +%FT%TZ > "$BACKUP_DIR/LAST_OK"
log "done"
