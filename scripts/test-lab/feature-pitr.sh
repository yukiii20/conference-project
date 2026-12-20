#!/usr/bin/env bash
# Point-in-time recovery of the conference-feature tables, in a throw-away mysql:8.0 container with no network and a
# ROW binary log (like live). Source: a dump of the lab database conference_cms_php_feat (synthetic data).
#   1. load it; take the backup as the daily task does (--single-transaction --source-data=2 --triggers);
#   2. after the backup: check-ins, a correction (void), a ticket revocation, a poll opened + 20 ballots, a vote
#      change, a certificate revocation, question upvotes  -> the "expected" state (checksums of every table);
#   3. the accident: DROP TABLE session_poll_votes and DELETE FROM attendance_corrections;
#   4. restore the backup into a new database and replay the binary log from the backup's position to the position
#      just before the accident; 5. compare every table's checksum, the triggers, foreign keys and indexes.
#   bash scripts/test-lab/feature-pitr.sh
set -euo pipefail
export MSYS_NO_PATHCONV=1 PATH="$PATH:/c/Program Files/Docker/Docker/resources/bin"
LAB="${CMS_TEST_LAB:-$(cygpath -u "$LOCALAPPDATA")/ConferenceCMS/test-lab}"
BIN="${MYSQL_BIN:-/c/Program Files/MySQL/MySQL Server 8.0/bin}"
NAME=cms-feature-pitr-$$; DB=pitr; DB2=pitr_restored
W="$(mktemp -d)"
trap 'docker rm -f $NAME >/dev/null 2>&1 || true; rm -rf "$W"' EXIT
fail(){ echo "FAIL: $*"; exit 1; }
q(){ docker exec -i $NAME sh -c "MYSQL_PWD=\$MYSQL_ROOT_PASSWORD mysql -uroot -N -B $*"; }
# Definers of the lab dump do not exist in the container: the triggers are recreated with root as definer.
"$BIN/mysqldump.exe" --no-defaults -uroot --skip-password -h127.0.0.1 -P3399 --single-transaction --triggers --routines --hex-blob --set-gtid-purged=OFF conference_cms_php_feat 2>/dev/null \
  | sed -E 's/DEFINER=`[^`]+`@`[^`]+`/DEFINER=CURRENT_USER/g' > "$W/source.sql"
docker run -d --name $NAME --network none --memory 600m -e MYSQL_ROOT_PASSWORD="$(head -c 18 /dev/urandom | base64 | tr -dc A-Za-z0-9)" \
  mysql:8.0 --log-bin=binlog --binlog-format=ROW --server-id=1 --innodb-buffer-pool-size=128M >/dev/null
for i in $(seq 90); do docker logs $NAME 2>&1 | grep -q 'port: 3306  MySQL' && break; sleep 2; done
echo "CREATE DATABASE $DB CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci" | q
q "$DB" < "$W/source.sql"
echo "binary log: $(echo "SELECT CONCAT(@@log_bin, ' ', @@binlog_format)" | q)"

echo "== backup (as the daily task)"
docker exec $NAME sh -c "MYSQL_PWD=\$MYSQL_ROOT_PASSWORD mysqldump -uroot --single-transaction --source-data=2 --triggers --routines --hex-blob --set-gtid-purged=OFF $DB > /tmp/backup.sql"
POS=$(docker exec $NAME sh -c "grep -m1 'CHANGE REPLICATION SOURCE TO\|CHANGE MASTER TO' /tmp/backup.sql" | sed -E "s/.*LOG_FILE='([^']+)', *(SOURCE|MASTER)_LOG_POS=([0-9]+).*/\1 \3/")
read -r FILE START <<< "$POS"; echo "  backup position: $FILE $START"

echo "== work after the backup (must be recovered)"
CONF=f0000000-0000-4000-8000-000000000001
q "$DB" <<SQL
SET time_zone = '+00:00';
INSERT INTO conference_attendance (conference_id, registration_id, user_id, attendance_date, method)
  SELECT conference_id, id, user_id, '2030-03-01', 'qr' FROM registrations WHERE conference_id = '$CONF' AND status = 'confirmed';
