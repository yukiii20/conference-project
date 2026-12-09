#!/usr/bin/env bash
# Point-in-time recovery test on the Docker TEST copy (synthetic data only; needs `db-hardening.ps1 binlog-on`).
#   bash scripts/test-lab/pitr-test.sh
# 1. Full dump with its binary-log position (--source-data=2), as the daily backup takes it.
# 2. A marker row is written as 'A'; the recovery point T is taken; the marker is changed to 'B'.
# 3. In a throwaway MySQL without network: restore the dump, replay the binary log from the dump's position up to T.
# 4. Pass when the restored copy holds 'A' (the change before T), not 'B' (after T), and all 71 tables.
# The marker row is removed from the test copy afterwards. The test copy itself is never restored over.
set -euo pipefail
export MSYS_NO_PATHCONV=1 PATH="$PATH:/c/Program Files/Docker/Docker/resources/bin"
SRC=cms-scalable-mysql-1 DB=conference_cms_scale OWNER=cms_scale_owner
sq() { docker exec -i $SRC sh -c 'MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysql -uroot -N -B '"$DB"; }
[ "$(echo 'SELECT @@log_bin' | sq)" = 1 ] || { echo "binary log is off on the test copy (scripts\\db-hardening.ps1 binlog-on -Apply)"; exit 2; }
[ "$(echo "SELECT COUNT(*) FROM conferences WHERE slug='e2e-conf'" | sq)" = 1 ] || { echo "Refusing: not the test copy"; exit 2; }
WORK="$(mktemp -d)"; WIN="$(cygpath -m "$WORK")"; NAME="cms-pitr-$$"   # WIN: the same folder for Windows programs (docker)
cleanup() { docker rm -f "$NAME" >/dev/null 2>&1 || true; echo "DELETE FROM platform_settings WHERE setting_key='pitr_probe'" | sq || true; rm -rf "$WORK"; }
trap cleanup EXIT

echo "== 1. base dump with its binary-log position"
docker exec $SRC sh -c 'MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysqldump -uroot --single-transaction --source-data=2 --triggers --hex-blob --set-gtid-purged=OFF '"$DB"' > /tmp/pitr-base.sql'
docker cp $SRC:/tmp/pitr-base.sql "$WIN/base.sql" >/dev/null; docker exec $SRC rm -f /tmp/pitr-base.sql
# MySQL 8.0's mysqldump writes "CHANGE MASTER TO MASTER_LOG_FILE=..., MASTER_LOG_POS=..."; newer ones say SOURCE_.
read -r FILE POS < <(grep -m1 -oE "(SOURCE|MASTER)_LOG_FILE='[^']+', (SOURCE|MASTER)_LOG_POS=[0-9]+" "$WORK/base.sql" | sed -E "s/(SOURCE|MASTER)_LOG_FILE='([^']+)', (SOURCE|MASTER)_LOG_POS=([0-9]+)/\2 \4/")
[ -n "${FILE:-}" ] || { echo "FAIL: the dump has no binary-log position"; exit 1; }
echo "   position $FILE:$POS"

echo "== 2. changes before and after the recovery point"
echo "INSERT INTO platform_settings (setting_key, setting_value) VALUES ('pitr_probe', JSON_QUOTE('A')) ON DUPLICATE KEY UPDATE setting_value = JSON_QUOTE('A')" | sq
sleep 2; T="$(echo 'SELECT UTC_TIMESTAMP()' | sq)"; sleep 2
echo "UPDATE platform_settings SET setting_value = JSON_QUOTE('B') WHERE setting_key = 'pitr_probe'" | sq
echo "FLUSH BINARY LOGS" | sq
echo "   recovery point T = $T UTC (marker A before, B after)"

echo "== 3. restore + replay in a throwaway MySQL without network"
mkdir -p "$WORK/binlog"
for f in $(echo 'SHOW BINARY LOGS' | sq | awk '{print $1}'); do
  if [ "$(printf '%s\n%s\n' "$FILE" "$f" | sort | head -1)" = "$FILE" ]; then docker cp "$SRC:/var/lib/mysql/$f" "$WIN/binlog/$f" >/dev/null; fi
done
echo "   binary logs to replay: $(ls "$WORK/binlog" | tr '\n' ' ')"
docker run -d --name "$NAME" --network none -e MYSQL_ROOT_PASSWORD=pitr-throwaway -v "$WIN:/w:ro" mysql:8.0 --skip-log-bin >/dev/null
for i in $(seq 1 60); do docker exec "$NAME" mysqladmin -uroot -ppitr-throwaway ping >/dev/null 2>&1 && break; sleep 2; done
sleep 5
docker exec "$NAME" sh -c "mysql -uroot -ppitr-throwaway -e \"CREATE DATABASE $DB CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci; CREATE USER '$OWNER'@'localhost' IDENTIFIED BY 'x-pitr' ACCOUNT LOCK; GRANT ALL ON $DB.* TO '$OWNER'@'localhost'\" 2>/dev/null"
docker exec "$NAME" sh -c "mysql -uroot -ppitr-throwaway $DB < /w/base.sql 2>/dev/null"
# The mysql:8.0 image has no mysqlbinlog; the same 8.0 version comes with MySQL Server for Windows (only its file
# decoder is used, on copies; the Windows MySQL service is not touched). TZ=UTC0: --stop-datetime is read in the local
# time zone, and T is UTC. A wrong zone would replay nothing (or everything) and fail the checks below.
MYSQLBINLOG="${MYSQLBINLOG:-/c/Program Files/MySQL/MySQL Server 8.0/bin/mysqlbinlog.exe}"
[ -x "$MYSQLBINLOG" ] || { echo "mysqlbinlog not found (set MYSQLBINLOG=...)"; exit 2; }
mapfile -t files < <(cd "$WORK/binlog" && ls | sort | while read -r f; do cygpath -w "$WORK/binlog/$f"; done)
TZ=UTC0 "$MYSQLBINLOG" --database=$DB --start-position=$POS --stop-datetime="$T" "${files[@]}" > "$WORK/replay.sql"
echo "   replay: $(grep -c -E '^BINLOG|^### ' "$WORK/replay.sql" || true) row-event lines decoded"
docker exec -i "$NAME" sh -c "mysql -uroot -ppitr-throwaway 2>/dev/null" < "$WORK/replay.sql"

echo "== 4. checks"
rq() { docker exec "$NAME" sh -c "mysql -uroot -ppitr-throwaway -N -B $DB -e \"$1\" 2>/dev/null"; }
marker="$(rq "SELECT JSON_UNQUOTE(setting_value) FROM platform_settings WHERE setting_key='pitr_probe'")"
tables="$(rq "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB' AND table_type='BASE TABLE'")"
live_marker="$(echo "SELECT JSON_UNQUOTE(setting_value) FROM platform_settings WHERE setting_key='pitr_probe'" | sq)"
echo "   restored marker: '$marker' (test copy now: '$live_marker'); tables: $tables"
if [ "$marker" = A ] && [ "$live_marker" = B ] && [ "$tables" = 71 ]; then echo "PASS  point-in-time recovery to $T UTC"; else echo "FAIL  point-in-time recovery"; exit 1; fi
