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
# Added 2026-12-16 (NOT yet run on a Linux server; FINAL_CONFERENCE_FEATURES_TEST_PLAN.md):
#   cms.sh stop | restart [SERVICE]   stops (data kept) / restarts the stack or one service
#   cms.sh health             exit 0 only if every container runs (and is healthy where it has a check) and
#                             /api/health answers; for cron and uptime checks
#   cms.sh email              e-mail queue: counts by status, oldest waiting, failures in 24 h, worker hold (read only)
#   cms.sh grants [--apply]   the application account's least-privilege rights (database-schema/app-privileges.txt);
#                             without --apply it only lists what would change
#   cms.sh monitor-accounts   creates the restricted monitoring accounts (server status only / email-panel columns)
#   cms.sh schema ARGS        reviewed schema changes via scripts/db-changes.sh (status | precheck | apply next |
#                             rollback last | adopt | verify); apply/rollback need CMS_CHANGE_APPROVED=<change id> and
#                             use the newest backup in $BACKUP_DIR (SCHEMA_BACKUP=DIR to choose another)
#   cms.sh schedule           writes /etc/cron.d/conference-cms (daily backup, weekly restore check, health every 5 min)
# Added 2026-12-19 (NOT yet run on a Linux server):
#   cms.sh monitor alerts|full|off|status   optional monitoring (MONITORING_AND_ALERTING.md section 7): alerts = collectors
#                             + Prometheus, every rule evaluated (528 MB limit); full = + Grafana on 127.0.0.1 (848 MB);
#                             off = removed again (history kept); status = the alerts firing now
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
# Certificates, invitations and password-reset links carry APP_URL (= https://SITE) permanently: a placeholder, local or
# private SITE would put a non-public address into every certificate's QR code. Rehearsals set CMS_REHEARSAL=1.
public_site() {
  [ -n "${CMS_REHEARSAL:-}" ] && return 0
  case "$(val SITE)" in
    ''|localhost|*.localhost|*.local|*.test|*.invalid|*.example|example.*|*.example.org|*.example.com|*[!a-zA-Z0-9.-]*) die "SITE=$(val SITE) is not a public domain (production.env)";;
    *[a-zA-Z]*) ;;
    *) die "SITE=$(val SITE) looks like an IP address: certificates need the public domain (production.env)";;
  esac
}
root_sql() { "${DC[@]}" exec -T mysql sh -c 'MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysql -uroot -N -B "$@"' sh "$@"; }
rand() { head -c 48 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c "${1:-40}"; }

