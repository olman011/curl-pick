#!/usr/bin/env bash
# Uploads new backup files to an FTP share. Used as OFFSITE_CMD. Credentials come from a 0600 netrc file,
# never from this script or the process list.
# Settings (in /etc/hogline/ops.env):  FTP_URL='ftp://192.168.0.1:21/G/CurlPick/'   FTP_NETRC=/etc/hogline/ftp.netrc
. "$(dirname "$0")/lib.sh"
FTP_URL="${FTP_URL:?set FTP_URL in ops.env}"; FTP_NETRC="${FTP_NETRC:-/etc/hogline/ftp.netrc}"
[ -f "$FTP_NETRC" ] || { echo "missing $FTP_NETRC"; exit 1; }
[ "$(stat -c %a "$FTP_NETRC")" = 600 ] || { echo "$FTP_NETRC must be chmod 600"; exit 1; }
FTP_URL="${FTP_URL%/}/"; DONE="$BACKUP_DIR/.uploaded"; touch "$DONE"; fail=0
for f in "$BACKUP_DIR"/hogline-*.sql.gz* "$BACKUP_DIR"/config-*.gpg; do
  [ -f "$f" ] || continue; n="$(basename "$f")"
  grep -qxF "$n" "$DONE" && continue
  case "$f" in *.sql.gz) gzip -t "$f" 2>/dev/null || { log "skipping damaged file $n"; fail=1; continue; };; esac
  curl -sS --netrc-file "$FTP_NETRC" --ftp-create-dirs --connect-timeout 15 -T "$f" "$FTP_URL$n" || { log "upload failed: $n"; fail=1; continue; }
  # verify: remote size must equal local size
  rs="$(curl -sS --netrc-file "$FTP_NETRC" -I "$FTP_URL$n" | tr -d '\r' | awk -F': ' 'tolower($1)=="content-length"{print $2}')"
  if [ "$rs" = "$(stat -c %s "$f")" ]; then echo "$n" >> "$DONE"; log "uploaded $n"; else log "size mismatch for $n (remote=$rs)"; fail=1; fi
done
# Only tidy the share when every upload in this run succeeded.
if [ "$fail" = 0 ]; then "$(dirname "$0")/prune-ftp.sh" || log "prune skipped or failed (backups themselves are fine)"; fi
exit $fail
