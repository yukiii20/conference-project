#!/usr/bin/env bash
# Idempotency and concurrency regression run (IDEMPOTENCY_AND_CONCURRENCY_AUDIT.md), Git Bash on Windows.
#   bash scripts/test-lab/idempotency-audit.sh
# Uses only the throwaway lab MySQL (127.0.0.1:3399): a fresh database conference_cms_php_idem is made from the lab's
# verify.sql and dropped again at the end. Two php -S servers (ports 4311/4312) stand in for two replicas; a local SMTP
# catcher (port 1029) receives the email-worker probes. Never touches the working database, Docker, UAT or Brevo.
# Light enough for ~1 GB free RAM: one mysqld (96 MB buffer pool), two php -S, at most 8 short PHP processes at once.
set -u
HERE="$(cd "$(dirname "$0")" && pwd)"
source "$HERE/lab.sh" source
IDEM_DB=conference_cms_php_idem; PA=4311; PB=4312; SINK=1029
STAMP=$(date +%Y%m%d-%H%M%S); MAIL="$LAB/mail/idem-$STAMP"; STORE="$LAB/storage-idem"; LOG="$LAB/logs/idem-$STAMP"
started_db=0; alive || started_db=1
start_db || exit 1
[ -s "$LAB/verify.sql" ] || { echo "Run lab.sh up first (no verify.sql)."; exit 1; }
sync_code
mkdir -p "$MAIL" "$STORE" "$LOG"
# IDEM_BASELINE=<git rev>: run the same checks against the code before the fixes (lab copy only), to show the defects.
if [ -n "${IDEM_BASELINE:-}" ]; then
  for f in app/Modules/Registration/RegistrationPaymentService.php app/Modules/Registration/RegistrationPaymentRoutes.php \
           app/Modules/Submissions/SubmissionService.php app/Modules/Auth/AuthService.php; do
    git -C "$ROOT" show "$IDEM_BASELINE:backend-php/$f" > "$CODE/backend-php/$f" || exit 1
  done
  echo "Baseline run: the four changed files are from $IDEM_BASELINE."
fi

cleanup(){
  for p in $PA $PB $SINK; do stop_port $p; done
  root_sql -e "DROP DATABASE IF EXISTS $IDEM_DB; REVOKE ALL PRIVILEGES ON \`$IDEM_DB\`.* FROM 'cms_php_verify'@'localhost';" 2>/dev/null
  [ "${KEEP_LAB_DB:-}" = 1 ] || [ $started_db = 0 ] || "$MYSQL_BIN/mysqladmin.exe" --no-defaults -uroot --skip-password -h127.0.0.1 -P$DBPORT shutdown 2>/dev/null
}
trap cleanup EXIT

root_sql -e "DROP DATABASE IF EXISTS $IDEM_DB; CREATE DATABASE $IDEM_DB CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
  GRANT ALL PRIVILEGES ON \`$IDEM_DB\`.* TO 'cms_php_verify'@'localhost';" || exit 1
root_sql $IDEM_DB < "$LAB/verify.sql" || exit 1
# verify.sql has the base schema with the 12-07/12-08 indexes; bring it to the current schema with the remaining
# reviewed changes, in MANIFEST order (the same files and order the operational database received).
for c in 2026-12-16_schema_changes 2026-12-15_attendance 2026-12-15_certificates 2026-12-15_live_qa_polls 2026-12-15_feature_indexes; do
  root_sql $IDEM_DB < "$ROOT/database-schema/changes/$c.sql" > "$LOG/schema-$c.log" 2>&1 || { echo "schema change $c failed:"; tail -3 "$LOG/schema-$c.log"; exit 1; }
done

use verify
export DB_NAME=$IDEM_DB DB_DATABASE=$IDEM_DB STORAGE_DIR="$(cygpath -m "$STORE")"
for p in $PA $PB $SINK; do stop_port $p; done
(cd "$CODE/backend-php" && php scripts/dev/smtp-sink.php --port=$SINK --dir="$(cygpath -m "$MAIL")" > "$LOG/sink.log" 2>&1 &)
for p in $PA $PB; do
  (cd "$CODE/backend-php" && php -d memory_limit=256M -S 127.0.0.1:$p -t public public/index.php > "$LOG/api-$p.log" 2>&1 &)
done
for p in $PA $PB; do wait_http "http://127.0.0.1:$p/api/health" || exit 1; done

# The harness itself (and the processes it starts) send email to the catcher; the servers stay on console mode.
IDEM_CODE="$(cygpath -m "$CODE/backend-php")" IDEM_PORT_A=$PA IDEM_PORT_B=$PB IDEM_MAIL_DIR="$(cygpath -m "$MAIL")" \
  EMAIL_MODE=smtp SMTP_HOST=127.0.0.1 SMTP_PORT=$SINK SMTP_SECURE=false SMTP_REQUIRE_TLS=false MAIL_FROM='Conference CMS <cms@example.com>' \
  EMAIL_ALLOWED_RECIPIENTS=@example.com EMAIL_WORKER_ENABLED=true EMAIL_WORKER_NOT_BEFORE=2020-01-01T00:00:00Z \
  php -d memory_limit=256M "$HERE/idempotency-audit.php" run < /dev/null 2>&1 | tee "$LOG/results.txt"
exit "${PIPESTATUS[0]}"
