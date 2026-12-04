#!/usr/bin/env bash
# Deletes old backups from the FTP share. Called by offsite-ftp.sh after a fully successful upload.
# Policy (settable in /etc/hogline/ops.env):
#   REMOTE_KEEP_DAILY=30    days to keep ordinary nightly backups (and config copies)
#   REMOTE_KEEP_WEEKLY=26   weeks to keep Sunday backups
#   REMOTE_MIN_KEEP=3       never delete if it would leave fewer than this many database dumps
# Age is read from the date in each file name, not the file's own timestamp. Only files named like
# our backups are ever touched. PRUNE_DRY=1 shows what would be deleted without deleting.
. "$(dirname "$0")/lib.sh"
FTP_URL="${FTP_URL:?set FTP_URL in ops.env}"; FTP_NETRC="${FTP_NETRC:-/etc/hogline/ftp.netrc}"; FTP_URL="${FTP_URL%/}/"
KEEP_D="${REMOTE_KEEP_DAILY:-30}"; KEEP_W="${REMOTE_KEEP_WEEKLY:-26}"; MIN="${REMOTE_MIN_KEEP:-3}"
TODAY="$(date +%s)"

LIST="$(curl -sS --netrc-file "$FTP_NETRC" --connect-timeout 15 -l "$FTP_URL" | tr -d '\r')" \
  || { log "prune: could not list the share; skipping"; exit 1; }

re='^(hogline-(weekly-)?|config-)([0-9]{8})-[0-9]{6}\.(sql\.gz|tar\.gz)(\.gpg)?(\.sha256)?$'
declare -a doomed=(); dumps_total=0; dumps_doomed=0
while IFS= read -r name; do
  [[ "$name" =~ $re ]] || continue
  weekly="${BASH_REMATCH[2]}"; d="${BASH_REMATCH[3]}"
  ts="$(date -d "${d:0:4}-${d:4:2}-${d:6:2}" +%s 2>/dev/null)" || continue
  age=$(( (TODAY - ts) / 86400 )); limit=$KEEP_D; [ -n "$weekly" ] && limit=$((KEEP_W * 7))
  isdump=0; [[ "$name" == hogline-*.sql.gz* && "$name" != *.sha256 ]] && isdump=1
  [ "$isdump" = 1 ] && dumps_total=$((dumps_total + 1))
  if [ "$age" -gt "$limit" ]; then
    doomed+=("$name"); [ "$isdump" = 1 ] && dumps_doomed=$((dumps_doomed + 1))
  fi
done <<< "$LIST"

if [ "${#doomed[@]}" -eq 0 ]; then log "prune: nothing old enough to delete ($dumps_total backups on the share)"; exit 0; fi
if [ $((dumps_total - dumps_doomed)) -lt "$MIN" ]; then
  log "prune: refusing, it would leave fewer than $MIN backups ($dumps_total on the share, $dumps_doomed old)"; exit 1
fi
for name in "${doomed[@]}"; do
  if [ "${PRUNE_DRY:-0}" = 1 ]; then echo "would delete $name"; continue; fi
  if curl -sS --netrc-file "$FTP_NETRC" -Q "-DELE $name" -o /dev/null "$FTP_URL"; then
    log "pruned $name"; sed -i "\|^$name\$|d" "$BACKUP_DIR/.uploaded" 2>/dev/null || true
  else
    log "could not delete $name"
  fi
done