UPDATE conference_attendance SET voided_at = NOW(3) WHERE attendance_date = '2030-03-01' AND registration_id = 'f0000000-0000-4000-8000-000000000032';
INSERT INTO attendance_corrections (conference_id, registration_id, scope, attendance_date, action, reason) VALUES ('$CONF', 'f0000000-0000-4000-8000-000000000032', 'conference', '2030-03-01', 'remove', 'PITR test correction');
UPDATE registrations SET ticket_revoked_at = NOW(3), ticket_revoked_reason = 'PITR test' WHERE id = 'f0000000-0000-4000-8000-000000000033';
INSERT INTO attendance_ticket_events (conference_id, registration_id, event, reason) VALUES ('$CONF', 'f0000000-0000-4000-8000-000000000033', 'revoked', 'PITR test');
INSERT INTO session_polls (id, conference_id, session_id, question, allow_vote_change) VALUES ('f0000000-0000-4000-8000-0000000000a1', '$CONF', 'f0000000-0000-4000-8000-000000000051', 'PITR poll?', 1);
INSERT INTO session_poll_options (id, poll_id, label, position) VALUES ('f0000000-0000-4000-8000-0000000000a2', 'f0000000-0000-4000-8000-0000000000a1', 'Yes', 1), ('f0000000-0000-4000-8000-0000000000a3', 'f0000000-0000-4000-8000-0000000000a1', 'No', 2);
UPDATE session_polls SET status = 'open', opened_at = NOW(3) WHERE id = 'f0000000-0000-4000-8000-0000000000a1';
INSERT INTO session_poll_ballots (poll_id, user_id) SELECT 'f0000000-0000-4000-8000-0000000000a1', id FROM users LIMIT 20;
INSERT INTO session_poll_votes (poll_id, user_id, option_id) SELECT 'f0000000-0000-4000-8000-0000000000a1', id, IF(RAND() < 0.5, 'f0000000-0000-4000-8000-0000000000a2', 'f0000000-0000-4000-8000-0000000000a3') FROM users LIMIT 20;
DELETE FROM session_poll_votes WHERE poll_id = 'f0000000-0000-4000-8000-0000000000a1' AND option_id = 'f0000000-0000-4000-8000-0000000000a3' LIMIT 1;
UPDATE certificates SET status = 'revoked', revoked_at = NOW(3), revoked_reason = 'PITR test' WHERE status = 'issued' LIMIT 1;
INSERT IGNORE INTO session_question_votes (question_id, user_id) SELECT q.id, u.id FROM session_questions q JOIN users u ON u.id <> q.user_id WHERE q.status = 'visible' LIMIT 5;
SQL
tables(){ echo "SELECT table_name FROM information_schema.tables WHERE table_schema='$1' AND table_type='BASE TABLE' ORDER BY 1" | q | paste -sd, -; }
sums(){ local t; t=$(tables "$1"); echo "CHECKSUM TABLE ${t//,/, }" | q "$1" | sed -E "s/^$1\.//"; }
meta(){ echo "SELECT 'trg', COUNT(*) FROM information_schema.triggers WHERE trigger_schema='$1' UNION ALL SELECT 'fk', COUNT(*) FROM information_schema.referential_constraints WHERE constraint_schema='$1' UNION ALL SELECT 'idx', COUNT(DISTINCT table_name, index_name) FROM information_schema.statistics WHERE table_schema='$1' UNION ALL SELECT 'chk', COUNT(*) FROM information_schema.check_constraints WHERE constraint_schema='$1'" | q; }
sums $DB > "$W/expected.txt"; meta $DB > "$W/meta-expected.txt"
echo "  $(echo "SELECT CONCAT((SELECT COUNT(*) FROM session_poll_votes),' votes, ',(SELECT choices FROM session_poll_ballots WHERE poll_id='f0000000-0000-4000-8000-0000000000a1' ORDER BY choices LIMIT 1),' = smallest ballot choices, ',(SELECT COUNT(*) FROM attendance_corrections),' corrections')" | q $DB)"
STOP=$(echo "SHOW BINARY LOG STATUS" | q 2>/dev/null | awk '{print $2}' || true); [ -n "$STOP" ] || STOP=$(echo "SHOW MASTER STATUS" | q | awk '{print $2}')
STOPFILE=$(echo "SHOW MASTER STATUS" | q | awk '{print $1}')
echo "  accident starts at: $STOPFILE $STOP"

