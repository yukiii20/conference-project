#!/usr/bin/env bash
# database-schema/app-privileges.txt must describe exactly what scripts/db-hardening.ps1 gives the application account
# (delete-narrow keep-list; feature-grants UPDATE list) and what the lab gives it (feature-env.sh). No database needed.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"; F="$ROOT/database-schema/app-privileges.txt"; P="$ROOT/scripts/db-hardening.ps1"
words(){ tr ' ' '\n' | grep . | sort -u; }
file_delete="$(grep '^delete:' "$F" | cut -d: -f2 | words)"
file_noupd="$(grep '^no-update:' "$F" | cut -d: -f2 | words)"
ps_keep="$(sed -n '/\$keep = @(/,/)$/p' "$P" | grep -oE "'[a-z_]+'" | tr -d "'" | sort -u)"
ps_feature_update="$(sed -n "/\$update = @('registrations'/,/)$/p" "$P" | grep -oE "'[a-z_]+'" | tr -d "'" | sort -u)"
lab_keep="$(sed -n '/local keep="/,/"$/p' "$ROOT/scripts/test-lab/feature-env.sh" | sed 's/.*keep="//; s/"//' | words)"
fail=0
[ "$file_delete" = "$ps_keep" ] && echo "PASS delete list = db-hardening.ps1 delete-narrow keep-list ($(echo "$file_delete" | wc -l) tables)" || { echo "FAIL delete list differs from db-hardening.ps1:"; diff <(echo "$file_delete") <(echo "$ps_keep"); fail=1; }
[ "$file_delete" = "$lab_keep" ] && echo "PASS delete list = lab (feature-env.sh)" || { echo "FAIL delete list differs from feature-env.sh"; diff <(echo "$file_delete") <(echo "$lab_keep"); fail=1; }
# New tables: UPDATE only where feature-grants grants it.
for t in attendance_ticket_events attendance_corrections session_live_settings session_polls session_poll_options session_poll_ballots session_poll_votes; do
  inps=$(echo "$ps_feature_update" | grep -cx "$t" || true); innoupd=$(echo "$file_noupd" | grep -cx "$t" || true)
  [ "$inps" != "$innoupd" ] || { echo "FAIL $t: feature-grants UPDATE=$inps, no-update list=$innoupd"; fail=1; }
done
[ $fail = 0 ] && echo "PASS UPDATE on new tables = feature-grants (no UPDATE on history, options, votes)" && echo "RESULT: PASS" || { echo "RESULT: FAIL"; exit 1; }
