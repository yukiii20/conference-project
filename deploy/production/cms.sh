#!/usr/bin/env bash
# Operates the Conference CMS on the public Linux server: the same Docker stack as this computer's live copy
# (scripts/scalable.ps1 -Live), plus Caddy for HTTPS (compose.production.yaml). Prepared 2026-12-11; NOT deployed.
# Run as root (or a member of the docker group) from the project folder. Procedure: PUBLIC_DEPLOYMENT_PLAN.md.
#
#   cms.sh secrets            fills every EMPTY random value in production.env (never changes a filled one)
#   cms.sh init               writes the MySQL first-start file (database, owner account, application account)
#   cms.sh up                 builds the images if needed and starts everything; sets the binary-log retention
#   cms.sh status             containers, health, last backup
#   cms.sh backup             database + files + checksums in $BACKUP_DIR; copies them off-site (restic, encrypted)
#                             when restic.env exists; pings $HEALTHCHECK_URL after a good run
#   cms.sh verify [DIR]       restores a backup (default: newest) into a throw-away MySQL with no network; compares
#                             tables, triggers, foreign keys and rows with the running database
#   cms.sh migrate DIR        ONE TIME, on a fresh server: loads a backup made on this computer (backup-live.bat)
#   cms.sh update             backup, keeps the running images as :previous, builds the current code, restarts
#   cms.sh rollback           returns to the :previous images (data is not changed by an update or a rollback)
#   cms.sh logs [SERVICE]     the last 200 lines
set -euo pipefail

ROOT="${CMS_ROOT:-$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)}"   # CMS_ROOT: only for a rehearsal on Windows
CONF="${CMS_CONF:-/etc/conference-cms}"
ENV_FILE="${CMS_ENV_FILE:-$CONF/production.env}"
PROJECT="${CMS_PROJECT:-cms}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/conference-cms}"
KEEP="${KEEP:-14}"
DC=(docker compose -p "$PROJECT" --env-file "$ENV_FILE" -f "$ROOT/deploy/scalable/compose.yaml" -f "$ROOT/deploy/scalable/live.yaml" -f "$ROOT/deploy/production/compose.production.yaml")

die() { echo "PROBLEM: $*" >&2; exit 1; }
val() { grep -E "^$1=" "$ENV_FILE" | tail -n1 | cut -d= -f2- || true; }   # empty when the key is missing
[ -f "$ENV_FILE" ] || die "$ENV_FILE is missing (copy deploy/production/production.env.example there, chmod 600)."
DB="$(val DB_NAME)"; DBUSER="$(val DB_USER)"; HOME_DIR="$(val CMS_SCALE_HOME)"
# Owner of the triggers (DEFINER in the dump): cms_local_app -> cms_local_owner, as on this computer.
OWNER="${DBUSER%_app}_owner"
URL="https://$(val SITE)$(val PORT_SUFFIX)"
# CMS_NO_BUILD=1: start the existing images (a rehearsal on a computer whose :local images belong to another copy).
BUILD=(--build); [ -n "${CMS_NO_BUILD:-}" ] && BUILD=(--no-build)
# CMS_CURL_OPTS=-k only for a rehearsal with Caddy's local certificate.
CURL=(curl ${CMS_CURL_OPTS:-})
root_sql() { "${DC[@]}" exec -T mysql sh -c 'MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysql -uroot -N -B "$@"' sh "$@"; }
rand() { head -c 48 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c "${1:-40}"; }

