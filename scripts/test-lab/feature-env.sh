#!/usr/bin/env bash
# Lab environment for the conference-feature tests (127.0.0.1:3399 only; never port 3306 or Docker MySQL).
#   feature-env.sh db     rebuild conference_cms_php_feat = lab seed + feature-fixture.sql + the 2026-12-15 migrations,
#                         with an application account restricted like the live one (+ the prepared feature grants)
#   feature-env.sh api    copy the code into the lab (lab.sh sync) and start the PHP API on 127.0.0.1:4310
#   feature-env.sh stop   stop the API
# Needs `bash scripts/test-lab/lab.sh up` first. Email stays in console mode.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
LAB="${CMS_TEST_LAB:-$(cygpath -u "$LOCALAPPDATA")/ConferenceCMS/test-lab}"
MYSQL_BIN="${MYSQL_BIN:-/c/Program Files/MySQL/MySQL Server 8.0/bin}"
DB=${FEATURE_DB:-conference_cms_php_feat}; APP=cms_php_feat; PORT=${FEATURE_PORT:-4310}; WORKERS=${FEATURE_WORKERS:-1}
PW="$(cat "$LAB/db-password.txt")"
root_sql(){ "$MYSQL_BIN/mysql.exe" --no-defaults -uroot --skip-password -h127.0.0.1 -P3399 --default-character-set=utf8mb4 "$@" 2>&1 | grep -v "Using a password" || true; }
stop_port(){ local id; for id in $(netstat -ano | awk -v p=":$1\$" '$2 ~ p && /LISTENING/{print $5}' | sort -u); do taskkill //F //T //PID "$id" >/dev/null 2>&1; done; }

db(){
  root_sql -e "DROP DATABASE IF EXISTS $DB; CREATE DATABASE $DB CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
    CREATE USER IF NOT EXISTS '$APP'@'localhost' IDENTIFIED BY '$PW'; ALTER USER '$APP'@'localhost' IDENTIFIED BY '$PW';
    GRANT ALL PRIVILEGES ON $DB.* TO 'cms_php_verify'@'localhost';"
  root_sql "$DB" < "$LAB/verify.sql"
  root_sql "$DB" < "$ROOT/scripts/test-lab/feature-fixture.sql"
  for c in attendance certificates live_qa_polls feature_indexes; do root_sql "$DB" < "$ROOT/database-schema/changes/2026-12-15_$c.sql" >/dev/null; done
  grants
}

# The application account gets the live account's shape of rights on $DB (and nothing elsewhere).
grants(){
  root_sql -e "CREATE USER IF NOT EXISTS '$APP'@'localhost' IDENTIFIED BY '$PW'; ALTER USER '$APP'@'localhost' IDENTIFIED BY '$PW';"
  # Exactly the live application account after `db-hardening.ps1 feature-grants` (2026-12-16): SELECT + INSERT on the
  # database; UPDATE on every pre-existing table but audit_logs plus only the feature tables feature-grants lists;
  # DELETE only on the delete-narrow keep-list (which includes the three poll tables). Insert-only history tables
  # (ticket events, corrections) and session_poll_votes / session_poll_options get no UPDATE, as on live.
  local new_tables=" attendance_ticket_events attendance_corrections session_live_settings session_polls session_poll_options session_poll_ballots session_poll_votes "
  local feature_update="session_live_settings session_polls session_poll_ballots"
  local keep="agenda_items announcements auth_sessions auth_tokens bulk_emails committee_members committees conference_materials
    conference_sessions conference_speakers conference_supporters email_templates feedback_questions platform_user_roles
    registration_fees reviewer_tracks schedule_slots session_chairs session_question_votes submission_authors suggestions
    session_polls session_poll_options session_poll_votes"
  { echo "REVOKE ALL PRIVILEGES, GRANT OPTION FROM '$APP'@'localhost';"
    echo "GRANT SELECT, INSERT ON \`$DB\`.* TO '$APP'@'localhost';"
    for t in $(root_sql -N -e "SELECT table_name FROM information_schema.tables WHERE table_schema='$DB' AND table_type='BASE TABLE' AND table_name<>'audit_logs'" | tr -d '\r'); do
      case "$new_tables" in *" $t "*) continue;; esac
      echo "GRANT UPDATE ON \`$DB\`.\`$t\` TO '$APP'@'localhost';"; done
    for t in $feature_update; do echo "GRANT UPDATE ON \`$DB\`.\`$t\` TO '$APP'@'localhost';"; done
    for t in $keep; do echo "GRANT DELETE ON \`$DB\`.\`$t\` TO '$APP'@'localhost';"; done; } > "$LAB/feature-grants.sql"
  root_sql < "$LAB/feature-grants.sql"
  root_sql -N -e "SELECT CONCAT('app account: UPDATE on ',SUM(FIND_IN_SET('Update',Table_priv)>0),' tables, DELETE on ',SUM(FIND_IN_SET('Delete',Table_priv)>0)) FROM mysql.tables_priv WHERE Db='$DB' AND User='$APP'"
  echo "database $DB ready"
}

