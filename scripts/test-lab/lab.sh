#!/usr/bin/env bash
# Isolated, resumable test lab (Git Bash on Windows). See scripts/test-lab/README.md.
#
#   lab.sh up                 start the throwaway MySQL (created and seeded on first use)
#   lab.sh sync               copy the current code into the lab
#   lab.sh build              build the frontend for the browser tests
#   lab.sh e2e [spec ...]     browser tests, one spec file at a time, skipping files that already passed
#   lab.sh contract [NN ...]  Node/PHP comparison, one scenario at a time, skipping ones that already passed
#   lab.sh e2e-docker [N]     the next N spec files (default all) against the scalable Docker environment
#   lab.sh load [N ...]       response times with a large data set, then with N requests at once
#   lab.sh production-sql     an empty production database for deploy/vps
#   lab.sh status | reset-progress | down
#
# Everything runs against 127.0.0.1:3399, a MySQL server of its own with its own data folder. It never
# reads backend-php/.env and never connects to the working database (port 3306).
set -u
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
export LAB="${CMS_TEST_LAB:-$(cygpath -u "$LOCALAPPDATA")/ConferenceCMS/test-lab}"
MYSQL_BIN="${MYSQL_BIN:-/c/Program Files/MySQL/MySQL Server 8.0/bin}"
CODE="$LAB/cms"; DBPORT=3399
PHPINI=(-d zend_extension=opcache -d opcache.enable_cli=1 -d upload_max_filesize=101M -d post_max_size=105M -d memory_limit=512M)
mkdir -p "$LAB/logs"
[ -s "$LAB/db-password.txt" ] || head -c 18 /dev/urandom | base64 | tr "+/=" "xxx" > "$LAB/db-password.txt"
root_sql(){ "$MYSQL_BIN/mysql.exe" --no-defaults -uroot --skip-password -h127.0.0.1 -P$DBPORT "$@"; }
alive(){ "$MYSQL_BIN/mysqladmin.exe" --no-defaults -uroot --skip-password -h127.0.0.1 -P$DBPORT ping >/dev/null 2>&1; }
stop_port(){ local id; for id in $(netstat -ano | awk -v p=":$1\$" '$2 ~ p && /LISTENING/{print $5}' | sort -u); do taskkill //F //T //PID "$id" >/dev/null 2>&1; done; }
wait_http(){ local i; for i in $(seq 40); do [ "$(curl -s -o /dev/null -w '%{http_code}' "$1")" = 200 ] && return 0; sleep 1; done; echo "no answer from $1"; return 1; }

# Settings for one lab database. Every value the app could otherwise take from a real .env is set here.
use(){
  export DB_NAME="conference_cms_php_$1" DB_USER="cms_php_$1" DB_PASSWORD="$(cat "$LAB/db-password.txt")"
  export DB_DATABASE=$DB_NAME DB_USERNAME=$DB_USER DB_HOST=127.0.0.1 DB_PORT=$DBPORT DB_SSL=false
  export NODE_ENV=test APP_ENV=testing CMS_TEST_SERVER=1 STORAGE_DRIVER=local RATE_LIMIT_STORE=file TRUST_PROXY=
  export EMAIL_MODE=console EMAIL_WORKER_ENABLED=false EMAIL_WORKER_NOT_BEFORE= EMAIL_ALLOWED_RECIPIENTS= BREVO_API_KEY= SMTP_HOST= SMTP_USER= SMTP_PASS= MAIL_FROM=
  export SESSION_SECRET=test-lab-session-secret-0123456789abcdef0123456789 CRON_SECRET= BREVO_WEBHOOK_SECRET=
  export EMAIL_VERIFICATION_ENFORCED_FROM=2030-01-01T00:00:00Z CLIENT_ORIGIN=http://localhost:5273 CLIENT_ORIGINS= APP_URL=http://localhost:5273
  # Not the machine-wide qpdf: the copy the local stack uses.
  local q; q=$(ls -d "$ROOT"/backend-php/storage/framework/testing/qpdf-*/qpdf-*/bin 2>/dev/null | head -1); [ -n "$q" ] && export PATH="$q:$PATH"
}

start_db(){
  alive && return 0
  nohup "$MYSQL_BIN/mysqld.exe" --no-defaults --datadir="$(cygpath -m "$LAB/mysql")" --port=$DBPORT --bind-address=127.0.0.1 --mysqlx=OFF \
    --innodb-buffer-pool-size=96M --performance-schema=OFF --table-open-cache=400 --skip-log-bin --console "$@" > "$LAB/logs/mysqld.log" 2>&1 &
  disown; local i; for i in $(seq 60); do alive && return 0; sleep 1; done; echo "MySQL did not start:"; tail -5 "$LAB/logs/mysqld.log"; return 1
}

sync_code(){
  mkdir -p "$CODE/server"
  local s; s="$(cygpath -w "$ROOT")"; local d; d="$(cygpath -w "$CODE")"
  MSYS_NO_PATHCONV=1 robocopy "$s\\backend-php" "$d\\backend-php" /MIR /R:1 /W:1 /XJ /XD "$s\backend-php\storage-local" "$s\backend-php\storage-files" "$s\backend-php\storage-node-contract" "$s\backend-php\storage" "$d\backend-php\storage" "$d\backend-php\storage-files" "$d\backend-php\storage-node-contract" /XF '.env*' '*.log' /NFL /NDL /NJH /NJS /NP >/dev/null
  MSYS_NO_PATHCONV=1 robocopy "$s\\server" "$d\\server" /MIR /R:1 /W:1 /XD "$s\server\node_modules" "$d\server\node_modules" "$s\server\dist" "$s\server\storage" "$s\server\storage-test" "$s\server\storage-test-e2e" "$s\server\storage-files" /XF '.env*' /NFL /NDL /NJH /NJS /NP >/dev/null
  # The owner's local schema package if present, otherwise the copy committed in database-schema/.
  cp "$ROOT/package.json" "$CODE/"
  if [ -f "$ROOT/current_schema.sql" ]; then cp "$ROOT/current_schema.sql" "$CODE/"; else cp "$ROOT/database-schema/current_schema.sql" "$CODE/"; fi
  rm -rf "$CODE/reference-export"
  if [ -d "$ROOT/reference-export" ]; then cp -r "$ROOT/reference-export" "$CODE/"; else cp -r "$ROOT/database-schema/reference" "$CODE/reference-export"; fi
  [ -e "$CODE/server/node_modules" ] || MSYS_NO_PATHCONV=1 cmd /c mklink /J "$d\\server\\node_modules" "$s\\server\\node_modules" >/dev/null
  [ -e "$CODE/node_modules" ] || MSYS_NO_PATHCONV=1 cmd /c mklink /J "$d\\node_modules" "$s\\node_modules" >/dev/null
  mkdir -p "$CODE/backend-php/storage-files" "$CODE/backend-php/storage-node-contract" "$CODE"/backend-php/storage/{logs,framework/{cache,sessions,views}} "$CODE/backend-php/bootstrap/cache"
  use test  # the Node comparison server insists on reading its target from this file
  { for k in NODE_ENV DB_HOST DB_PORT DB_NAME DB_USER DB_DATABASE DB_USERNAME DB_PASSWORD DB_SSL CLIENT_ORIGIN APP_URL SESSION_SECRET EMAIL_MODE STORAGE_DRIVER RATE_LIMIT_STORE; do echo "$k=${!k}"; done; echo STORAGE_DIR=storage-files; } > "$CODE/backend-php/.env"
}

# Fresh schema + reference rows + the browser-test seed, saved as a dump that tests restore from.
# The account is recreated with its own database only: other lab scripts (feature-env, feature-backup, rollback
# tests) add grants on their throwaway databases, and import-reference-data.php refuses an account that has any.
seed_db(){ # verify|test
  use "$1"; (cd "$CODE/backend-php" && php scripts/verify-db/prepare-schema.php --definer="$DB_USER" --out=lab-schema.sql) || return 1
  root_sql -e "DROP DATABASE IF EXISTS $DB_NAME; CREATE DATABASE $DB_NAME CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
    DROP USER IF EXISTS '$DB_USER'@'localhost';
    CREATE USER IF NOT EXISTS '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASSWORD'; ALTER USER '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASSWORD'; GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost';" || return 1
  root_sql --default-character-set=utf8mb4 "$DB_NAME" < "$CODE/backend-php/storage/lab-schema.sql" || return 1
  (cd "$CODE/backend-php" && php scripts/import-reference-data.php) || return 1
  sed "s/conference_cms_test/$DB_NAME/g" "$CODE/server/tests/e2eSeed.ts" > "$CODE/server/tests/e2eSeed.lab.ts"
  (cd "$CODE/server" && npx tsx tests/e2eSeed.lab.ts) || return 1
  "$MYSQL_BIN/mysqldump.exe" --no-defaults -uroot --skip-password -h127.0.0.1 -P$DBPORT --triggers --routines --hex-blob --set-gtid-purged=OFF "$DB_NAME" > "$LAB/$1.sql"
}
restore_db(){ root_sql "conference_cms_php_$1" < "$LAB/$1.sql" || return 1
  # Optional: reviewed schema changes to apply after each restore, e.g. LAB_SCHEMA_CHANGES="2026-12-15_attendance 2026-12-15_certificates 2026-12-15_live_qa_polls"
  [ -n "${LAB_SCHEMA_CHANGES:-}" ] && { root_sql "conference_cms_php_$1" < "$ROOT/scripts/test-lab/feature-drop-new.sql" || return 1; }
  local c; for c in ${LAB_SCHEMA_CHANGES:-}; do root_sql "conference_cms_php_$1" < "$ROOT/database-schema/changes/$c.sql" >/dev/null || return 1; done; }

up(){
  if [ ! -d "$LAB/mysql/mysql" ]; then
    echo "creating the throwaway MySQL in $LAB/mysql"; mkdir -p "$LAB/mysql"
    "$MYSQL_BIN/mysqld.exe" --no-defaults --initialize-insecure --datadir="$(cygpath -m "$LAB/mysql")" || return 1
  fi
  start_db || return 1
  [ -f "$CODE/backend-php/artisan" ] || sync_code
  for d in verify test; do [ -s "$LAB/$d.sql" ] || seed_db $d || return 1; done
  echo "lab database ready on 127.0.0.1:$DBPORT"
}

build(){ (cd "$ROOT" && npx vite build --outDir "$(cygpath -m "$LAB/dist")" --emptyOutDir --logLevel warn); }

# Browser tests: API on 4300 (email goes to a local catcher), built frontend on 5273.
e2e(){
  up || return 1; [ -d "$LAB/dist" ] || build; use verify
  export EMAIL_MODE=smtp SMTP_HOST=127.0.0.1 SMTP_PORT=1027 SMTP_SECURE=false SMTP_REQUIRE_TLS=false MAIL_FROM='Conference CMS <cms@example.com>' EMAIL_ALLOWED_RECIPIENTS=@example.com,@test.local
  export STORAGE_DIR="$(cygpath -m "$LAB/storage-e2e")"; mkdir -p "$STORAGE_DIR" "$LAB/mail"
  # One progress file per browser (E2E_BROWSERS=firefox / webkit; default chromium keeps the original file name).
  local tag=""; [ -n "${E2E_BROWSERS:-}" ] && [ "${E2E_BROWSERS}" != chromium ] && tag="-${E2E_BROWSERS//,/-}"
  local passed="$LAB/e2e-passed$tag.txt" results="$LAB/e2e-results$tag.txt"; touch "$passed"
  local spec name specs=("$@"); [ ${#specs[@]} = 0 ] && specs=($(cd "$ROOT/e2e" && ls *.spec.ts))
  for spec in "${specs[@]}"; do
    name="${spec%.spec.ts}"; grep -qx "$name" "$passed" && continue
    for p in 4300 5273 1027; do stop_port $p; done
    # A failed restore or schema change must stop the run: tests on a half-built database prove nothing.
    restore_db verify || { echo "FAIL ${E2E_BROWSERS:-chromium} $name: database restore or LAB_SCHEMA_CHANGES failed" | tee -a "$results"; return 1; }
    rm -rf "$LAB/mail/$name"
    (cd "$CODE/backend-php" && php scripts/dev/smtp-sink.php --port=1027 --dir="$(cygpath -m "$LAB/mail/$name")" > "$LAB/logs/sink.log" 2>&1 &)
    # Per-spec server logs, each ending with the server's exit status (2026-12-21: two runs lost these servers
    # mid-spec with no error in the shared, overwritten logs; this keeps the evidence if it happens again).
    local srv="$LAB/logs/servers$tag"; mkdir -p "$srv"
    (cd "$CODE/backend-php" && { php "${PHPINI[@]}" -S 127.0.0.1:4300 -t public public/index.php; echo "[$(date +%T)] api exited with status $?"; } > "$srv/$name-api.log" 2>&1 &)
    # CI=true: Vite stops its server when its standard input ends (process.stdin "end" -> shutdown, skipped only when
    # CI=true). Started in the background, the preview inherits this shell's input; when that closed, the server
    # exited with status 0 in the middle of a spec (FV-10: Chromium notifications, Firefox feedback, WebKit responsive
    # 2026-12-21, per-spec logs). Redirecting from /dev/null would end the input at once, so the listener is turned off.
    (cd "$ROOT" && { CI=true VITE_API_PROXY_TARGET=http://127.0.0.1:4300 npx vite preview --outDir "$(cygpath -m "$LAB/dist")" --port 5273 --strictPort --host localhost; echo "[$(date +%T)] preview exited with status $?"; } > "$srv/$name-preview.log" 2>&1 &)
    wait_http http://localhost:5273/api/conferences/e2e-conf || return 1
    (cd "$ROOT" && npx playwright test --workers=1 --reporter=list --output "$(cygpath -m "$LAB/pw$tag/$name")" "\b$name\.spec\.ts") > "$LAB/logs/e2e$tag-$name.log" 2>&1
    local rc=$?
    # Send whatever the tests queued to the catcher, so the messages themselves can be checked.
    (cd "$CODE/backend-php" && for i in 1 2 3 4 5 6 7 8; do EMAIL_WORKER_ENABLED=true EMAIL_WORKER_NOT_BEFORE=2020-01-01T00:00:00Z php artisan emails:work --once; done) > "$LAB/logs/worker-$name.log" 2>&1
    root_sql -N "$DB_NAME" -e "SELECT template_key,status,COUNT(*) FROM email_logs GROUP BY 1,2" > "$LAB/mail/$name.summary.txt"
    local s; s=$(grep -E '^ +[0-9]+ (passed|failed|flaky|did not run|skipped)' "$LAB/logs/e2e$tag-$name.log" | tr -s ' \n' ' ')
    [ $rc = 0 ] && echo "$name" >> "$passed"
    echo "$([ $rc = 0 ] && echo PASS || echo FAIL) ${E2E_BROWSERS:-chromium} $name:$s emails:$(ls "$LAB/mail/$name" 2>/dev/null | wc -l)" | tee -a "$results"
  done
  for p in 4300 5273 1027; do stop_port $p; done
}

contract(){
  up || return 1; use test; export BREVO_WEBHOOK_SECRET=migration-contract-synthetic-secret-2026 MIGRATION_TEST_WEBHOOK_SECRET=migration-contract-synthetic-secret-2026 MIGRATION_CONTRACT_PORT=4100 BREVO_WEBHOOK_ALLOW_QUERY_TOKEN=true
  for p in 4100 4200 4201; do stop_port $p; done; restore_db test
  for p in 4200 4201; do (cd "$CODE/backend-php" && php "${PHPINI[@]}" -S 127.0.0.1:$p -t public public/index.php > "$LAB/logs/php$p.log" 2>&1 &); done
  (cd "$CODE/server" && npx tsx ../backend-php/scripts/start-node-contract.ts > "$LAB/logs/node.log" 2>&1 &)
  wait_http http://127.0.0.1:4100/api/conferences/e2e-conf && wait_http http://127.0.0.1:4200/api/conferences/e2e-conf &&
    LAB_WIN="$(cygpath -m "$LAB")" MYSQL_EXE="$(cygpath -m "$MYSQL_BIN/mysql.exe")" node "$(cygpath -m "$ROOT/scripts/test-lab/contract.mjs")" "$@"
  for p in 4100 4200 4201; do stop_port $p; done
}

# Several PHP processes behind a second, loopback-only Apache: the closest thing to PHP-FPM on Windows.
load(){
  up || return 1; use verify; export STORAGE_DIR="$(cygpath -m "$LAB/storage-e2e")" PHP_FCGI_CHILDREN=${WORKERS:-6} PHP_FCGI_MAX_REQUESTS=0
  for p in 4400 9010; do stop_port $p; done
  restore_db verify; root_sql conference_cms_php_verify < "$ROOT/scripts/test-lab/load-seed.sql" >/dev/null || return 1
  root_sql -e "SET GLOBAL slow_query_log=ON, long_query_time=0.05, slow_query_log_file='slow.log'"; : > "$LAB/mysql/slow.log"
  local pub; pub="$(cygpath -m "$CODE/backend-php/public")"
  cat > "$LAB/httpd.conf" <<CONF
ServerRoot "C:/xampp/apache"
Listen 127.0.0.1:4400
ServerName 127.0.0.1:4400
PidFile "$(cygpath -m "$LAB/httpd.pid")"
ErrorLog "$(cygpath -m "$LAB/logs/httpd.log")"
$(for m in authz_core dir proxy proxy_fcgi setenvif; do echo "LoadModule ${m}_module modules/mod_$m.so"; done)
DocumentRoot "$pub"
<Directory "$pub">
  AllowOverride None
  Require all granted
  FallbackResource /index.php
</Directory>
ProxyFCGIBackendType GENERIC
ProxyFCGISetEnvIf "true" SCRIPT_FILENAME "$pub/index.php"
<FilesMatch "\.php$">
  SetHandler "proxy:fcgi://127.0.0.1:9010/"
</FilesMatch>
CONF
  (cd "$CODE/backend-php" && php-cgi "${PHPINI[@]}" -d opcache.validate_timestamps=0 -b 127.0.0.1:9010 > "$LAB/logs/cgi.log" 2>&1 &)
  (/c/xampp/apache/bin/httpd.exe -f "$(cygpath -m "$LAB/httpd.conf")" > "$LAB/logs/httpd.out" 2>&1 &)
  wait_http http://127.0.0.1:4400/api/conferences/e2e-conf && node "$(cygpath -m "$ROOT/scripts/test-lab/load.mjs")" "${@:-1}" | tee "$LAB/load-results.txt"
  root_sql -e "SET GLOBAL slow_query_log=OFF"
  for p in 4400 9010; do stop_port $p; done
}

# The same browser tests against the scalable Docker environment (2 copies, production frontend, shared files).
e2e_docker(){
  export PATH="/c/Program Files/Docker/Docker/resources/bin:$PATH" CMS_PORT=5273 CMS_MODE=test CMS_TEST_SERVER=1
  local h; h="$(cygpath -m "$LOCALAPPDATA")/ConferenceCMS/scalable"; local dc=(docker compose -p cms-scalable --env-file "$h/scalable.env" -f "$(cygpath -m "$ROOT")/deploy/scalable/compose.yaml")
  # LAB_COMPOSE_EXTRA: an extra compose file for the test copy, e.g. one that runs a candidate image (never live.yaml).
  if [ -n "${LAB_COMPOSE_EXTRA:-}" ]; then
    case "$LAB_COMPOSE_EXTRA" in *live.yaml) echo "Refusing: LAB_COMPOSE_EXTRA must not be the live copy's file."; return 1;; esac
    dc+=(-f "$(cygpath -m "$LAB_COMPOSE_EXTRA")")
  fi
  # LAB_PW_ARGS: extra Playwright arguments, e.g. "--config playwright.crossbrowser.config.ts --project firefox";
  # LAB_RUN_TAG: keeps that run's passed list, results and logs apart (e.g. "firefox").
  local tag="${LAB_RUN_TAG:+-$LAB_RUN_TAG}"; local passed="$LAB/e2e-docker${tag}-passed.txt" results="$LAB/e2e-docker${tag}-results.txt"
  for p in 4300 5273; do stop_port $p; done
  "${dc[@]}" up -d --no-build >/dev/null 2>&1; touch "$passed"
  sed 's/DEFINER=`[^`]*`@`[^`]*`/DEFINER=`cms_scale_owner`@`localhost`/' "$LAB/verify.sql" > "$LAB/docker-seed.sql"
  # verify.sql predates the reviewed changes and recreates every table it holds, so the seed would silently put the test
  # copy back on the old structure: re-apply LAB_SCHEMA_CHANGES after it, as restore_db does. The test copy keeps its
  # schema_changes table (the runner's records), so its tracking change is skipped and that table is not dropped.
  local c; if [ -n "${LAB_SCHEMA_CHANGES:-}" ]; then
    grep -v -E '^ *schema_changes;$' "$ROOT/scripts/test-lab/feature-drop-new.sql" | sed 's/attendance_ticket_events,$/attendance_ticket_events;/' >> "$LAB/docker-seed.sql"
    for c in $LAB_SCHEMA_CHANGES; do [ "$c" = 2026-12-16_schema_changes ] || cat "$ROOT/database-schema/changes/$c.sql" >> "$LAB/docker-seed.sql"; done
  fi
  local spec name left=${1:-99}; for spec in "$ROOT"/e2e/*.spec.ts; do
    name="$(basename "$spec" .spec.ts)"; grep -qx "$name" "$passed" && continue
    [ "$left" -gt 0 ] || break; left=$((left - 1))
    "${dc[@]}" exec -T mysql sh -c 'MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysql -uroot conference_cms_scale' < "$LAB/docker-seed.sql" >/dev/null
    wait_http http://localhost:5273/api/conferences/e2e-conf || return 1
    # LAB_PW_ARGS is split into separate arguments on purpose.
    (cd "$ROOT" && npx playwright test ${LAB_PW_ARGS:-} --workers=1 --reporter=list --output "$(cygpath -m "$LAB/pw/docker${tag}-$name")" "\b$name\.spec\.ts") > "$LAB/logs/docker-e2e${tag}-$name.log" 2>&1
    local rc=$?; [ $rc = 0 ] && echo "$name" >> "$passed"
    echo "$([ $rc = 0 ] && echo PASS || echo FAIL) $name:$(grep -E '^ +[0-9]+ (passed|failed|flaky|did not run|skipped)' "$LAB/logs/docker-e2e${tag}-$name.log" | tr -s '
' ' ')" | tee -a "$results"
  done
  unset CMS_PORT CMS_MODE CMS_TEST_SERVER; "${dc[@]}" up -d --no-build >/dev/null 2>&1   # back to its normal port with rate limits on
}

# The single development server that XAMPP uses, with the large data set (baseline for load tests): port 4300.
baseline(){
  up || return 1; use verify; export STORAGE_DIR="$(cygpath -m "$LAB/storage-e2e")"; stop_port 4300
  restore_db verify; root_sql conference_cms_php_verify < "$ROOT/scripts/test-lab/load-seed.sql" >/dev/null || return 1
  (cd "$CODE/backend-php" && nohup php "${PHPINI[@]}" -S 127.0.0.1:4300 -t public public/index.php > "$LAB/logs/baseline.log" 2>&1 &)
  wait_http http://127.0.0.1:4300/api/conferences/e2e-conf && echo "baseline ready on port 4300"
}

# An empty production database: tables, triggers and reference rows only. Writes deploy/vps/init/10-cms.sql.
production_sql(){
  up || return 1; use verify; local out="$ROOT/deploy/vps/init/10-cms.sql" pw; pw="$(sed -n 's/^DB_PASSWORD=//p' "$ROOT/deploy/vps/.env" | tr -d '
')"
  [ ${#pw} -ge 16 ] || { echo "Set DB_PASSWORD (16 or more characters) in deploy/vps/.env first."; return 1; }
  (cd "$CODE/backend-php" && php scripts/verify-db/prepare-schema.php --definer=cms_owner --out=lab-production.sql) || return 1
  root_sql -e "DROP DATABASE IF EXISTS $DB_NAME; CREATE DATABASE $DB_NAME CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci; CREATE USER IF NOT EXISTS 'cms_owner'@'localhost' IDENTIFIED BY '$DB_PASSWORD' ACCOUNT LOCK"
  root_sql --default-character-set=utf8mb4 "$DB_NAME" < "$CODE/backend-php/storage/lab-production.sql" && (cd "$CODE/backend-php" && php scripts/import-reference-data.php >/dev/null) || return 1
  mkdir -p "$(dirname "$out")"
  { echo "CREATE DATABASE conference_cms CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
CREATE USER 'cms_owner'@'localhost' IDENTIFIED BY '$(head -c 24 /dev/urandom | base64 | tr '+/=' 'xxx')' ACCOUNT LOCK;
GRANT SELECT, INSERT, UPDATE, DELETE, TRIGGER ON conference_cms.* TO 'cms_owner'@'localhost';
CREATE USER 'cms_app'@'%' IDENTIFIED BY '$pw'; GRANT SELECT, INSERT ON conference_cms.* TO 'cms_app'@'%'; USE conference_cms;"
    "$MYSQL_BIN/mysqldump.exe" --no-defaults -uroot --skip-password -h127.0.0.1 -P$DBPORT --triggers --hex-blob --set-gtid-purged=OFF "$DB_NAME" 2>/dev/null
    root_sql -N -e "SELECT CONCAT('GRANT UPDATE, DELETE ON conference_cms.', table_name, \" TO 'cms_app'@'%';\") FROM information_schema.tables WHERE table_schema='$DB_NAME' AND table_name<>'audit_logs'" 2>/dev/null
  } > "$out"
  restore_db verify; echo "written: $out"
}

case "${1:-}" in
  production-sql) production_sql;;
  baseline) baseline;;
  e2e-docker) shift; e2e_docker "$@";;
  load) shift; load "$@";;
  up) up;; sync) sync_code;; build) build;; e2e) shift; e2e "$@";; contract) shift; contract "$@";;
  reseed) start_db && seed_db verify && seed_db test;;
  reset-progress) rm -f "$LAB"/e2e-passed.txt "$LAB"/e2e-results.txt "$LAB"/contract-passed.txt "$LAB"/contract-results.txt;;
  status) alive && echo "database: running" || echo "database: stopped"; echo "browser spec files passed: $(sort -u "$LAB/e2e-passed.txt" 2>/dev/null | wc -l)/$(ls "$ROOT"/e2e/*.spec.ts | wc -l)"; echo "comparison scenarios passed: $(sort -u "$LAB/contract-passed.txt" 2>/dev/null | wc -l)/$(ls "$ROOT"/backend-php/tests/contract/scenarios/*.mjs | wc -l)";;
  down) for p in 4100 4200 4201 4300 5273 1027; do stop_port $p; done; "$MYSQL_BIN/mysqladmin.exe" --no-defaults -uroot --skip-password -h127.0.0.1 -P$DBPORT shutdown 2>/dev/null; echo stopped;;
  source) ;;
  *) sed -n 2,17p "$0";;
esac
