#!/usr/bin/env bash
# Tests scripts/db-changes.sh on a scratch lab database (127.0.0.1:3399) shaped like the operational one today
# (canonical schema before the feature changes = the 12-07 and 12-08 changes present, nothing recorded).
#   bash scripts/test-lab/db-changes-test.sh
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
LAB="${CMS_TEST_LAB:-$(cygpath -u "$LOCALAPPDATA")/ConferenceCMS/test-lab}"
MYSQL_BIN="${MYSQL_BIN:-/c/Program Files/MySQL/MySQL Server 8.0/bin}"
DB=conference_cms_php_changes; CH="$ROOT/database-schema/changes"
root(){ "$MYSQL_BIN/mysql.exe" --no-defaults -uroot --skip-password -h127.0.0.1 -P3399 --default-character-set=utf8mb4 -N -B "$@" 2>&1 | tr -d '\r'; }
run(){ bash "$ROOT/scripts/db-changes.sh" --lab "$DB" "$@" 2>&1; }
fail=0; ok(){ echo "PASS $1"; }; bad(){ echo "FAIL $1"; echo "$2" | sed 's/^/     /' | head -15; fail=1; }
check(){ if echo "$2" | grep -qE "$3"; then ok "$1"; else bad "$1" "$2"; fi; }

root -e "DROP DATABASE IF EXISTS $DB; CREATE DATABASE $DB CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;" >/dev/null
root "$DB" < "$LAB/verify.sql" >/dev/null
root "$DB" < "$ROOT/scripts/test-lab/feature-fixture.sql" >/dev/null   # historical rows in the changed tables

out=$(run status);               check "detects the operational shape: 2 of 7 applied, nothing recorded" "$out" "2 of 7 changes applied"
out=$(run precheck);             check "precheck passes on a quiet lab database" "$out" "precheck: OK"
out=$(run apply next);           check "applies the tracking table first" "$out" "applied 2026-12-16_schema_changes"
out=$(run adopt);                check "adopt records the two changes made before tracking" "$out" "recorded 2026-12-08_log_indexes"
out=$(root "$DB" -e "SELECT COUNT(*) FROM schema_changes WHERE status='applied'"); check "3 changes recorded as applied" "$out" "^3$"
for i in 1 2 3 4; do out=$(run apply next); echo "$out" | grep -q "^applied " || bad "apply $i" "$out"; done
out=$(run status);               check "all 7 applied, structure and record agree" "$out" "7 of 7 changes applied"
out=$(run apply next);           check "a repeated run changes nothing" "$out" "nothing to apply"
out=$(run verify);               check "verify: expected structure, CHECK TABLE OK" "$out" "CHECK TABLE on the touched tables: ([0-9]+)/\1 OK"

# A changed file is refused (the reviewed version is in MANIFEST).
out=$(run rollback last);        check "rollback of the newest change (indexes)" "$out" "rolled back 2026-12-15_feature_indexes"
cp "$CH/2026-12-15_feature_indexes.sql" "$LAB/fi.sql.bak"; echo "-- edited" >> "$CH/2026-12-15_feature_indexes.sql"
out=$(run apply next);           check "an edited change file is refused" "$out" "differs from the reviewed version"
cp "$LAB/fi.sql.bak" "$CH/2026-12-15_feature_indexes.sql"
out=$(run apply next);           check "the reviewed file applies again" "$out" "applied 2026-12-15_feature_indexes"

# Part-way: only the first statement of a change ran (as after a failure: DDL commits on its own).
run rollback last >/dev/null
root "$DB" -e "ALTER TABLE conference_attendance ADD INDEX conference_attendance_conf_day_live_idx (conference_id, attendance_date, voided_at, registration_id), ALGORITHM=INPLACE, LOCK=NONE" >/dev/null
out=$(run status);               check "a part-way change is reported as PARTIAL with the differences" "$out" "PARTIAL"
echo "$out" | grep -q "present but not expected: index:conference_attendance.conference_attendance_conf_day_live_idx" && ok "the extra object is named" || bad "extra object named" "$out"
out=$(run apply next);           check "nothing runs on a partial structure" "$out" "matches no expected state"
root "$DB" -e "ALTER TABLE conference_attendance DROP INDEX conference_attendance_conf_day_live_idx" >/dev/null

# A change that fails part-way is recorded as failed, and the next call refuses until it is reviewed.
run rollback last >/dev/null; run rollback last >/dev/null   # back to: attendance applied, certificates not
# A trigger with the name certificates.sql creates last, on another table: invisible to detection, so the change
# starts, commits its column/index statements, then fails at CREATE TRIGGER (as a real part-way failure would).
root "$DB" -e "CREATE TRIGGER certificates_lifecycle_bi BEFORE INSERT ON rooms FOR EACH ROW SET @x = 1" >/dev/null
out=$(run apply next);           check "a failing change stops with the error" "$out" "FAILED: .*(already exists|Trigger)"
out=$(root "$DB" -e "SELECT status FROM schema_changes WHERE change_id='2026-12-15_certificates'"); check "it is recorded as 'failed'" "$out" "^failed$"
out=$(run status);               check "status shows it stopped part-way" "$out" "STOPPED PART-WAY: 2026-12-15_certificates"
out=$(run apply next);           check "the next call refuses" "$out" "(matches no expected state|stopped part-way)"

root -e "DROP DATABASE $DB" >/dev/null
[ $fail = 0 ] && echo "RESULT: PASS" || { echo "RESULT: FAIL"; exit 1; }
