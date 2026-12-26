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
#   cms.sh release DIR        backup, keeps the running images, loads the VERIFIED images saved in DIR (app.tar,
#                             gateway.tar, SHA256SUMS.txt; scanned before), restarts. Preferred over update (L-1)
#   cms.sh update             backup, keeps the running images, builds the current code, restarts (a new, unscanned
#                             build: scan it, LINUX_DEPLOYMENT_VERIFICATION.md section 4)
#   cms.sh rollback [TAG]     returns to :previous (or :TAG, e.g. pre-20270110-093000) and restarts only the
#                             application services; ROLLBACK_ALL=1 recreates every service (data is never changed)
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
# Added 2026-12-26 (final hosting preparation; FINAL_HOSTING_PROGRESS.md):
#   cms.sh erasure-report EMAIL          what the database holds about one person (counts only)
#   cms.sh erase-person EMAIL [--apply]  erasure on request (RETENTION_AND_ERASURE.md section 2; the same SQL as
#                             scripts/db-hardening.ps1 erase-person); --apply needs a good backup of the last 2 hours
#   release / rollback TAG / Caddy aliases (SITE_ALIASES) as above
set -euo pipefail

ROOT="${CMS_ROOT:-$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)}"   # CMS_ROOT: only for a rehearsal on Windows
CONF="${CMS_CONF:-/etc/conference-cms}"
ENV_FILE="${CMS_ENV_FILE:-$CONF/production.env}"
PROJECT="${CMS_PROJECT:-cms}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/conference-cms}"
KEEP="${KEEP:-14}"
export CMS_CONF="$CONF"   # compose.production.yaml mounts $CMS_CONF/caddy (alias redirects)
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
# Caddy's optional alias redirects (SITE_ALIASES=www.example.org,example.org -> 301 to https://SITE). Written before
# every start, so changing SITE_ALIASES and running cms.sh up is enough.
caddy_aliases() {
  mkdir -p "$CONF/caddy"; local f="$CONF/caddy/aliases.caddy" a
  a="$(val SITE_ALIASES | tr -d ' ')"
  if [ -z "$a" ]; then rm -f "$f"; return 0; fi
  case "$a" in *[!a-zA-Z0-9.,-]*) die "SITE_ALIASES may contain only host names separated by commas";; esac
  printf '# written by cms.sh (SITE_ALIASES)\n%s {\n\tredir https://%s%s{uri} permanent\n}\n' "${a//,/, }" "$(val SITE)" "$(val PORT_SUFFIX)" > "$f"
  chmod 644 "$f"
}
# Before an update or release: the running images are kept twice, as :previous (what rollback uses) and as a dated
# :pre-<time> tag, so a second update never destroys the last good version (L-2).
keep_running() {
  local ts i; ts="$(date -u +%Y%m%d-%H%M%S)"
  for i in conference-cms conference-cms-gateway; do
    docker image inspect "$i:local" >/dev/null 2>&1 || continue
    docker tag "$i:local" "$i:previous"; docker tag "$i:local" "$i:pre-$ts"
  done
  echo "kept the running images as :previous and :pre-$ts"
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
    public_site; caddy_aliases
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
    # The same MySQL build the server runs (pinned in compose.production.yaml), not whatever mysql:8.0 means today.
    img="$(docker inspect -f '{{.Config.Image}}' "$("${DC[@]}" ps -q mysql)" 2>/dev/null || echo mysql:8.0)"
    docker run -d --rm --name "$name" --network none -e MYSQL_ROOT_PASSWORD="$pw" "$img" --skip-log-bin >/dev/null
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
    # Every trigger runs as its DEFINER. A backup from a copy with other account names (e.g. the test copy's
    # cms_scale_owner) loads fine, but then every write to a table with a trigger fails with error 1449 (found in the
    # Linux rehearsal 2026-12-26). Live's backup uses cms_local_owner, the account cms.sh init creates.
    missing="$(root_sql -e "SELECT GROUP_CONCAT(DISTINCT t.definer) FROM information_schema.triggers t WHERE t.trigger_schema = '$DB' AND NOT EXISTS (SELECT 1 FROM mysql.user u WHERE CONCAT(u.user, '@', u.host) = t.definer)")"
    [ -z "$missing" ] || [ "$missing" = NULL ] || die "the backup's triggers run as $missing, which does not exist here: DB_USER in production.env must match the source copy (live: cms_local_app). The stack stays stopped. Fix DB_USER, reset the empty server (docker compose -p cms down -v; rm -r CMS_SCALE_HOME/init; cms.sh init; cms.sh up) and migrate again."
    # The application account's rights as on this computer AFTER the 2026-12-11 hardening (DELETE only on the keep-list)
    # and, once the 2026-12-15 changes exist, the feature grants: one definition, database-schema/app-privileges.txt.
    # (Until 2026-12-16 this step granted UPDATE and DELETE on every table, which would have undone delete-narrow.)
    "$0" grants --apply
    "$0" monitor-accounts
    docker run --rm --network none -v "${PROJECT}_storage-data:/data" -v "$dir:/in:ro" --user root conference-cms:local \
      sh -c 'tar --xattrs --xattrs-include="user.*" -xzf /in/files.tar.gz -C /data && chown -R www-data:www-data /data' || die "file restore failed"
    # Old queued email (links to localhost) is never sent from the server.
    sed -i "s|^EMAIL_WORKER_NOT_BEFORE=.*|EMAIL_WORKER_NOT_BEFORE=$(date -u +%Y-%m-%dT%H:%M:%SZ)|" "$ENV_FILE"
    caddy_aliases
    "${DC[@]}" up -d "${BUILD[@]}" --wait
    echo "Migrated from $dir. Next: cms.sh verify is not meaningful here (the source is another computer); compare the"
    echo "row counts printed by backup-live.bat's restore check with: cms.sh status, then sign in." ;;

  update)
    public_site; caddy_aliases
    "$0" backup
    keep_running
    "${DC[@]}" build && "${DC[@]}" up -d --wait && "$0" status ;;

  release)
    # The verified images, exactly: on the computer where they were tested and scanned,
    #   docker save conference-cms:<tag> -o app.tar; docker save conference-cms-gateway:<tag> -o gateway.tar
    #   sha256sum app.tar gateway.tar > SHA256SUMS.txt      (copy the three files to the server, e.g. /root/release)
    public_site; caddy_aliases
    dir="${2:?the folder with app.tar, gateway.tar and SHA256SUMS.txt}"
    # Text mode ("hash  file") and binary mode ("hash *file", e.g. Git Bash on Windows) are both accepted.
    sums="$(tr -d '\r' < "$dir/SHA256SUMS.txt" | grep -E ' [ *](app|gateway)\.tar$' | awk '{f=$2; sub(/^\*/, "", f); print tolower($1)"  "f}')"
    [ "$(printf '%s\n' "$sums" | grep -c .)" = 2 ] || die "SHA256SUMS.txt in $dir does not list app.tar and gateway.tar"
    (cd "$dir" && printf '%s\n' "$sums" | sha256sum -c --quiet) || die "checksums do not match"
    "$0" backup
    keep_running
    for pair in app.tar:conference-cms gateway.tar:conference-cms-gateway; do
      ref="$(docker load -i "$dir/${pair%%:*}" | sed -n 's/^Loaded image: //p' | tail -n1)"
      [ -n "$ref" ] || die "${pair%%:*} holds no tagged image (save it by name, not by ID)"
      case "$ref" in "${pair#*:}":*) ;; *) die "${pair%%:*} holds $ref, not ${pair#*:}";; esac
      docker tag "$ref" "${pair#*:}:local"
      echo "${pair#*:}:local = $ref $(docker image inspect -f '{{.Id}}' "${pair#*:}:local")"
    done
    "${DC[@]}" up -d --no-build --wait && "$0" status ;;

  rollback)
    to="${2:-previous}"
    for i in conference-cms conference-cms-gateway; do docker image inspect "$i:$to" >/dev/null || die "no $i:$to image"; done
    for i in conference-cms conference-cms-gateway; do docker tag "$i:$to" "$i:local"; done
    caddy_aliases
    # Only the services that run the two application images are recreated; MySQL, Redis, storage and Caddy keep
    # running (L-4: recreating everything took about 39 s and restarted MySQL). ROLLBACK_ALL=1 recreates every service.
    if [ -n "${ROLLBACK_ALL:-}" ]; then "${DC[@]}" up -d --no-build --force-recreate --wait
    else "${DC[@]}" up -d --no-build --force-recreate --wait app worker scheduler gateway; fi
    "$0" status ;;

  stop) "${DC[@]}" stop ;;
  restart) "${DC[@]}" restart ${2:-}; "$0" status ;;

  health)
    bad=0
    while IFS=$'\t' read -r name state health; do
      case "$state/$health" in running/healthy|running/) ;; *) echo "NOT OK: $name ($state${health:+, $health})"; bad=1;; esac
    done < <("${DC[@]}" ps -a --format '{{.Name}}\t{{.State}}\t{{.Health}}' | grep -v -- '-mail-catcher-')
    "${CURL[@]}" -fsS --max-time 5 "$URL/api/health" >/dev/null || { echo "NOT OK: $URL/api/health"; bad=1; }
    # Heartbeats (platform_settings, written by the scheduler every minute and the e-mail worker every 30 s).
    # "none" = no row yet (first minute after a start, or an image older than 2026-12-26 without the scheduler
    # heartbeat): reported, not an alarm. A row that stops being renewed is the alarm.
    age() { root_sql -e "SELECT IFNULL(MAX(TIMESTAMPDIFF(SECOND, updated_at, NOW(3))), 'none') FROM \`$DB\`.platform_settings WHERE setting_key = '$1'" 2>/dev/null || echo unreadable; }
    a="$(age scheduler_status)"
    case "$a" in none) echo "note: no scheduler heartbeat yet";; *[!0-9]*|'') echo "NOT OK: scheduler heartbeat $a"; bad=1;;
      *) [ "$a" -le 180 ] || { echo "NOT OK: scheduler heartbeat ${a}s old (announcements, reminders and queue recovery are not running)"; bad=1; };; esac
    if [ "$(val EMAIL_WORKER_ENABLED)" = true ]; then
      a="$(age email_worker_status)"
      case "$a" in none) echo "note: no e-mail worker heartbeat yet";; *[!0-9]*|'') echo "NOT OK: e-mail worker heartbeat $a"; bad=1;;
        *) [ "$a" -le 300 ] || { echo "NOT OK: e-mail worker heartbeat ${a}s old"; bad=1; };; esac
    fi
    # Containers that restarted since the previous check (a crash loop alerts once per new restart).
    st="$BACKUP_DIR/.restart-counts"; now=""
    for c in $("${DC[@]}" ps -q); do now+="$(docker inspect -f '{{.Name}} {{.RestartCount}}' "$c")"$'
