#!/usr/bin/env bash
# Data-preserving rollback test (lab only, 127.0.0.1:3399). Uses a copy of conference_cms_php_feat after
# feature-api.mjs (so polls, votes, corrections, revoked tickets, reissued certificates exist):
#   1. a rollback without an archive is refused; 2. archive; 3. a change after archiving makes the rollback refuse;
#   4. the full rollback runs; 5. the archive holds every row; the schema is the previous one; revoked tickets got new
#   tokens; voided check-ins and replaced certificates are gone from the tables but present in the archive.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
LAB="${CMS_TEST_LAB:-$(cygpath -u "$LOCALAPPDATA")/ConferenceCMS/test-lab}"
BIN="${MYSQL_BIN:-/c/Program Files/MySQL/MySQL Server 8.0/bin}"
SRC=conference_cms_php_feat; DB=conference_cms_php_rb; ARC=conference_feature_archive; C="$ROOT/database-schema/changes"
q(){ "$BIN/mysql.exe" --no-defaults -uroot --skip-password -h127.0.0.1 -P3399 --default-character-set=utf8mb4 -N "$@" 2>&1 | grep -v "Using a password" | tr -d '\r'; }
fail=0; ok(){ echo "PASS $1"; }; bad(){ echo "FAIL $1"; fail=1; }
q -e "DROP DATABASE IF EXISTS $DB; DROP DATABASE IF EXISTS $ARC; CREATE DATABASE $DB CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci; GRANT ALL PRIVILEGES ON $DB.* TO 'cms_php_verify'@'localhost';" >/dev/null
"$BIN/mysqldump.exe" --no-defaults -uroot --skip-password -h127.0.0.1 -P3399 --single-transaction --triggers --routines --hex-blob --set-gtid-purged=OFF "$SRC" 2>/dev/null | q "$DB" >/dev/null
count(){ q "$DB" -e "$1"; }
before=$(count "SELECT CONCAT_WS(' ', (SELECT COUNT(*) FROM session_polls), (SELECT COUNT(*) FROM session_poll_votes), (SELECT COUNT(*) FROM attendance_corrections), (SELECT COUNT(*) FROM attendance_ticket_events), (SELECT COUNT(*) FROM conference_attendance WHERE voided_at IS NOT NULL)+(SELECT COUNT(*) FROM session_attendance WHERE voided_at IS NOT NULL), (SELECT COUNT(*) FROM certificates o WHERE o.status='revoked' AND EXISTS (SELECT 1 FROM certificates n WHERE n.replaces_certificate_id=o.id)), (SELECT COUNT(*) FROM certificates))")
read polls votes corr events voided superseded certs <<< "$before"
echo "feature data: $polls polls, $votes votes, $corr corrections, $events ticket events, $voided voided check-ins, $superseded replaced certificates, $certs certificates"
revoked=$(count "SELECT GROUP_CONCAT(CONCAT(id,':',qr_token)) FROM registrations WHERE ticket_revoked_at IS NOT NULL")

out=$(q "$DB" < "$C/2026-12-15_feature_indexes.rollback.sql"; q "$DB" < "$C/2026-12-15_live_qa_polls.rollback.sql")
echo "$out" | grep -q "run 2026-12-15_archive.sql first" && ok "rollback refused while feature data is not archived" || bad "rollback not refused: $out"
[ "$(count "SELECT COUNT(*) FROM session_poll_votes")" = "$votes" ] && ok "nothing was dropped by the refused rollback" || bad "data changed by refused rollback"

q "$DB" < "$C/2026-12-15_archive.sql" > "$LAB/archive-manifest.txt" && ok "archive created ($(wc -l < "$LAB/archive-manifest.txt") archive tables)" || bad "archive failed"
out=$(q "$DB" < "$C/2026-12-15_archive.sql")
echo "$out" | grep -q "database exists" && ok "a second archive run cannot overwrite the first" || bad "archive overwrite not prevented: $out"

count "INSERT INTO session_live_settings (session_id, conference_id) SELECT id, conference_id FROM conference_sessions s WHERE NOT EXISTS (SELECT 1 FROM session_live_settings l WHERE l.session_id = s.id) LIMIT 1" >/dev/null
out=$(q "$DB" < "$C/2026-12-15_live_qa_polls.rollback.sql")
echo "$out" | grep -q "changed since it was archived" && ok "rollback refused after data changed since archiving" || bad "change after archive not detected: $out"
count "DELETE FROM session_live_settings WHERE session_id NOT IN (SELECT session_id FROM $ARC.session_live_settings)" >/dev/null

for f in live_qa_polls certificates attendance; do
  out=$(q "$DB" < "$C/2026-12-15_$f.rollback.sql"); [ -z "$(echo "$out" | grep -i error)" ] && ok "$f rollback ran" || bad "$f rollback: $out"
done
[ "$(count "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB' AND table_name IN ('session_polls','attendance_corrections','attendance_ticket_events','session_live_settings')")" = 0 ] && ok "new tables removed" || bad "new tables still present"
[ "$(count "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='$DB' AND column_name IN ('voided_at','ticket_revoked_at','content_sha256','is_highlighted')")" = 0 ] && ok "new columns removed" || bad "new columns still present"
[ "$(q -e "SELECT CONCAT_WS(' ', (SELECT COUNT(*) FROM $ARC.session_polls), (SELECT COUNT(*) FROM $ARC.session_poll_votes), (SELECT COUNT(*) FROM $ARC.attendance_corrections), (SELECT COUNT(*) FROM $ARC.attendance_ticket_events), (SELECT COUNT(*) FROM $ARC.conference_attendance_voided)+(SELECT COUNT(*) FROM $ARC.session_attendance_voided), (SELECT COUNT(*) FROM $ARC.certificates_superseded))")" = "$polls $votes $corr $events $voided $superseded" ] && ok "archive holds every poll, vote, correction, ticket event, voided check-in and replaced certificate" || bad "archive counts differ"
[ "$(count "SELECT COUNT(*) FROM certificates")" = "$((certs - superseded))" ] && ok "only the replaced certificates left the table ($superseded); all others kept" || bad "certificate count wrong"
changed=1; IFS=, read -ra pairs <<< "$revoked"; for p in "${pairs[@]}"; do [ -z "$p" ] && continue; id=${p%%:*}; tok=${p#*:}; [ "$(count "SELECT qr_token FROM registrations WHERE id='$id'")" = "$tok" ] && changed=0; done
[ $changed = 1 ] && ok "revoked tickets have new tokens (the old QR stays unusable under the previous version): ${#pairs[@]}" || bad "a revoked ticket kept its token"
dup=$(count "SELECT COUNT(*) FROM (SELECT 1 FROM certificates GROUP BY conference_id, recipient_user_id, certificate_type, dedupe_key HAVING COUNT(*) > 1) d")
[ "$dup" = 0 ] && ok "previous unique key holds (restored without conflict)" || bad "duplicate certificate keys"
[ $fail = 0 ] && echo "RESULT: PASS" || { echo "RESULT: FAIL"; exit 1; }
