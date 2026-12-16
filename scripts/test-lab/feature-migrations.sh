#!/usr/bin/env bash
# Rehearses the 2026-12-15 conference-feature migrations in the isolated test lab (127.0.0.1:3399 only):
#   forward -> rollback -> compare with the original (structure and every table's checksum) -> forward again.
# Usage: bash scripts/test-lab/feature-migrations.sh [database]   (default: conference_cms_php_verify)
# Never connects to port 3306 or to the Docker MySQL. Needs `lab.sh up` first.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
LAB="${CMS_TEST_LAB:-$(cygpath -u "$LOCALAPPDATA")/ConferenceCMS/test-lab}"
MYSQL_BIN="${MYSQL_BIN:-/c/Program Files/MySQL/MySQL Server 8.0/bin}"
DB="${1:-conference_cms_php_verify}"
case "$DB" in conference_cms_php_*) ;; *) echo "refusing: only conference_cms_php_* lab databases"; exit 2;; esac
sql(){ "$MYSQL_BIN/mysql.exe" --no-defaults -uroot --skip-password -h127.0.0.1 -P3399 --default-character-set=utf8mb4 "$@" | tr -d '\r'; }
OUT="$LAB/feature-migrations"; mkdir -p "$OUT"
CHANGES=(2026-12-16_schema_changes 2026-12-15_attendance 2026-12-15_certificates 2026-12-15_live_qa_polls 2026-12-15_feature_indexes)

structure(){ # tables, columns, indexes, constraints and triggers, in a stable order
  sql -N "$DB" -e "
    SELECT 'col',table_name,column_name,column_type,is_nullable,IFNULL(column_default,'~'),extra,IFNULL(generation_expression,'')
      FROM information_schema.columns WHERE table_schema=DATABASE() ORDER BY table_name,column_name;
    SELECT 'idx',table_name,index_name,non_unique,GROUP_CONCAT(column_name ORDER BY seq_in_index)
      FROM information_schema.statistics WHERE table_schema=DATABASE() GROUP BY table_name,index_name,non_unique ORDER BY 2,3;
    SELECT 'con',table_name,constraint_name,constraint_type FROM information_schema.table_constraints WHERE table_schema=DATABASE() ORDER BY 2,3;
    SELECT 'chk',constraint_name,check_clause FROM information_schema.check_constraints WHERE constraint_schema=DATABASE() ORDER BY 2;
    SELECT 'trg',trigger_name,event_object_table,action_timing,event_manipulation,MD5(action_statement) FROM information_schema.triggers WHERE trigger_schema=DATABASE() ORDER BY 2;"
}
checksums(){
  local t; for t in $(sql -N "$DB" -e "SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE' ORDER BY 1"); do
    sql -N "$DB" -e "CHECKSUM TABLE \`$t\`" | awk '{print $1, $2}'
  done
}
apply(){ echo "  apply $(basename "$1")"; sql "$DB" < "$1" > "$OUT/last-apply.log"; }

echo "database: $DB"
structure > "$OUT/before.structure"; checksums > "$OUT/before.checksums"
if grep -q "attendance_ticket_events" "$OUT/before.structure"; then echo "already migrated; restore the lab dump first"; exit 1; fi
echo "forward:"; for c in "${CHANGES[@]}"; do apply "$ROOT/database-schema/changes/$c.sql"; done
structure > "$OUT/forward.structure"
echo "rollback:"; for ((i=${#CHANGES[@]}-1; i>=0; i--)); do apply "$ROOT/database-schema/changes/${CHANGES[$i]}.rollback.sql"; done
structure > "$OUT/after-rollback.structure"; checksums > "$OUT/after-rollback.checksums"
if diff -q "$OUT/before.structure" "$OUT/after-rollback.structure" >/dev/null; then echo "structure after rollback: IDENTICAL"; else echo "structure after rollback: DIFFERENT"; diff "$OUT/before.structure" "$OUT/after-rollback.structure" | head -40; exit 1; fi
if diff -q "$OUT/before.checksums" "$OUT/after-rollback.checksums" >/dev/null; then echo "table checksums after rollback: IDENTICAL ($(wc -l < "$OUT/before.checksums") tables)"; else echo "checksums: DIFFERENT"; diff "$OUT/before.checksums" "$OUT/after-rollback.checksums"; exit 1; fi
echo "forward again:"; for c in "${CHANGES[@]}"; do apply "$ROOT/database-schema/changes/$c.sql"; done
structure > "$OUT/final.structure"
diff -q "$OUT/forward.structure" "$OUT/final.structure" >/dev/null && echo "second forward run: same structure as the first" || { echo "second forward differs"; exit 1; }
echo "new structures: $(diff "$OUT/before.structure" "$OUT/final.structure" | grep -c '^>') added lines, $(diff "$OUT/before.structure" "$OUT/final.structure" | grep -c '^<') removed lines"
diff "$OUT/before.structure" "$OUT/final.structure" | grep '^<' || true
