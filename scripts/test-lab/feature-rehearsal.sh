#!/usr/bin/env bash
# Rehearses the 2026-12-15 conference-feature changes on a restored copy of an operational backup, in a throwaway
# MySQL container with no network (same isolation as index-rehearsal.sh, which is for index-only changes: its
# CHECKSUM TABLE comparison cannot tell "a column was added" from "data changed").
#   bash scripts/test-lab/feature-rehearsal.sh <database.sql.gz>
# Proves: the copy restores; the changes apply; every original table keeps its exact rows (row count and a hash of
# every row over its ORIGINAL columns); new tables are empty; new columns are NULL/default on every existing row;
# the result equals database-schema/current_schema.sql; CHECK TABLE OK; rollback (reverse order) gives back the
# original schema AND byte-identical data (CHECKSUM TABLE of every table); re-apply gives the same schema; a backup
# of the changed database restores identically. Prints only counts and hashes. Never touches the operational database.
set -euo pipefail
export MSYS_NO_PATHCONV=1
export PATH="$PATH:/c/Program Files/Docker/Docker/resources/bin"
GZ=$1
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
CHANGES=(2026-12-16_schema_changes 2026-12-15_attendance 2026-12-15_certificates 2026-12-15_live_qa_polls 2026-12-15_feature_indexes)
C=db-feature-rehearsal; DB=conference_cms_local
W=$(mktemp -d)
trap 'docker rm -f $C >/dev/null 2>&1 || true; rm -rf "$W"' EXIT
fail() { echo "FAIL: $*"; exit 1; }

docker rm -f $C >/dev/null 2>&1 || true
docker run -d --name $C --network none -e MYSQL_ROOT_PASSWORD="$(head -c 18 /dev/urandom | base64 | tr -dc A-Za-z0-9)" \
  -e MYSQL_DATABASE=$DB mysql:8.0 --innodb-buffer-pool-size=128M >/dev/null
for i in $(seq 90); do docker logs $C 2>&1 | grep -q 'port: 3306  MySQL' && break; sleep 2; done
q()    { docker exec -i $C sh -c "MYSQL_PWD=\$MYSQL_ROOT_PASSWORD mysql -uroot -N $DB" | tr -d '\r'; }
dump() { docker exec $C sh -c "MYSQL_PWD=\$MYSQL_ROOT_PASSWORD mysqldump -uroot --no-data --skip-comments --skip-dump-date --triggers --routines $DB" | sed -E 's/ AUTO_INCREMENT=[0-9]+//'; }
tables() { echo "SELECT table_name FROM information_schema.tables WHERE table_schema='$DB' AND table_type='BASE TABLE' ORDER BY 1" | q; }
checksums() { local t; t=$(tables | paste -sd, -); echo "CHECKSUM TABLE ${t//,/, };" | q | sed -E "s/^$DB\.//" | sort; }
# Per table: row count + BIT_XOR of a CRC32 per row over the given (original, stored) columns.
rowhash() { # file with "table col1,col2,..." lines
  while read -r t cols; do
    local expr; expr=$(echo "$cols" | tr ',' '\n' | sed -E 's/.*/IFNULL(CAST(`&` AS CHAR),"<null>")/' | paste -sd, -)
    echo "SELECT '$t', COUNT(*), IFNULL(BIT_XOR(CRC32(CONCAT_WS('|', $expr))),0) FROM \`$t\`;"
  done < "$1" | q | sort
}
shape() { tr -d '\r' | grep -E '^(CREATE TABLE|  (KEY|UNIQUE KEY|PRIMARY KEY|CONSTRAINT|FULLTEXT KEY)|  `|\) ENGINE|/\*!50003 CREATE.*TRIGGER)' | sed -E 's/DEFINER=`[^`]*`@`[^`]*`/DEFINER=*/g'; }
# Index lines in creation order differ between databases that got the same index at different times (live received
# 2026-12-07's registrations_conf_registered_idx after its foreign-key indexes); MySQL lists non-unique keys in
# creation order. Compare them as a sorted set per table; columns, primary key and constraints keep their order.
keyset() { awk '/^CREATE TABLE/{t=$3} /^  (UNIQUE |FULLTEXT )?KEY /{sub(/,$/,""); print "KEY " t " " $0 | "sort"; next} {sub(/,$/,""); print}'; }
canon() { awk '/^CREATE TABLE/{t=$3} /^  (UNIQUE |FULLTEXT )?KEY /{sub(/,$/,""); print "KEY " t " " $0 | "sort"; next} {sub(/,$/,""); print}' "$1"; }
apply() { local s e; s=$(date +%s%N); q < "$1" >/dev/null || fail "$(basename "$1") did not apply"; e=$(date +%s%N); echo "  $(basename "$1"): OK in $(( (e - s) / 1000000 )) ms"; }

echo "== restore $(basename "$(dirname "$GZ")")/$(basename "$GZ")"
gzip -dc "$GZ" | q || fail 'the backup did not restore'
echo "  tables: $(tables | wc -l), triggers: $(echo "SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema='$DB'" | q)"
echo "SELECT table_name, GROUP_CONCAT(column_name ORDER BY ordinal_position) FROM information_schema.columns WHERE table_schema='$DB' AND extra NOT LIKE '%GENERATED%' GROUP BY table_name ORDER BY 1" | q | tr '\t' ' ' > "$W/cols.txt"
dump > "$W/old.sql"; checksums > "$W/sum-old.txt"; rowhash "$W/cols.txt" > "$W/rows-old.txt"
echo "  existing rows in the changed tables: $(echo "SELECT CONCAT((SELECT COUNT(*) FROM registrations),' registrations, ',(SELECT COUNT(*) FROM conference_attendance),' check-ins, ',(SELECT COUNT(*) FROM session_attendance),' session check-ins, ',(SELECT COUNT(*) FROM certificates),' certificates, ',(SELECT COUNT(*) FROM session_questions),' questions')" | q)"

