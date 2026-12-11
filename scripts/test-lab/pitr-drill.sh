#!/usr/bin/env bash
# Point-in-time recovery DRILL on the Docker TEST copy (synthetic data only; the binary log must be on there:
# scripts\db-hardening.ps1 binlog-on -Apply). Extends pitr-test.sh with a realistic accident and measurements:
#   1. 100 synthetic suggestions ("PITR drill …") are written, then the full backup is taken (as the daily backup:
#      --single-transaction --source-data=2).
#   2. After the backup: 50 more synthetic rows and 20 status changes (work that must be recovered).
#   3. The accident: DELETE of every "PITR drill" row and an UPDATE of all of them to 'archived' just before it.
#   4. In a throw-away MySQL without network: restore the backup, replay the binary log
#        a) to the exact position of the first accidental statement (--stop-position), and
#        b) separately, to a time just before it (--stop-datetime).
#   5. Checks: 150 drill rows, 20 'resolved', 0 'archived'; tables, triggers, foreign keys and indexes equal to the test
#      copy; the audit-log triggers still refuse changes. Timings and binary-log growth are printed.
# Everything the drill wrote is removed from the test copy afterwards. The test copy is never restored over.
#   bash scripts/test-lab/pitr-drill.sh
set -euo pipefail
export MSYS_NO_PATHCONV=1 PATH="$PATH:/c/Program Files/Docker/Docker/resources/bin"
SRC=cms-scalable-mysql-1 DB=conference_cms_scale OWNER=cms_scale_owner TAG='PITR drill'
sq() { docker exec -i $SRC sh -c 'MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysql -uroot -N -B '"$DB"; }
now() { date +%s.%N; }
secs() { awk -v a="$1" -v b="$2" 'BEGIN { printf "%.1f s", b - a }'; }
[ "$(echo 'SELECT @@log_bin' | sq)" = 1 ] || { echo "binary log is off on the test copy (scripts\\db-hardening.ps1 binlog-on -Apply)"; exit 2; }
[ "$(echo "SELECT COUNT(*) FROM conferences WHERE slug='e2e-conf'" | sq)" = 1 ] || { echo "Refusing: not the test copy"; exit 2; }
WORK="$(mktemp -d)"; WIN="$(cygpath -m "$WORK")"; NAME="cms-pitr-drill-$$"
cleanup() { docker rm -f "$NAME" >/dev/null 2>&1 || true; echo "DELETE FROM suggestions WHERE message LIKE '$TAG%'" | sq || true; rm -rf "$WORK"; }
trap cleanup EXIT
binlog_bytes() { echo 'SHOW BINARY LOGS' | sq | awk '{s += $2} END {print s + 0}'; }
B0="$(binlog_bytes)"

echo "== 1. 100 synthetic rows, then the full backup"
echo "INSERT INTO suggestions (category, message) WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 100) SELECT 'question', CONCAT('$TAG before backup #', i) FROM n" | sq
t0=$(now)
docker exec $SRC sh -c 'MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysqldump -uroot --single-transaction --source-data=2 --triggers --hex-blob --set-gtid-purged=OFF '"$DB"' > /tmp/pitr-drill.sql'
docker cp $SRC:/tmp/pitr-drill.sql "$WIN/base.sql" >/dev/null; docker exec $SRC rm -f /tmp/pitr-drill.sql
t1=$(now)
read -r FILE POS < <(grep -m1 -oE "(SOURCE|MASTER)_LOG_FILE='[^']+', (SOURCE|MASTER)_LOG_POS=[0-9]+" "$WORK/base.sql" | sed -E "s/(SOURCE|MASTER)_LOG_FILE='([^']+)', (SOURCE|MASTER)_LOG_POS=([0-9]+)/\2 \4/")
[ -n "${FILE:-}" ] || { echo "FAIL: the dump has no binary-log position"; exit 1; }
echo "   backup $(du -h "$WORK/base.sql" | cut -f1) in $(secs "$t0" "$t1"), position $FILE:$POS"

echo "== 2. work after the backup (must be recovered)"
echo "INSERT INTO suggestions (category, message) WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 50) SELECT 'bug', CONCAT('$TAG after backup #', i) FROM n" | sq
echo "UPDATE suggestions SET status = 'resolved' WHERE message LIKE '$TAG before backup #%' ORDER BY message LIMIT 20" | sq
sleep 2; T="$(echo 'SELECT UTC_TIMESTAMP()' | sq)"; sleep 2

echo "== 3. the accident"
echo "SELECT 'ACCIDENT-MARKER'; UPDATE suggestions SET status = 'archived' WHERE message LIKE '$TAG%'" | sq >/dev/null
echo "DELETE FROM suggestions WHERE message LIKE '$TAG%'" | sq
echo "FLUSH BINARY LOGS" | sq
echo "   recovery point: time $T UTC; test copy now holds $(echo "SELECT COUNT(*) FROM suggestions WHERE message LIKE '$TAG%'" | sq) drill rows"

echo "== 4. restore + replay in a throw-away MySQL without network"
mkdir -p "$WORK/binlog"
for f in $(echo 'SHOW BINARY LOGS' | sq | awk '{print $1}'); do
  if [ "$(printf '%s\n%s\n' "$FILE" "$f" | sort | head -1)" = "$FILE" ]; then docker cp "$SRC:/var/lib/mysql/$f" "$WIN/binlog/$f" >/dev/null; fi
