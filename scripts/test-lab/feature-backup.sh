#!/usr/bin/env bash
# Backup/restore compatibility of the conference-feature data, in the lab only (127.0.0.1:3399, lab folders):
# dump conference_cms_php_feat with the live backup's mysqldump options, archive its storage folder like
# files.tar.gz, restore both into a new database and folder, then compare every table's checksum, the triggers,
# and each certificate PDF's SHA-256 with certificates.content_sha256. Run after feature-api.mjs.
set -euo pipefail
LAB="${CMS_TEST_LAB:-$(cygpath -u "$LOCALAPPDATA")/ConferenceCMS/test-lab}"
BIN="${MYSQL_BIN:-/c/Program Files/MySQL/MySQL Server 8.0/bin}"
SRC=conference_cms_php_feat; DST=conference_cms_php_restore; OUT="$LAB/feature-backup"
sql(){ "$BIN/mysql.exe" --no-defaults -uroot --skip-password -h127.0.0.1 -P3399 --default-character-set=utf8mb4 "$@" 2>&1 | grep -v "Using a password" | tr -d '\r' || true; }
rm -rf "$OUT"; mkdir -p "$OUT/files-restored"
# Same options as scripts/scalable.ps1 (live backup), apart from --source-data (the lab runs without a binary log).
"$BIN/mysqldump.exe" --no-defaults -uroot --skip-password -h127.0.0.1 -P3399 --single-transaction --triggers --hex-blob --set-gtid-purged=OFF --default-character-set=utf8mb4 "$SRC" 2>/dev/null | gzip > "$OUT/database.sql.gz"
tar -czf "$OUT/files.tar.gz" -C "$LAB/storage-feat" .
sql -e "DROP DATABASE IF EXISTS $DST; CREATE DATABASE $DST CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci; GRANT ALL PRIVILEGES ON $DST.* TO 'cms_php_verify'@'localhost';" >/dev/null
gunzip -c "$OUT/database.sql.gz" | sql "$DST" >/dev/null
tar -xzf "$OUT/files.tar.gz" -C "$OUT/files-restored"
fail=0
for t in $(sql -N -e "SELECT table_name FROM information_schema.tables WHERE table_schema='$SRC' AND table_type='BASE TABLE' ORDER BY 1"); do
  a=$(sql -N -e "CHECKSUM TABLE $SRC.\`$t\`" | awk '{print $2}'); b=$(sql -N -e "CHECKSUM TABLE $DST.\`$t\`" | awk '{print $2}')
  [ "$a" = "$b" ] || { echo "DIFFERENT: $t"; fail=1; }
done
echo "tables compared: $(sql -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$SRC' AND table_type='BASE TABLE'")"
for db in $SRC $DST; do echo "$db triggers: $(sql -N -e "SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema='$db'")"; done
echo "feature rows restored: $(sql -N -e "SELECT CONCAT((SELECT COUNT(*) FROM $DST.session_polls),' polls, ',(SELECT COUNT(*) FROM $DST.session_poll_votes),' votes, ',(SELECT COUNT(*) FROM $DST.attendance_corrections),' corrections, ',(SELECT COUNT(*) FROM $DST.attendance_ticket_events),' ticket events, ',(SELECT COUNT(*) FROM $DST.certificates),' certificates')")"
checked=0
while read -r id path hash; do
  [ -z "$id" ] && continue
  f="$OUT/files-restored/private/$path"
  [ -f "$f" ] || { echo "MISSING FILE for certificate $id"; fail=1; continue; }
  got=$(sha256sum "$f" | awk '{print $1}')
  [ "$got" = "$hash" ] || { echo "HASH MISMATCH for certificate $id"; fail=1; }
  checked=$((checked+1))
done < <(sql -N -e "SELECT id, file_path, content_sha256 FROM $DST.certificates WHERE content_sha256 IS NOT NULL")
echo "certificate files checked against the restored database: $checked"
# A restored trigger still guards the data: changing an opened poll's options is refused.
p=$(sql -N -e "SELECT id FROM $DST.session_polls WHERE status<>'draft' LIMIT 1")
r=$(sql "$DST" -e "UPDATE session_poll_options SET label='x' WHERE poll_id='$p'" || true)
echo "$r" | grep -q "cannot change after the poll has been opened" && echo "restored trigger enforces frozen options: yes" || { echo "restored trigger check FAILED: $r"; fail=1; }
[ $fail = 0 ] && echo "RESULT: PASS" || { echo "RESULT: FAIL"; exit 1; }