case "${1:-status}" in
  secrets)
    chmod 600 "$ENV_FILE"
    for k in SESSION_SECRET DB_PASSWORD MYSQL_ROOT_PASSWORD REDIS_PASSWORD S3_SECRET BREVO_WEBHOOK_SECRET; do
      if [ -z "$(val "$k")" ]; then sed -i "s|^$k=\$|$k=$(rand 40)|" "$ENV_FILE"; echo "generated $k"; else echo "kept $k"; fi
    done ;;

  init)
    mkdir -p "$HOME_DIR/init"; chmod 700 "$HOME_DIR/init"
    f="$HOME_DIR/init/10-cms.sql"; [ -s "$f" ] && die "$f exists already (it is read only by an empty database)."
    ( umask 077; cat > "$f" <<SQL
CREATE DATABASE $DB CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
CREATE USER '$OWNER'@'localhost' IDENTIFIED BY '$(rand 40)' ACCOUNT LOCK;
GRANT SELECT, INSERT, UPDATE, DELETE, TRIGGER ON \`$DB\`.* TO '$OWNER'@'localhost';
CREATE USER '$DBUSER'@'%' IDENTIFIED BY '$(val DB_PASSWORD)';
GRANT SELECT, INSERT ON \`$DB\`.* TO '$DBUSER'@'%';
CREATE TABLE $DB.roles (code VARCHAR(40) PRIMARY KEY);
SQL
    )
    # MySQL's own user (uid 999 in the image) reads it once.
    chown 999:999 "$f" 2>/dev/null || true
    echo "written: $f (the same accounts as the operational copy; new passwords)" ;;

  up)
    "${DC[@]}" up -d "${BUILD[@]}" --wait
    root_sql -e "SET PERSIST binlog_expire_logs_seconds = 1209600" && echo "binary log kept 14 days"
    "${CURL[@]}" -fsS "$URL/api/health" && echo ;;

  status)
    "${DC[@]}" ps --format 'table {{.Name}}\t{{.Status}}'
    "${CURL[@]}" -fsS --max-time 5 "$URL/api/health" || echo "$URL/api/health does not answer"
    echo; echo "Last backup: $(cat "$BACKUP_DIR/LAST-RESULT.txt" 2>/dev/null || echo 'none yet')" ;;

  backup)
    ts="$(date -u +%Y%m%d-%H%M%S)"; dir="$BACKUP_DIR/$ts"; mkdir -p "$dir"; chmod 700 "$BACKUP_DIR"
    fail() { echo "$(date -u +%FT%TZ) FAILED $*" > "$BACKUP_DIR/LAST-RESULT.txt"; die "$*"; }
    "${DC[@]}" exec -T mysql sh -c 'export MYSQL_PWD=$MYSQL_ROOT_PASSWORD; SD=; [ "$(mysql -uroot -N -e "SELECT @@log_bin")" = 1 ] && SD=--source-data=2; mysqldump -uroot --single-transaction $SD --triggers --hex-blob --set-gtid-purged=OFF "$0" | gzip > /tmp/db.sql.gz && gzip -t /tmp/db.sql.gz' "$DB" || fail "database dump"
    "${DC[@]}" cp mysql:/tmp/db.sql.gz "$dir/database.sql.gz" || fail "database copy"
    docker run --rm --network none -v "${PROJECT}_storage-data:/data:ro" -v "$dir:/out" --user root conference-cms:local \
      tar --xattrs --xattrs-include='user.*' -czf /out/files.tar.gz -C /data . || fail "file archive"
    git -C "$ROOT" rev-parse --short HEAD > "$dir/COMMIT.txt" 2>/dev/null || true
    (cd "$dir" && sha256sum database.sql.gz files.tar.gz > SHA256SUMS.txt)
    # Newest $KEEP complete backups stay on the server; folders with KEEP.txt are never removed.
    ls -1d "$BACKUP_DIR"/[0-9]*-[0-9]* 2>/dev/null | sort -r | while read -r d; do [ -f "$d/SHA256SUMS.txt" ] && [ ! -f "$d/KEEP.txt" ] && echo "$d"; done | tail -n +$((KEEP + 1)) | xargs -r rm -rf
    if [ -f "$CONF/restic.env" ]; then
      # Off-site and encrypted (AES-256, key only in restic.env and your password manager); 14 daily, 8 weekly, 6 monthly.
      docker run --rm --env-file "$CONF/restic.env" -v "$BACKUP_DIR:/backups:ro" -v "$CONF/restic-cache:/root/.cache/restic" restic/restic:0.17.3 \
        backup --host conference-cms --tag daily "/backups/$ts" || fail "off-site copy"
      docker run --rm --env-file "$CONF/restic.env" -v "$CONF/restic-cache:/root/.cache/restic" restic/restic:0.17.3 \
        forget --host conference-cms --keep-daily 14 --keep-weekly 8 --keep-monthly 6 --prune >/dev/null || fail "off-site retention"
      offsite="; off-site copy OK"
    else offsite="; NO off-site copy ($CONF/restic.env missing)"; fi
    echo "$(date -u +%FT%TZ) OK $dir$offsite" | tee "$BACKUP_DIR/LAST-RESULT.txt"
    hc="$(val HEALTHCHECK_URL)"; [ -n "$hc" ] && curl -fsS -m 10 "$hc" >/dev/null || true ;;

  verify)
    dir="${2:-$(ls -1d "$BACKUP_DIR"/[0-9]*-[0-9]* | sort | tail -n1)}"
    (cd "$dir" && sha256sum -c --quiet SHA256SUMS.txt) || die "checksums do not match in $dir"
    gzip -t "$dir/database.sql.gz" && gunzip -c "$dir/files.tar.gz" | tar -t >/dev/null || die "archive damaged"
    pw="$(rand 24)"; name="cms-verify-$$"
    docker run -d --rm --name "$name" --network none -e MYSQL_ROOT_PASSWORD="$pw" mysql:8.0 --skip-log-bin >/dev/null
    trap 'docker rm -f "$name" >/dev/null 2>&1 || true' EXIT
    for i in $(seq 1 60); do docker exec -e MYSQL_PWD="$pw" "$name" mysql -uroot -e 'SELECT 1' >/dev/null 2>&1 && break; sleep 2; done
    docker exec -e MYSQL_PWD="$pw" "$name" mysql -uroot -e "CREATE DATABASE $DB"
    gunzip -c "$dir/database.sql.gz" | docker exec -i -e MYSQL_PWD="$pw" "$name" mysql -uroot "$DB" || die "restore failed"
    q="SELECT (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB'),(SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema='$DB'),(SELECT COUNT(*) FROM information_schema.referential_constraints WHERE constraint_schema='$DB')"
    a="$(docker exec -e MYSQL_PWD="$pw" "$name" mysql -uroot -N -B -e "$q")"; b="$(root_sql -e "$q")"
    echo "restored copy: tables/triggers/foreign keys $a; running database $b"
    [ "$a" = "$b" ] || die "the restored structure differs from the running database"
    rows="SELECT table_name FROM information_schema.tables WHERE table_schema='$DB' ORDER BY 1"
    diffs=0; for t in $(root_sql -e "$rows"); do
      x="$(docker exec -e MYSQL_PWD="$pw" "$name" mysql -uroot -N -B -e "SELECT COUNT(*) FROM \`$DB\`.\`$t\`")"; y="$(root_sql -e "SELECT COUNT(*) FROM \`$DB\`.\`$t\`")"
      [ "$x" = "$y" ] || { echo "  rows differ in $t: backup $x, now $y (normal for tables written since the backup)"; diffs=$((diffs + 1)); }
    done
    echo "OK: $dir restores completely ($diffs table(s) changed since the backup)" ;;

  migrate)
    dir="${2:?the backup folder copied from this computer (database.sql.gz, files.tar.gz, SHA256SUMS.txt)}"
    # A Windows backup lists upper-case hashes with CRLF line ends; its config\ folder (passwords) is never copied here.
    sums="$(tr -d '\r' < "$dir/SHA256SUMS.txt" | grep -E '  (database\.sql\.gz|files\.tar\.gz)$' | awk '{print tolower($1)"  "$2}')"
    [ "$(printf '%s\n' "$sums" | grep -c .)" = 2 ] || die "SHA256SUMS.txt in $dir does not list database.sql.gz and files.tar.gz"
    (cd "$dir" && printf '%s\n' "$sums" | sha256sum -c --quiet) || die "checksums do not match"
    [ "$(root_sql -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB'")" = 1 ] || die "the server database is not empty: migrate runs once, on a fresh server only"
    "${DC[@]}" stop https gateway app worker scheduler
    gunzip -c "$dir/database.sql.gz" | "${DC[@]}" exec -T mysql sh -c 'MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysql -uroot "$0"' "$DB" || die "database restore failed"
    # The application account's rights exactly as on this computer: UPDATE and DELETE on every table except the
    # append-only audit log (checked 2026-12-11 on the live copy: 70 of 71 tables).
    root_sql -e "SELECT CONCAT('GRANT UPDATE, DELETE ON \`$DB\`.\`', table_name, '\` TO ''$DBUSER''@''%'';') FROM information_schema.tables WHERE table_schema='$DB' AND table_name <> 'audit_logs'" | root_sql
    docker run --rm --network none -v "${PROJECT}_storage-data:/data" -v "$dir:/in:ro" --user root conference-cms:local \
      sh -c 'tar --xattrs --xattrs-include="user.*" -xzf /in/files.tar.gz -C /data && chown -R www-data:www-data /data' || die "file restore failed"
    # Old queued email (links to localhost) is never sent from the server.
    sed -i "s|^EMAIL_WORKER_NOT_BEFORE=.*|EMAIL_WORKER_NOT_BEFORE=$(date -u +%Y-%m-%dT%H:%M:%SZ)|" "$ENV_FILE"
    "${DC[@]}" up -d "${BUILD[@]}" --wait
    echo "Migrated from $dir. Next: cms.sh verify is not meaningful here (the source is another computer); compare the"
    echo "row counts printed by backup-live.bat's restore check with: cms.sh status, then sign in." ;;

  update)
    "$0" backup
    for i in conference-cms conference-cms-gateway; do docker image inspect "$i:local" >/dev/null 2>&1 && docker tag "$i:local" "$i:previous"; done
    "${DC[@]}" build && "${DC[@]}" up -d --wait && "$0" status ;;

  rollback)
    for i in conference-cms conference-cms-gateway; do docker image inspect "$i:previous" >/dev/null || die "no :previous image"; docker tag "$i:previous" "$i:local"; done
    "${DC[@]}" up -d --no-build --force-recreate --wait && "$0" status ;;

  logs) "${DC[@]}" logs --tail 200 --timestamps ${2:-} ;;
  *) sed -n '2,20p' "$0"; exit 2 ;;
esac