'; done
    if [ -f "$st" ]; then
      while read -r n k; do
        [ -n "$n" ] || continue; was="$(awk -v n="$n" '$1 == n {print $2}' "$st")"
        [ -n "$was" ] && [ "$k" -gt "$was" ] && { echo "NOT OK: ${n#/} restarted $((k - was)) time(s) since the last check"; bad=1; }
      done <<< "$now"
    fi
    printf '%s' "$now" > "$st"
    [ $bad = 0 ] && echo "OK: every container runs, $URL/api/health answers, no stale heartbeat, no new restart"; exit $bad ;;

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

  erasure-report|erase-person)
    # Port of scripts/db-hardening.ps1 erasure-report / erase-person (same tables, same SQL; RETENTION_AND_ERASURE.md
    # section 2). The address is checked before it is used in SQL: no quotes, backslashes, backticks or spaces.
    e="$(printf '%s' "${2:-}" | tr 'A-Z' 'a-z')"
    re='^[^@[:space:]'"'"'"`\\]+@[^@[:space:]'"'"'"`\\]+$'
    grep -Eq "$re" <<< "$e" || die "give the e-mail address: cms.sh $1 <address>"
    q() { root_sql -e "$1"; }
    u="$(q "SELECT id FROM \`$DB\`.users WHERE LOWER(email) = '$e'")"
    report() {
      echo "account: $([ -n "$u" ] && echo yes || echo 'none (data may still exist under the e-mail address)')"
      if [ -n "$u" ]; then
        for pc in auth_sessions:user_id audit_logs:actor_user_id email_logs:user_id registrations:user_id conference_members:user_id certificates:user_id; do
          t="${pc%%:*}"; c="${pc#*:}"
          [ -n "$(q "SELECT 1 FROM information_schema.columns WHERE table_schema='$DB' AND table_name='$t' AND column_name='$c'")" ] || continue
          printf '  %-38s %s\n' "$pc" "$(q "SELECT COUNT(*) FROM \`$DB\`.\`$t\` WHERE \`$c\` = '$u'")"
        done
        printf '  %-38s %s\n' 'audit_logs about this person' "$(q "SELECT COUNT(*) FROM \`$DB\`.audit_logs WHERE entity_id = '$u' OR JSON_SEARCH(old_values, 'one', '$e') IS NOT NULL OR JSON_SEARCH(new_values, 'one', '$e') IS NOT NULL")"
      fi
      for pc in email_logs:recipient_email bulk_email_recipients:recipient_email conference_invitations:email submission_authors:email conference_feedback:email suggestions:email; do
        t="${pc%%:*}"; c="${pc#*:}"
        printf '  %-38s %s\n' "$pc" "$(q "SELECT COUNT(*) FROM \`$DB\`.\`$t\` WHERE LOWER(\`$c\`) = '$e'")"
      done
    }
    if [ "$1" = erasure-report ]; then report; echo 'Counts only. The erasure itself: cms.sh erase-person <address> (dry run), then --apply.'; exit 0; fi
    if [ -n "$u" ] && [ -n "$(q "SELECT 1 FROM \`$DB\`.platform_user_roles WHERE user_id = '$u' AND role_code = 'admin'")" ]; then
      die "an administrator account cannot be erased; remove admin access first"
    fi
    report
    echo "==> anonymise the account (as Super Admin > Users > Anonymise does) and revoke its sessions"
    echo "==> replace name/e-mail/contact details in submission_authors, conference_invitations, email_logs, bulk_email_recipients, conference_feedback, suggestions, committee_members, conference_speakers, certificates"
    echo "==> suspend the 2 audit-log triggers, redact old/new values, IP and browser of this person's audit entries, restore the triggers exactly (also on error)"
    echo "==> add one audit entry 'user.erase' without personal values"
    [ "${3:-}" = --apply ] || { echo "(dry run: add --apply)"; exit 0; }
    last="$BACKUP_DIR/LAST-RESULT.txt"
    { [ -n "$(find "$last" -mmin -120 2>/dev/null)" ] && grep -Eq '^[^ ]+ OK ' "$last"; } || die "run cms.sh backup first (a good backup of the last two hours is required)"
    uid="NULL"; [ -n "$u" ] && uid="'$u'"
    anon="CONCAT('anon+', SUBSTRING(REPLACE(UUID(), '-', ''), 1, 16), '@anonymized.invalid')"
    trig="$(q "SELECT CONCAT(trigger_name, '|', definer, '|', event_manipulation) FROM information_schema.triggers WHERE trigger_schema = '$DB' AND event_object_table = 'audit_logs' ORDER BY trigger_name")"
    [ "$(printf '%s\n' "$trig" | grep -c .)" = 2 ] || die "expected 2 audit-log triggers, found $(printf '%s\n' "$trig" | grep -c .); nothing changed"
    total="$(q "SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = '$DB'")"
    suspend=""; recreate="SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';
DELIMITER //"
    while IFS='|' read -r name definer event; do
      [ -n "$name" ] || continue
      suspend+="DROP TRIGGER \`$DB\`.\`$name\`;"$'\n'
      recreate+=$'\n'"CREATE DEFINER='${definer%%@*}'@'${definer#*@}' TRIGGER \`$DB\`.\`$name\` BEFORE $event ON \`$DB\`.audit_logs FOR EACH ROW BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The audit log cannot be changed.';
END//"
    done <<< "$trig"
    recreate+=$'\n'"DELIMITER ;"
    root_sql <<SQL || die "erasure failed (rolled back; nothing changed)"
START TRANSACTION;
SET @u := $uid, @e := '$e';
UPDATE \`$DB\`.users SET full_name = 'Anonymised user', email = $anon, phone = NULL, institution = NULL, department = NULL,
  position = NULL, country = NULL, orcid = NULL, bio = NULL, photo_path = NULL, status = 'deactivated', anonymized_at = NOW(3)
  WHERE id = @u;
UPDATE \`$DB\`.auth_sessions SET revoked_at = NOW(3) WHERE user_id = @u AND revoked_at IS NULL;
UPDATE \`$DB\`.submission_authors SET full_name = 'Anonymised author', email = $anon, affiliation = NULL, department = NULL,
  country = NULL, orcid = NULL WHERE user_id = @u OR LOWER(email) = @e;
UPDATE \`$DB\`.conference_invitations SET email = $anon WHERE user_id = @u OR LOWER(email) = @e;
UPDATE \`$DB\`.email_logs SET recipient_email = $anon, subject = '(erased)', template_data = JSON_OBJECT()
  WHERE user_id = @u OR LOWER(recipient_email) = @e;
UPDATE \`$DB\`.bulk_email_recipients SET recipient_email = $anon, recipient_name = NULL WHERE user_id = @u OR LOWER(recipient_email) = @e;
UPDATE \`$DB\`.conference_feedback SET name = NULL, email = NULL WHERE user_id = @u OR LOWER(email) = @e;
UPDATE \`$DB\`.suggestions SET name = NULL, email = NULL WHERE user_id = @u OR LOWER(email) = @e;
UPDATE \`$DB\`.committee_members SET display_name = 'Anonymised member', affiliation = NULL WHERE user_id = @u;
UPDATE \`$DB\`.conference_speakers SET full_name = 'Anonymised speaker', designation = NULL, affiliation = NULL, bio = NULL,
  research_topics = NULL, photo_path = NULL WHERE user_id = @u;
UPDATE \`$DB\`.certificates SET recipient_name = 'Anonymised recipient' WHERE recipient_user_id = @u;
COMMIT;
SQL
    echo "==> audit log: suspend triggers, redact, restore"
    rc=0
    printf '%s' "$suspend" | root_sql || rc=1
    if [ $rc = 0 ]; then
      root_sql <<SQL || rc=1
SET @u := $uid, @e := '$e';
UPDATE \`$DB\`.audit_logs SET old_values = IF(old_values IS NULL, NULL, JSON_OBJECT('redacted', TRUE)),
  new_values = IF(new_values IS NULL, NULL, JSON_OBJECT('redacted', TRUE)), ip_address = NULL, user_agent = NULL
  WHERE actor_user_id = @u OR entity_id = @u OR JSON_SEARCH(old_values, 'one', @e) IS NOT NULL OR JSON_SEARCH(new_values, 'one', @e) IS NOT NULL;
SQL
    fi
    # Always put the triggers back (a missing one is dropped again only if present: re-create the absent ones).
    for n in $(printf '%s\n' "$trig" | cut -d'|' -f1); do
      [ -n "$(q "SELECT 1 FROM information_schema.triggers WHERE trigger_schema='$DB' AND trigger_name='$n'")" ] && q "DROP TRIGGER \`$DB\`.\`$n\`" >/dev/null
    done
    printf '%s\n' "$recreate" | root_sql || echo "PROBLEM: re-creating the audit-log triggers failed"
    now="$(q "SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = '$DB'")"
    back="$(q "SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = '$DB' AND event_object_table = 'audit_logs'")"
    [ "$now" = "$total" ] && [ "$back" = 2 ] || die "TRIGGERS NOT RESTORED ($now of $total). Restore them from database-schema/current_schema.sql now."
    [ $rc = 0 ] || die "redacting the audit log failed (triggers restored; the account itself is anonymised)"
    [ -n "$u" ] && q "INSERT INTO \`$DB\`.audit_logs (actor_user_id, action, entity_type, entity_id) VALUES (NULL, 'user.erase', 'users', '$u')" >/dev/null
    echo "    triggers: $now of $total restored; audit entry 'user.erase' added (no personal values)"
    [ -n "$u" ] && echo "    account row anonymised: $(q "SELECT IF(anonymized_at IS NOT NULL AND email LIKE '%@anonymized.invalid', 'yes', 'NO') FROM \`$DB\`.users WHERE id = '$u'")"
    echo "    rows still holding the address: $(q "SELECT (SELECT COUNT(*) FROM \`$DB\`.users WHERE LOWER(email) = '$e') + (SELECT COUNT(*) FROM \`$DB\`.submission_authors WHERE LOWER(email) = '$e') + (SELECT COUNT(*) FROM \`$DB\`.email_logs WHERE LOWER(recipient_email) = '$e') + (SELECT COUNT(*) FROM \`$DB\`.conference_invitations WHERE LOWER(email) = '$e') + (SELECT COUNT(*) FROM \`$DB\`.audit_logs WHERE JSON_SEARCH(old_values, 'one', '$e') IS NOT NULL OR JSON_SEARCH(new_values, 'one', '$e') IS NOT NULL)")"
    echo "    Files are not removed here: delete the person's photo / speaker photo from file storage by hand (paths in the report)." ;;

  logs) "${DC[@]}" logs --tail 200 --timestamps ${2:-} ;;
  *) sed -n '2,/^set -euo/p' "$0" | sed '$d'; exit 2 ;;
esac