case "${1:-status}" in
  secrets)
    chmod 600 "$ENV_FILE"
    for k in SESSION_SECRET DB_PASSWORD MYSQL_ROOT_PASSWORD REDIS_PASSWORD S3_SECRET BREVO_WEBHOOK_SECRET DB_MONITOR_PASSWORD DB_GRAFANA_PASSWORD GRAFANA_PASSWORD; do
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
    # MySQL's own user (uid 999 in the image) reads it once: the folder too (mode 700), or the image's entrypoint cannot
    # list it and the first start fails (found in the Linux rehearsal 2026-12-23; Windows bind mounts hid it).
    chown 999:999 "$HOME_DIR/init" "$f" 2>/dev/null || true
    echo "written: $f (the same accounts as the operational copy; new passwords)" ;;

  up)
    public_site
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
    # The application account's rights as on this computer AFTER the 2026-12-11 hardening (DELETE only on the keep-list)
    # and, once the 2026-12-15 changes exist, the feature grants: one definition, database-schema/app-privileges.txt.
    # (Until 2026-12-16 this step granted UPDATE and DELETE on every table, which would have undone delete-narrow.)
    "$0" grants --apply
    "$0" monitor-accounts
    docker run --rm --network none -v "${PROJECT}_storage-data:/data" -v "$dir:/in:ro" --user root conference-cms:local \
      sh -c 'tar --xattrs --xattrs-include="user.*" -xzf /in/files.tar.gz -C /data && chown -R www-data:www-data /data' || die "file restore failed"
    # Old queued email (links to localhost) is never sent from the server.
    sed -i "s|^EMAIL_WORKER_NOT_BEFORE=.*|EMAIL_WORKER_NOT_BEFORE=$(date -u +%Y-%m-%dT%H:%M:%SZ)|" "$ENV_FILE"
    "${DC[@]}" up -d "${BUILD[@]}" --wait
    echo "Migrated from $dir. Next: cms.sh verify is not meaningful here (the source is another computer); compare the"
    echo "row counts printed by backup-live.bat's restore check with: cms.sh status, then sign in." ;;

  update)
    public_site
    "$0" backup
    for i in conference-cms conference-cms-gateway; do docker image inspect "$i:local" >/dev/null 2>&1 && docker tag "$i:local" "$i:previous"; done
    "${DC[@]}" build && "${DC[@]}" up -d --wait && "$0" status ;;

  rollback)
    for i in conference-cms conference-cms-gateway; do docker image inspect "$i:previous" >/dev/null || die "no :previous image"; docker tag "$i:previous" "$i:local"; done
    "${DC[@]}" up -d --no-build --force-recreate --wait && "$0" status ;;

  stop) "${DC[@]}" stop ;;
  restart) "${DC[@]}" restart ${2:-}; "$0" status ;;

  health)
    bad=0
    while IFS=$'\t' read -r name state health; do
      case "$state/$health" in running/healthy|running/) ;; *) echo "NOT OK: $name ($state${health:+, $health})"; bad=1;; esac
    done < <("${DC[@]}" ps -a --format '{{.Name}}\t{{.State}}\t{{.Health}}' | grep -v -- '-mail-catcher-')
    "${CURL[@]}" -fsS --max-time 5 "$URL/api/health" >/dev/null || { echo "NOT OK: $URL/api/health"; bad=1; }
    [ $bad = 0 ] && echo "OK: every container runs, $URL/api/health answers"; exit $bad ;;

  email)
    root_sql -e "SELECT CONCAT(status, ': ', COUNT(*)) FROM \`$DB\`.email_logs GROUP BY status ORDER BY status"
    root_sql -e "SELECT CONCAT('oldest waiting: ', IFNULL(MIN(queued_at), '-'), ' UTC; failed in the last 24 h: ', IFNULL(SUM(status = 'failed' AND queued_at > UTC_TIMESTAMP() - INTERVAL 1 DAY), 0)) FROM \`$DB\`.email_logs WHERE status IN ('queued', 'sending', 'failed')"
    echo "EMAIL_MODE=$(val EMAIL_MODE) EMAIL_WORKER_ENABLED=$(val EMAIL_WORKER_ENABLED) EMAIL_WORKER_NOT_BEFORE=$(val EMAIL_WORKER_NOT_BEFORE) EMAIL_DAILY_LIMIT=$(val EMAIL_DAILY_LIMIT)"
    echo "(read only: nothing is sent or re-queued here; addresses and contents are not shown)" ;;

  grants)
    P="$ROOT/database-schema/app-privileges.txt"; [ -f "$P" ] || die "$P missing"
    noupd=" $(tr -d '\r' < "$P" | grep '^no-update:' | cut -d: -f2) "; del=" $(tr -d '\r' < "$P" | grep '^delete:' | cut -d: -f2) "
    # The table list is read on descriptor 3: root_sql (docker compose exec) inside the loop would otherwise consume the
    # rest of the list from standard input, and only the first table was checked (found in the Linux rehearsal 2026-12-23).
    sqlf=(); while read -r t <&3; do
      have="$(root_sql -e "SELECT Table_priv FROM mysql.tables_priv WHERE Db='$DB' AND User='$DBUSER' AND Host='%' AND Table_name='$t'")"
      want_u=1; case "$noupd" in *" $t "*) want_u=0;; esac; want_d=0; case "$del" in *" $t "*) want_d=1;; esac
      has_u=0; case ",$have," in *,Update,*) has_u=1;; esac; has_d=0; case ",$have," in *,Delete,*) has_d=1;; esac
      [ $want_u = 1 ] && [ $has_u = 0 ] && sqlf+=("GRANT UPDATE ON \`$DB\`.\`$t\` TO '$DBUSER'@'%';")
      [ $want_u = 0 ] && [ $has_u = 1 ] && sqlf+=("REVOKE UPDATE ON \`$DB\`.\`$t\` FROM '$DBUSER'@'%';")
      [ $want_d = 1 ] && [ $has_d = 0 ] && sqlf+=("GRANT DELETE ON \`$DB\`.\`$t\` TO '$DBUSER'@'%';")
      [ $want_d = 0 ] && [ $has_d = 1 ] && sqlf+=("REVOKE DELETE ON \`$DB\`.\`$t\` FROM '$DBUSER'@'%';")
    done 3< <(root_sql -e "SELECT table_name FROM information_schema.tables WHERE table_schema='$DB' AND table_type='BASE TABLE' ORDER BY 1")
    # Database-wide rights must stay SELECT and INSERT only.
    dbwide="$(root_sql -e "SELECT CONCAT(Update_priv, Delete_priv, Drop_priv, Alter_priv) FROM mysql.db WHERE Db='$DB' AND User='$DBUSER'")"
    case "$dbwide" in NNNN|'') ;; *) sqlf+=("REVOKE UPDATE, DELETE, DROP, ALTER ON \`$DB\`.* FROM '$DBUSER'@'%';");; esac
    if [ ${#sqlf[@]} = 0 ]; then echo "application account '$DBUSER': rights already exactly as database-schema/app-privileges.txt"
    else printf '  %s\n' "${sqlf[@]}"
      if [ "${2:-}" = --apply ]; then printf '%s\n' "${sqlf[@]}" | root_sql && echo "applied ${#sqlf[@]} change(s)"; else echo "(dry run: add --apply)"; fi; fi
    root_sql -e "SELECT CONCAT('now: UPDATE on ', IFNULL(SUM(FIND_IN_SET('Update', Table_priv) > 0), 0), ' tables, DELETE on ', IFNULL(SUM(FIND_IN_SET('Delete', Table_priv) > 0), 0)) FROM mysql.tables_priv WHERE Db='$DB' AND User='$DBUSER'" ;;

  monitor-accounts)
    # The same two accounts as scripts/db-hardening.ps1 monitor-account; the passwords come from production.env
    # (cms.sh secrets). Without them the exporter and Grafana would not start (compose.production.yaml requires them).
    mu="$(val DB_MONITOR_USER)"; mp="$(val DB_MONITOR_PASSWORD)"; gu="$(val DB_GRAFANA_USER)"; gp="$(val DB_GRAFANA_PASSWORD)"
    [ -n "$mu" ] && [ -n "$mp" ] && [ -n "$gu" ] && [ -n "$gp" ] || die "DB_MONITOR_USER/_PASSWORD and DB_GRAFANA_USER/_PASSWORD must be set (cms.sh secrets)"
    root_sql -e "CREATE USER IF NOT EXISTS '$mu'@'%' IDENTIFIED BY '$mp' WITH MAX_USER_CONNECTIONS 3; GRANT PROCESS, REPLICATION CLIENT ON *.* TO '$mu'@'%';
      CREATE USER IF NOT EXISTS '$gu'@'%' IDENTIFIED BY '$gp' WITH MAX_USER_CONNECTIONS 3;
      GRANT SELECT (status, error_message, attempts, queued_at, sent_at) ON \`$DB\`.email_logs TO '$gu'@'%';
      GRANT SELECT (setting_key, setting_value, updated_at) ON \`$DB\`.platform_settings TO '$gu'@'%';"
    root_sql -e "SHOW GRANTS FOR '$mu'@'%'; SHOW GRANTS FOR '$gu'@'%'" ;;

  schema)
    shift; c="$("${DC[@]}" ps -q mysql)"; [ -n "$c" ] || die "MySQL is not running"
    b=(); case "${1:-status}" in apply|rollback|precheck) b=(--backup "${SCHEMA_BACKUP:-$(ls -1d "$BACKUP_DIR"/[0-9]*-[0-9]* 2>/dev/null | sort | tail -n1)}");; esac
    bash "$ROOT/scripts/db-changes.sh" --container "$c" "$DB" "${@:-status}" "${b[@]}" ;;

  schedule)
    me="$(cd "$(dirname "$0")" && pwd)/$(basename "$0")"; f=/etc/cron.d/conference-cms; hc="$(val HEALTHCHECK_URL)"
    cat > "$f" <<CRON
# Conference CMS (written by cms.sh schedule). Server time zone: $(date +%Z). Logs: /var/log/conference-cms-*.log
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
30 2 * * * root $me backup >> /var/log/conference-cms-backup.log 2>&1
0 4 * * 0 root $me verify >> /var/log/conference-cms-verify.log 2>&1
*/5 * * * * root $me health >> /var/log/conference-cms-health.log 2>&1 || { [ -n "$hc" ] && curl -fsS -m 10 "$hc/fail" >/dev/null; }
15 * * * * root [ "\$(df --output=pcent / | tail -1 | tr -dc 0-9)" -lt 80 ] || { [ -n "$hc" ] && curl -fsS -m 10 "$hc/fail" >/dev/null; }
CRON
    chmod 644 "$f"
    cat > /etc/logrotate.d/conference-cms <<'ROT'
/var/log/conference-cms-*.log {
  weekly
  rotate 8
  compress
  missingok
  notifempty
}
ROT
    echo "written: $f and /etc/logrotate.d/conference-cms"; cat "$f" ;;

  monitor)
    # Order matters (as in scripts/scalable.ps1 -Monitoring): nginx looks up log-exporter when it starts, so the exporter
    # runs BEFORE METRICS_LOG is set, and METRICS_LOG is cleared BEFORE the exporter goes; otherwise the gateway cannot
    # start (seen on the test copy 2026-12-11). Without METRICS_LOG the web alerts (server errors, slow responses, feature
    # endpoints) never fire. "off" removes the containers, so "cms.sh health" does not report stopped ones.
    mons=(log-exporter redis-exporter mysql-exporter docker-api container-stats prometheus grafana)
    logline='access_log syslog:server=log-exporter:5531,tag=nginx timing;'
    setkv() { if grep -qE "^$1=" "$ENV_FILE"; then sed -i "s|^$1=.*|$1=$2|" "$ENV_FILE"; else printf '%s=%s\n' "$1" "$2" >> "$ENV_FILE"; fi; }
    case "${2:-status}" in
      alerts|full)
        [ -n "$(val DB_MONITOR_USER)" ] && [ -n "$(val DB_MONITOR_PASSWORD)" ] || die "the restricted exporter account is missing: cms.sh secrets, then cms.sh monitor-accounts"
        profile=alerts
        if [ "$2" = full ]; then
          profile=monitoring
          [ -n "$(val DB_GRAFANA_USER)" ] && [ -n "$(val DB_GRAFANA_PASSWORD)" ] || die "the restricted Grafana account is missing: cms.sh monitor-accounts"
          [ -n "$(val GRAFANA_PASSWORD)" ] || die "GRAFANA_PASSWORD is empty (Grafana would keep its default admin password): cms.sh secrets"
        fi
        "${DC[@]}" --profile "$profile" up -d --no-build --no-deps log-exporter
        setkv METRICS_LOG "$logline"
        "${DC[@]}" --profile "$profile" up -d --no-build --wait
        [ "$2" = alerts ] && "${DC[@]}" --profile monitoring rm -s -f grafana >/dev/null 2>&1
        "$0" status ;;
      off)
        setkv METRICS_LOG ''
        "${DC[@]}" up -d --no-build --wait gateway
        "${DC[@]}" --profile monitoring rm -s -f "${mons[@]}"
        echo "monitoring removed; its history (volume prometheus-data) is kept" ;;
      status)
        # (pipefail: "no alert" must not read as "not running", so the answer is fetched first)
        out="$("${DC[@]}" --profile monitoring exec -T prometheus wget -qO- 'http://localhost:9090/api/v1/alerts' 2>/dev/null)" \
          || { echo "monitoring is not running (cms.sh monitor alerts)"; exit 0; }
        firing="$(printf '%s' "$out" | grep -oE '"alertname":"[A-Za-z]+"|"state":"(firing|pending)"' | paste -d' ' - - | sed 's/"//g' || true)"
        echo "${firing:-no alert firing or pending}" ;;
      *) die "usage: cms.sh monitor alerts|full|off|status" ;;
    esac ;;

  logs) "${DC[@]}" logs --tail 200 --timestamps ${2:-} ;;
  *) sed -n '2,33p' "$0"; exit 2 ;;
esac