api(){
  bash "$ROOT/scripts/test-lab/lab.sh" sync >/dev/null
  local w; for ((w=0; w<WORKERS; w++)); do stop_port $((PORT+w)); done
  local code="$LAB/cms/backend-php"; mkdir -p "$LAB/storage-feat" "$LAB/logs"
  export DB_NAME=$DB DB_DATABASE=$DB DB_USER=$APP DB_USERNAME=$APP DB_PASSWORD="$PW" DB_HOST=127.0.0.1 DB_PORT=3399 DB_SSL=false
  export NODE_ENV=${FEATURE_NODE_ENV:-development} APP_ENV=testing CMS_TEST_SERVER=1 STORAGE_DRIVER=local STORAGE_DIR="$(cygpath -m "$LAB/storage-feat")" RATE_LIMIT_STORE=file TRUST_PROXY=
  export EMAIL_MODE=console EMAIL_WORKER_ENABLED=false EMAIL_ALLOWED_RECIPIENTS= BREVO_API_KEY= SMTP_HOST= SMTP_USER= SMTP_PASS= MAIL_FROM=
  export SESSION_SECRET=test-lab-session-secret-0123456789abcdef0123456789 CRON_SECRET= BREVO_WEBHOOK_SECRET=
  export EMAIL_VERIFICATION_ENFORCED_FROM=2030-01-01T00:00:00Z CLIENT_ORIGIN=http://localhost:5274 CLIENT_ORIGINS= APP_URL=http://localhost:5274
  # Own temp folder: the file rate-limit store (cms-rate-limit.json) starts empty and is not shared.
  rm -rf "$LAB/tmp-feat"; mkdir -p "$LAB/tmp-feat"; export TMP="$(cygpath -w "$LAB/tmp-feat")" TEMP="$(cygpath -w "$LAB/tmp-feat")"
  # FEATURE_WORKERS processes on consecutive ports (a stand-in for a PHP-FPM pool; the load test spreads requests).
  for ((w=0; w<WORKERS; w++)); do
    (cd "$code" && nohup php -d zend_extension=opcache -d opcache.enable_cli=1 -d memory_limit=256M -S 127.0.0.1:$((PORT+w)) -t public public/index.php > "$LAB/logs/api-feat-$w.log" 2>&1 &)
  done
  local i; for i in $(seq 30); do [ "$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:$((PORT+WORKERS-1))/api/conferences/feat-conf)" = 200 ] && { echo "API on 127.0.0.1:$PORT..$((PORT+WORKERS-1)) ($DB)"; return 0; }; sleep 1; done
  echo "API did not start"; tail -20 "$LAB/logs/api-feat-0.log"; return 1
}

case "${1:-}" in db) db;; grants) grants;; api) api;; stop) for ((w=0; w<${FEATURE_WORKERS:-4}; w++)); do stop_port $((PORT+w)); done;; *) sed -n '2,7p' "$0";; esac
