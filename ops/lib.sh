# Shared helpers. Sourced by the other scripts.
set -euo pipefail
OPS_ENV="${OPS_ENV:-/etc/hogline/ops.env}"
[ -f "$OPS_ENV" ] && . "$OPS_ENV"
APP_DIR="${APP_DIR:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/hogline}"
KEEP_DAILY="${KEEP_DAILY:-14}"; KEEP_WEEKLY="${KEEP_WEEKLY:-8}"
GPG_RECIPIENT="${GPG_RECIPIENT:-}"; OFFSITE_CMD="${OFFSITE_CMD:-}"

log() { echo "$(date '+%F %T') $*"; }

# Read DB settings from a config.php (default: the app's own) so passwords live in one place.
# Usage: load_db_cfg [path-to-config.php]  -> sets DB_HOST DB_PORT DB_NAME DB_USER DB_PASS
load_db_cfg() {
  local cfg="${1:-$APP_DIR/config/config.php}"
  [ -f "$cfg" ] || { echo "No config at $cfg" >&2; return 1; }
  eval "$(php -r '$c=(require $argv[1])["db"];
    foreach(["host"=>"DB_HOST","port"=>"DB_PORT","name"=>"DB_NAME","user"=>"DB_USER","pass"=>"DB_PASS"] as $k=>$v)
      echo $v,"=",escapeshellarg((string)$c[$k]),"\n";' "$cfg")"
}

# Writes a 0600 client option file so the password never appears in `ps`.
mk_mycnf() {  # mk_mycnf user pass host port -> prints path
  local f; f="$(mktemp)"; chmod 600 "$f"
  printf '[client]\nuser=%s\npassword="%s"\nhost=%s\nport=%s\n' "$1" "$2" "$3" "$4" > "$f"
  echo "$f"
}

SQLCLI="$(command -v mariadb || command -v mysql || true)"
DUMPCLI="$(command -v mariadb-dump || command -v mysqldump || true)"
