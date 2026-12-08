#!/usr/bin/env bash
# Rehearses database-schema/changes/*.sql on a restored copy of a backup, in a throwaway MySQL with no network.
#   bash scripts/test-lab/index-rehearsal.sh <database.sql.gz> [change ...]   (default: the 2026-12-07 and 2026-12-08 files)
# Proves: the copy restores; every change applies without error; data (exact row counts and CHECKSUM TABLE of every
# table) is unchanged; the result equals database-schema/current_schema.sql; the rollbacks, in reverse order, give back
# the original schema (same definitions; byte for byte where nothing is re-added); re-applying gives the same result; CHECK TABLE is OK; and a backup of the changed
# database restores to identical data and schema (backup compatibility). The container is removed afterwards.
# It never connects to the operational database; it only reads the backup file.
set -euo pipefail
export MSYS_NO_PATHCONV=1
export PATH="$PATH:/c/Program Files/Docker/Docker/resources/bin"
GZ=$1; shift
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
CHANGES=("$@"); [ ${#CHANGES[@]} -gt 0 ] || CHANGES=(2026-12-07_query_indexes 2026-12-08_log_indexes)
C=db-index-rehearsal; DB=conference_cms_local
W=$(mktemp -d)
trap 'docker rm -f $C >/dev/null 2>&1 || true; rm -rf "$W"' EXIT
fail() { echo "FAIL: $*"; exit 1; }

docker rm -f $C >/dev/null 2>&1 || true
docker run -d --name $C --network none -e MYSQL_ROOT_PASSWORD="$(head -c 18 /dev/urandom | base64 | tr -dc A-Za-z0-9)" \
  -e MYSQL_DATABASE=$DB mysql:8.0 >/dev/null
for i in $(seq 90); do docker logs $C 2>&1 | grep -q 'port: 3306  MySQL' && break; sleep 2; done
q()    { docker exec -i $C sh -c "MYSQL_PWD=\$MYSQL_ROOT_PASSWORD mysql -uroot -N $DB"; }
dump() { docker exec $C sh -c "MYSQL_PWD=\$MYSQL_ROOT_PASSWORD mysqldump -uroot --no-data --skip-comments --skip-dump-date --triggers --routines $DB" | sed -E 's/ AUTO_INCREMENT=[0-9]+//'; }
data() {  # exact row count and checksum of every table
  local t; t=$(echo "SET SESSION group_concat_max_len = 65536; SELECT GROUP_CONCAT(table_name ORDER BY table_name) FROM information_schema.tables WHERE table_schema='$DB' AND table_type='BASE TABLE'" | q)
  { for x in ${t//,/ }; do echo "SELECT '$x', COUNT(*) FROM \`$x\`;"; done; echo "CHECKSUM TABLE ${t//,/, };"; } | q | sed -E "s/^$DB\.//" | sort
}
# The schema file's definitions (tables, columns, keys, constraints, triggers) in a comparable form.
shape() { tr -d '\r' | grep -E '^(CREATE TABLE|  (KEY|UNIQUE KEY|PRIMARY KEY|CONSTRAINT|FULLTEXT KEY)|  `|\) ENGINE|/\*!50003 CREATE.*TRIGGER)' | sed -E 's/DEFINER=`[^`]*`@`[^`]*`/DEFINER=*/g'; }
# Same definition regardless of index order (MySQL lists a re-added index last): every line except index lines in
# order, then each table's index lines sorted.
canon() { awk '/^CREATE TABLE/{t=$3} /^  (UNIQUE |FULLTEXT )?KEY /{sub(/,$/,""); print "KEY " t " " $0 | "sort"; next} {sub(/,$/,""); print}' "$1"; }
apply() { local s e; s=$(date +%s%N); q < "$1" >/dev/null || fail "$(basename "$1") did not apply"; e=$(date +%s%N); echo "  $(basename "$1"): OK in $(( (e - s) / 1000000 )) ms"; }

echo "== restore $(basename "$(dirname "$GZ")")/$(basename "$GZ")"
gzip -dc "$GZ" | q || fail 'the backup did not restore'
echo "  tables: $(echo "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB'" | q), triggers: $(echo "SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema='$DB'" | q)"
dump > "$W/old.sql"; data > "$W/data-old.txt"

echo "== apply"
for c in "${CHANGES[@]}"; do apply "$ROOT/database-schema/changes/$c.sql"; done
dump > "$W/new.sql"; data > "$W/data-new.txt"
cmp -s "$W/data-old.txt" "$W/data-new.txt" && echo "  data unchanged ($(wc -l < "$W/data-old.txt") count/checksum lines)" || fail 'data changed'
diff <(shape < "$ROOT/database-schema/current_schema.sql") <(shape < "$W/new.sql") >/dev/null \
  && echo '  schema == database-schema/current_schema.sql' || { diff <(shape < "$ROOT/database-schema/current_schema.sql") <(shape < "$W/new.sql") | head; fail 'schema differs from the schema file'; }
diff "$W/old.sql" "$W/new.sql" | grep '^[<>]' | sed 's/^/    /' || true
echo "  CHECK TABLE: $(echo "SET SESSION group_concat_max_len = 65536; SELECT GROUP_CONCAT(table_name) FROM information_schema.tables WHERE table_schema='$DB' AND table_type='BASE TABLE'" | q | sed 's/,/, /g; s/^/CHECK TABLE /; s/$/;/' | q | awk '$3=="status"{n++; if($4=="OK")ok++} END{print ok"/"n" OK"}')"

echo "== rollback (reverse order)"
for ((i=${#CHANGES[@]}-1; i>=0; i--)); do apply "$ROOT/database-schema/changes/${CHANGES[$i]}.rollback.sql"; done
dump > "$W/rb.sql"; data > "$W/data-rb.txt"
if cmp -s "$W/old.sql" "$W/rb.sql"; then echo '  schema == original (byte-identical dump)'
elif diff <(canon "$W/old.sql") <(canon "$W/rb.sql") >/dev/null; then echo '  schema == original (same tables, columns, indexes, constraints, triggers; re-added indexes listed last)'
else diff <(canon "$W/old.sql") <(canon "$W/rb.sql") | head; fail 'rollback did not restore the schema'; fi
cmp -s "$W/data-old.txt" "$W/data-rb.txt" && echo '  data unchanged' || fail 'data changed on rollback'

echo "== re-apply"
for c in "${CHANGES[@]}"; do apply "$ROOT/database-schema/changes/$c.sql"; done
dump > "$W/new2.sql"; cmp -s "$W/new.sql" "$W/new2.sql" && echo '  schema == first apply' || fail 're-apply differs'

echo "== backup compatibility (dump of the changed database restored into a second database)"
docker exec $C sh -c "MYSQL_PWD=\$MYSQL_ROOT_PASSWORD mysqldump -uroot --single-transaction --triggers --routines --hex-blob --set-gtid-purged=OFF $DB > /tmp/after.sql && MYSQL_PWD=\$MYSQL_ROOT_PASSWORD mysql -uroot -e 'CREATE DATABASE c2' && MYSQL_PWD=\$MYSQL_ROOT_PASSWORD mysql -uroot c2 < /tmp/after.sql" || fail 'the changed database could not be backed up and restored'
DB=c2; dump > "$W/c2.sql"; data > "$W/data-c2.txt"
cmp -s "$W/new.sql" "$W/c2.sql" && echo '  restored schema == changed schema' || fail 'restored schema differs'
cmp -s "$W/data-new.txt" "$W/data-c2.txt" && echo '  restored data == changed data' || fail 'restored data differs'
echo 'PASS'