echo "== the accident"
echo "DROP TABLE session_poll_votes; DELETE FROM attendance_corrections;" | q $DB
echo "  votes table exists: $(echo "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB' AND table_name='session_poll_votes'" | q)"

echo "== recovery: restore the backup, replay the binary log to just before the accident"
t0=$(date +%s.%N)
echo "CREATE DATABASE $DB2 CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci" | q
docker exec $NAME sh -c "MYSQL_PWD=\$MYSQL_ROOT_PASSWORD mysql -uroot $DB2 < /tmp/backup.sql"
FILES=$(docker exec $NAME sh -c "cd /var/lib/mysql && ls binlog.[0-9]* | awk -v s='$FILE' -v e='$STOPFILE' '\$0>=s && \$0<=e' | tr '\n' ' '")
# The mysql:8.0 image has no mysqlbinlog (as pitr-test.sh notes): the binary logs are copied out and decoded with
# the same 8.0 version from MySQL Server for Windows (its file decoder only; the Windows MySQL service is not
# touched), then replayed into the container. A decode or replay error stops the drill.
[ -x "$BIN/mysqlbinlog.exe" ] || fail "mysqlbinlog not found in $BIN (set MYSQL_BIN=...)"
mkdir -p "$W/binlog"; for f in $FILES; do docker cp "$NAME:/var/lib/mysql/$f" "$(cygpath -w "$W/binlog/$f")" >/dev/null; done
mapfile -t wfiles < <(for f in $FILES; do cygpath -w "$W/binlog/$f"; done)
"$BIN/mysqlbinlog.exe" --start-position=$START --stop-position=$STOP --rewrite-db="$DB->$DB2" "${wfiles[@]}" > "$W/replay.sql" || fail 'binary log decode failed'
echo "  replay: $(grep -c -E '^BINLOG|^### ' "$W/replay.sql" || true) row-event lines decoded from $(echo $FILES | wc -w) file(s)"
docker exec -i $NAME sh -c "MYSQL_PWD=\$MYSQL_ROOT_PASSWORD mysql -uroot" < "$W/replay.sql" || fail 'replay failed'
echo "  restore + replay: $(awk -v a="$t0" -v b="$(date +%s.%N)" 'BEGIN { printf "%.1f s", b - a }')"
sums $DB2 > "$W/recovered.txt"; meta $DB2 > "$W/meta-recovered.txt"
diff "$W/expected.txt" "$W/recovered.txt" >/dev/null && echo "  every table's checksum == the state just before the accident ($(wc -l < "$W/expected.txt") tables)" || { diff "$W/expected.txt" "$W/recovered.txt" | head; fail 'recovered data differs'; }
diff "$W/meta-expected.txt" "$W/meta-recovered.txt" >/dev/null && echo "  triggers, foreign keys, indexes, checks restored: $(tr '\n' ' ' < "$W/meta-recovered.txt")" || fail 'structure differs'
echo "  recovered: $(echo "SELECT CONCAT((SELECT COUNT(*) FROM session_poll_votes),' votes, ',(SELECT COUNT(*) FROM attendance_corrections),' corrections, ',(SELECT COUNT(*) FROM conference_attendance WHERE attendance_date='2030-03-01'),' check-ins of the new day')" | q $DB2)"
out=$(echo "UPDATE session_poll_options SET label='x' WHERE poll_id='f0000000-0000-4000-8000-0000000000a1'" | q $DB2 2>&1 || true)
echo "$out" | grep -q "cannot change after the poll has been opened" && echo "  restored triggers still enforce the rules" || fail "trigger check: $out"
echo PASS