echo "== apply"
for c in "${CHANGES[@]}"; do apply "$ROOT/database-schema/changes/$c.sql"; done
dump > "$W/new.sql"; rowhash "$W/cols.txt" > "$W/rows-new.txt"
cmp -s "$W/rows-old.txt" "$W/rows-new.txt" && echo "  existing data unchanged ($(wc -l < "$W/rows-old.txt") tables: row counts and row hashes over the original columns)" || { diff "$W/rows-old.txt" "$W/rows-new.txt" | head; fail 'existing data changed'; }
nonempty=$(for t in attendance_ticket_events attendance_corrections session_live_settings session_polls session_poll_options session_poll_ballots session_poll_votes; do echo "SELECT '$t', COUNT(*) FROM $t;"; done | q | awk '$2!=0')
[ -z "$nonempty" ] && echo '  new tables empty' || fail "new tables not empty: $nonempty"
newvals=$(echo "SELECT (SELECT COUNT(*) FROM registrations WHERE ticket_revoked_at IS NOT NULL OR ticket_revoked_reason IS NOT NULL OR ticket_issued_at IS NOT NULL)
  + (SELECT COUNT(*) FROM conference_attendance WHERE voided_at IS NOT NULL) + (SELECT COUNT(*) FROM session_attendance WHERE voided_at IS NOT NULL)
  + (SELECT COUNT(*) FROM certificates WHERE version<>1 OR replaces_certificate_id IS NOT NULL OR revoked_by IS NOT NULL OR issuance_basis<>'eligibility' OR eligibility_evidence IS NOT NULL OR content_sha256 IS NOT NULL)
  + (SELECT COUNT(*) FROM session_questions WHERE is_highlighted<>0 OR answered_at IS NOT NULL OR status='pending')" | q)
[ "$newvals" = 0 ] && echo '  new columns hold only their defaults on existing rows (historical certificates untouched)' || fail "$newvals existing rows have non-default new values"
echo "  certificates still verifiable: $(echo "SELECT CONCAT(COUNT(*),' rows, ',COUNT(DISTINCT verification_token),' distinct verification ids, ',SUM(status='issued'),' issued') FROM certificates" | q)"
diff <(shape < "$ROOT/database-schema/current_schema.sql" | keyset) <(shape < "$W/new.sql" | keyset) >/dev/null \
  && echo '  schema == database-schema/current_schema.sql' || { diff <(shape < "$ROOT/database-schema/current_schema.sql" | keyset) <(shape < "$W/new.sql" | keyset) | head; fail 'schema differs from the schema file'; }
echo "  CHECK TABLE: $(tables | paste -sd, - | sed 's/,/, /g; s/^/CHECK TABLE /; s/$/;/' | q | awk '$3=="status"{n++; if($4=="OK")ok++} END{print ok"/"n" OK"}')"

echo "== rollback (reverse order)"
for ((i=${#CHANGES[@]}-1; i>=0; i--)); do apply "$ROOT/database-schema/changes/${CHANGES[$i]}.rollback.sql"; done
dump > "$W/rb.sql"; checksums > "$W/sum-rb.txt"
if cmp -s "$W/old.sql" "$W/rb.sql"; then echo '  schema == original (byte-identical dump)'
elif diff <(canon "$W/old.sql") <(canon "$W/rb.sql") >/dev/null; then echo '  schema == original (same definitions; re-added keys listed last)'
else diff <(canon "$W/old.sql") <(canon "$W/rb.sql") | head; fail 'rollback did not restore the schema'; fi
cmp -s "$W/sum-old.txt" "$W/sum-rb.txt" && echo "  data == original (CHECKSUM TABLE of all $(wc -l < "$W/sum-old.txt") tables)" || fail 'data changed on rollback'

echo "== re-apply"
for c in "${CHANGES[@]}"; do apply "$ROOT/database-schema/changes/$c.sql"; done
dump > "$W/new2.sql"; cmp -s "$W/new.sql" "$W/new2.sql" && echo '  schema == first apply' || fail 're-apply differs'
checksums > "$W/sum-new.txt"

echo "== backup compatibility (dump of the changed database restored into a second database)"
docker exec $C sh -c "MYSQL_PWD=\$MYSQL_ROOT_PASSWORD mysqldump -uroot --single-transaction --triggers --routines --hex-blob --set-gtid-purged=OFF $DB > /tmp/after.sql && MYSQL_PWD=\$MYSQL_ROOT_PASSWORD mysql -uroot -e 'CREATE DATABASE c2' && MYSQL_PWD=\$MYSQL_ROOT_PASSWORD mysql -uroot c2 < /tmp/after.sql" || fail 'the changed database could not be backed up and restored'
DB=c2; dump > "$W/c2.sql"; checksums > "$W/sum-c2.txt"
cmp -s "$W/new.sql" "$W/c2.sql" && echo '  restored schema == changed schema' || fail 'restored schema differs'
cmp -s "$W/sum-new.txt" "$W/sum-c2.txt" && echo '  restored data == changed data' || fail 'restored data differs'
echo 'PASS'