done
MYSQLBINLOG="${MYSQLBINLOG:-/c/Program Files/MySQL/MySQL Server 8.0/bin/mysqlbinlog.exe}"
[ -x "$MYSQLBINLOG" ] || { echo "mysqlbinlog not found (set MYSQLBINLOG=...)"; exit 2; }
mapfile -t files < <(cd "$WORK/binlog" && ls | sort | while read -r f; do cygpath -w "$WORK/binlog/$f"; done)
# The exact position of the accident: the transaction whose UPDATE sets status (column 8) to enum value 5 = archived
# (row events show enums by their position: new 1, read 2, in_progress 3, resolved 4, archived 5).
STOP_FILE_IDX=0; STOP_POS=""
idx=0; for f in "${files[@]}"; do
  p="$(TZ=UTC0 "$MYSQLBINLOG" -v --base64-output=decode-rows --database=$DB $( [ $idx = 0 ] && echo "--start-position=$POS" ) "$f" |
       awk '/^# at [0-9]+/ {at=$3} /^BEGIN/ {begin=at} /^### SET/ {set=1} /^### (WHERE|UPDATE|INSERT|DELETE)/ {set=0} set && /^###   @8=5$/ && !f {print begin; f=1}')"
  if [ -n "$p" ]; then STOP_POS="$p"; STOP_FILE_IDX=$idx; break; fi; idx=$((idx + 1))
done
[ -n "$STOP_POS" ] || { echo "FAIL: the accidental statement was not found in the binary log"; exit 1; }
echo "   accident starts at ${files[$STOP_FILE_IDX]##*\\}:$STOP_POS; binary logs: $(ls "$WORK/binlog" | tr '\n' ' ')"

restore_and_replay() { # $1 = label, rest = mysqlbinlog stop options
  local label="$1"; shift
  docker rm -f "$NAME" >/dev/null 2>&1 || true
  docker run -d --name "$NAME" --network none -e MYSQL_ROOT_PASSWORD=pitr-throwaway -v "$WIN:/w:ro" mysql:8.0 --skip-log-bin >/dev/null
  for i in $(seq 1 60); do docker exec "$NAME" mysqladmin -uroot -ppitr-throwaway ping >/dev/null 2>&1 && break; sleep 2; done; sleep 5
  local a b c; a=$(now)
  docker exec "$NAME" sh -c "mysql -uroot -ppitr-throwaway -e \"CREATE DATABASE $DB CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci; CREATE USER '$OWNER'@'localhost' IDENTIFIED BY 'x-pitr' ACCOUNT LOCK; GRANT SELECT, INSERT, UPDATE, DELETE, TRIGGER ON $DB.* TO '$OWNER'@'localhost'\" 2>/dev/null"
  docker exec "$NAME" sh -c "mysql -uroot -ppitr-throwaway $DB < /w/base.sql 2>/dev/null"; b=$(now)
  # Files before the one holding the accident are replayed whole; that file up to the stop point.
  { local i=0; for f in "${files[@]}"; do
      if [ $i -lt $STOP_FILE_IDX ]; then TZ=UTC0 "$MYSQLBINLOG" --database=$DB $( [ $i = 0 ] && echo "--start-position=$POS" ) "$f"
      elif [ $i = $STOP_FILE_IDX ]; then TZ=UTC0 "$MYSQLBINLOG" --database=$DB $( [ $i = 0 ] && echo "--start-position=$POS" ) "$@" "$f"; fi
      i=$((i + 1)); done; } > "$WORK/replay-$label.sql"
  docker exec -i "$NAME" sh -c "mysql -uroot -ppitr-throwaway 2>/dev/null" < "$WORK/replay-$label.sql"; c=$(now)
  echo "   [$label] restore $(secs "$a" "$b"), replay $(secs "$b" "$c")"
}
rq() { docker exec "$NAME" sh -c "mysql -uroot -ppitr-throwaway -N -B $DB -e \"$1\" 2>/dev/null"; }
struct="SELECT CONCAT_WS('/', (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB' AND table_type='BASE TABLE'), (SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema='$DB'), (SELECT COUNT(*) FROM information_schema.referential_constraints WHERE constraint_schema='$DB'), (SELECT COUNT(DISTINCT table_name, index_name) FROM information_schema.statistics WHERE table_schema='$DB'))"
want_struct="$(echo "$struct" | sq)"
fail=0
check() { # $1 label
  local rows resolved archived s audit
  rows="$(rq "SELECT COUNT(*) FROM suggestions WHERE message LIKE '$TAG%'")"
  resolved="$(rq "SELECT COUNT(*) FROM suggestions WHERE message LIKE '$TAG%' AND status='resolved'")"
  archived="$(rq "SELECT COUNT(*) FROM suggestions WHERE message LIKE '$TAG%' AND status='archived'")"
  s="$(rq "$struct")"
  audit="$(docker exec "$NAME" sh -c "mysql -uroot -ppitr-throwaway $DB -e 'UPDATE audit_logs SET action=action LIMIT 1' 2>&1" | grep -c 'cannot be changed' || true)"
  echo "   [$1] drill rows $rows (want 150), resolved $resolved (want 20), archived $archived (want 0); tables/triggers/FKs/indexes $s (test copy $want_struct); audit log still refuses changes: $([ "$audit" -ge 1 ] && echo yes || echo NO)"
  [ "$rows" = 150 ] && [ "$resolved" = 20 ] && [ "$archived" = 0 ] && [ "$s" = "$want_struct" ] && [ "$audit" -ge 1 ] || fail=1
}

echo "== 5. recovery to the exact position, then to the time"
restore_and_replay position --stop-position="$STOP_POS"; check position
restore_and_replay time --stop-datetime="$T"; check time
B1="$(binlog_bytes)"
echo "   binary log written by this drill: $(( (B1 - B0) / 1024 )) KiB for 150 inserts, 20 updates, 150 + 150 accidental changes"
[ $fail = 0 ] && echo "PASS  point-in-time recovery (position and time)" || { echo "FAIL  point-in-time recovery"; exit 1; }
