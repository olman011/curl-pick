#!/usr/bin/env bash
# Exit 1 if the last good backup is older than MAX_HOURS (default 30). Point an uptime monitor / cron mail at this.
. "$(dirname "$0")/lib.sh"
MAX_HOURS="${1:-30}"
[ -f "$BACKUP_DIR/LAST_OK" ] || { echo "NO BACKUP RECORD"; exit 1; }
age=$(( ( $(date +%s) - $(stat -c %Y "$BACKUP_DIR/LAST_OK") ) / 3600 ))
[ "$age" -le "$MAX_HOURS" ] && echo "OK: last backup ${age}h ago" || { echo "STALE: last backup ${age}h ago"; exit 1; }
