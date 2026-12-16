#!/usr/bin/env bash
# Writes database-schema/changes/MANIFEST (order + SHA-256 of each reviewed file) and STATES (what each change adds
# and removes, as structure fingerprints) by applying the changes one by one to a scratch lab database
# (127.0.0.1:3399). Run after any change file is edited and re-reviewed; scripts/db-changes.sh reads both files.
#   bash scripts/test-lab/schema-manifest.sh
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
LAB="${CMS_TEST_LAB:-$(cygpath -u "$LOCALAPPDATA")/ConferenceCMS/test-lab}"
MYSQL_BIN="${MYSQL_BIN:-/c/Program Files/MySQL/MySQL Server 8.0/bin}"
CH="$ROOT/database-schema/changes"; DB=conference_cms_php_manifest
# Order of the reviewed changes. The first two are already on the operational database (2026-12-08/09).
ORDER=(2026-12-07_query_indexes 2026-12-08_log_indexes 2026-12-16_schema_changes
       2026-12-15_attendance 2026-12-15_certificates 2026-12-15_live_qa_polls 2026-12-15_feature_indexes)
root(){ "$MYSQL_BIN/mysql.exe" --no-defaults -uroot --skip-password -h127.0.0.1 -P3399 --default-character-set=utf8mb4 "$@"; }
apply(){ tr -d '\r' < "$1" | root "$DB" >/dev/null || { echo "FAILED: $(basename "$1")"; exit 1; }; }
snap(){ bash "$ROOT/scripts/db-changes.sh" --lab "$DB" snapshot; }
sha(){ tr -d '\r' < "$1" | sha256sum | awk '{print $1}'; }
W="$(mktemp -d)"; trap 'rm -rf "$W"' EXIT

# db-changes.sh needs a MANIFEST/STATES to start; the snapshot command does not read them.
[ -f "$CH/MANIFEST" ] || : > "$CH/MANIFEST"; [ -f "$CH/STATES" ] || : > "$CH/STATES"
root -e "DROP DATABASE IF EXISTS $DB; CREATE DATABASE $DB CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;"
root "$DB" < "$LAB/verify.sql" >/dev/null
# verify.sql = canonical schema before the feature changes, i.e. WITH the 12-07 and 12-08 changes: go back to before them.
apply "$CH/2026-12-08_log_indexes.rollback.sql"; apply "$CH/2026-12-07_query_indexes.rollback.sql"
snap > "$W/0"
k=0; for id in "${ORDER[@]}"; do k=$((k+1)); apply "$CH/$id.sql"; snap > "$W/$k"; done
# Round trip: each rollback must give back exactly the state before its change.
for ((j=k; j>=1; j--)); do apply "$CH/${ORDER[$((j-1))]}.rollback.sql"; snap > "$W/r"
  cmp -s "$W/r" "$W/$((j-1))" || { echo "rollback of ${ORDER[$((j-1))]} does not restore the previous structure:"; diff "$W/$((j-1))" "$W/r" | head; exit 1; }
done
echo "round trip: every rollback restores the previous structure exactly (${#ORDER[@]} changes)"

{ k=0; for id in "${ORDER[@]}"; do k=$((k+1))
    LC_ALL=C comm -13 "$W/$((k-1))" "$W/$k" | sed "s/^/$id\t+\t/"
    LC_ALL=C comm -23 "$W/$((k-1))" "$W/$k" | sed "s/^/$id\t-\t/"
  done; } > "$W/diffs"
cut -f3 "$W/diffs" | LC_ALL=C sort -u > "$W/universe"
{ LC_ALL=C comm -12 "$W/0" "$W/universe" | sed 's/^/base\t=\t/'; cat "$W/diffs"; } > "$CH/STATES"
{ echo "# Reviewed schema changes in the order they are applied (scripts/db-changes.sh; DATABASE_MIGRATIONS.md)."
  echo "# Written by scripts/test-lab/schema-manifest.sh on $(date -u +%F). Columns: id, SHA-256 of id.sql and of"
  echo "# id.rollback.sql (carriage returns removed). Never edit by hand: re-run the generator after a reviewed change."
  for id in "${ORDER[@]}"; do echo "$id $(sha "$CH/$id.sql") $(sha "$CH/$id.rollback.sql")"; done; } > "$CH/MANIFEST"
echo "MANIFEST: ${#ORDER[@]} changes; STATES: $(wc -l < "$CH/STATES") lines ($(wc -l < "$W/universe") objects touched)"
root -e "DROP DATABASE $DB"
