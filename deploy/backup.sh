#!/bin/bash
# Daily backup: mysqldump (gzip) of the database + tar of the uploaded files (STORAGE_DIR).
# Keeps 14 days locally, deletes anything older. Run as a cron job on the
# production VPS (see docs/deploy.md section 8 for the crontab line) - this
# file is the real script; docs/deploy.md just shows how to install it.
#
# Reads DB credentials from backend-php/.env (the same file the app itself uses)
# so there's only one place to keep them in sync. Never run this against a
# database other than the one that .env points at - on a dev machine, make
# sure .env's DB_NAME is the TEST database before testing this script.
set -euo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ENV_FILE="${ENV_FILE:-$APP_DIR/backend-php/.env}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/conference-cms}"
KEEP_DAYS="${KEEP_DAYS:-14}"
DATE="$(date +%F_%H%M%S)"

if [ ! -f "$ENV_FILE" ]; then
  echo "backup.sh: $ENV_FILE not found" >&2
  exit 1
fi

# Pull just the DB_* lines out of .env without sourcing the whole file
# (.env may contain values with characters that aren't safe to `source`).
db_value() {
  grep -E "^$1=" "$ENV_FILE" | tail -n1 | cut -d= -f2-
}
DB_HOST="$(db_value DB_HOST)"
DB_PORT="$(db_value DB_PORT)"
DB_USER="$(db_value DB_USER)"
DB_PASSWORD="$(db_value DB_PASSWORD)"
DB_NAME="$(db_value DB_NAME)"
DB_PORT="${DB_PORT:-3306}"

MYSQLDUMP_BIN="${MYSQLDUMP_BIN:-mysqldump}"

mkdir -p "$BACKUP_DIR"

echo "[$DATE] Backing up database '$DB_NAME' ..."
# --no-tablespaces: the app's DB user (deploy.md's `cms_app`) only has
# SELECT/INSERT/UPDATE/DELETE, not the PROCESS privilege mysqldump otherwise
# wants for tablespace metadata it doesn't need anyway - without this flag
# the dump fails outright with "Access denied ... PROCESS privilege(s)".
# The password goes into a temporary option file readable only by this user, never onto the
# command line where any local user could read it from the process list (audit SEC-11).
OPT_FILE="$(umask 077 && mktemp)"
trap 'rm -f "$OPT_FILE"' EXIT
printf '[client]\nuser=%s\npassword=%s\nhost=%s\nport=%s\n' "$DB_USER" "$DB_PASSWORD" "$DB_HOST" "$DB_PORT" > "$OPT_FILE"
unset DB_PASSWORD
"$MYSQLDUMP_BIN" --defaults-extra-file="$OPT_FILE" \
  --single-transaction --triggers --no-tablespaces --set-gtid-purged=OFF \
  "$DB_NAME" | gzip > "$BACKUP_DIR/db-$DB_NAME-$DATE.sql.gz"
rm -f "$OPT_FILE"
# Uploaded files: STORAGE_DIR from the same .env (relative paths are under backend-php/).
STORAGE_DIR="$(db_value STORAGE_DIR)"; STORAGE_DIR="${STORAGE_DIR:-storage-files}"
case "$STORAGE_DIR" in /*) STORAGE_PATH="$STORAGE_DIR" ;; *) STORAGE_PATH="$APP_DIR/backend-php/$STORAGE_DIR" ;; esac
echo "[$DATE] Backing up uploaded files ($STORAGE_PATH) ..."
if [ -d "$STORAGE_PATH" ]; then
  tar -czf "$BACKUP_DIR/storage-$DATE.tar.gz" -C "$(dirname "$STORAGE_PATH")" "$(basename "$STORAGE_PATH")"
else
  echo "  (no $STORAGE_PATH directory - skipped, nothing uploaded yet)"
fi

echo "[$DATE] Pruning backups older than $KEEP_DAYS days ..."
find "$BACKUP_DIR" -maxdepth 1 -name '*.gz' -mtime "+$KEEP_DAYS" -print -delete

# Optional second copy (another server or a cloud bucket) - off by default.
# Set REMOTE_BACKUP_DEST to an rclone remote (e.g. "s3:my-bucket/cms-backups/")
# or an rsync/scp target (e.g. "user@otherhost:/backups/cms/") and this will
# copy the two files just created there too. Needs rclone or rsync installed
# and already configured/authenticated - this script does not set that up.
if [ -n "${REMOTE_BACKUP_DEST:-}" ]; then
  echo "[$DATE] Copying to $REMOTE_BACKUP_DEST ..."
  if command -v rclone >/dev/null 2>&1; then
    rclone copy "$BACKUP_DIR/db-$DB_NAME-$DATE.sql.gz" "$REMOTE_BACKUP_DEST"
    [ -f "$BACKUP_DIR/storage-$DATE.tar.gz" ] && rclone copy "$BACKUP_DIR/storage-$DATE.tar.gz" "$REMOTE_BACKUP_DEST"
  elif command -v rsync >/dev/null 2>&1; then
    rsync -a "$BACKUP_DIR/db-$DB_NAME-$DATE.sql.gz" "$REMOTE_BACKUP_DEST"
    [ -f "$BACKUP_DIR/storage-$DATE.tar.gz" ] && rsync -a "$BACKUP_DIR/storage-$DATE.tar.gz" "$REMOTE_BACKUP_DEST"
  else
    echo "  REMOTE_BACKUP_DEST is set but neither rclone nor rsync is installed - skipped." >&2
  fi
fi

echo "[$DATE] Done: $BACKUP_DIR/db-$DB_NAME-$DATE.sql.gz"
