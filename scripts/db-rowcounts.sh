#!/usr/bin/env bash
# Read-only release checks of a database in a MySQL container (OPERATIONAL_DATABASE_RELEASE.md steps 3 and 7):
#   bash scripts/db-rowcounts.sh <container> <database>           exact row count of every table ("table<TAB>rows",
#                                                                   sorted; no row contents), for a before/after diff
#   bash scripts/db-rowcounts.sh --check <container> <database>    CHECK TABLE on every table; exit 1 unless all OK
# Only SELECT COUNT(*) and CHECK TABLE; root over the container's socket, like db-changes.sh.
set -euo pipefail
mode=count; [ "${1:-}" = --check ] && { mode=check; shift; }
[ $# -eq 2 ] || { echo "usage: $0 [--check] <mysql container> <database>" >&2; exit 2; }
if [ "$mode" = count ]; then
  docker exec "$1" sh -c 'export MYSQL_PWD=$MYSQL_ROOT_PASSWORD; db=$0
    mysql -uroot -N -B -e "SELECT CONCAT(\"SELECT \", QUOTE(table_name), \", COUNT(*) FROM \", CHAR(96), table_name, CHAR(96), \";\")
      FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = \"BASE TABLE\" ORDER BY table_name" "$db" |
    mysql -uroot -N -B "$db"' "$2"
  exit 0
fi
out="$(docker exec "$1" sh -c 'export MYSQL_PWD=$MYSQL_ROOT_PASSWORD; db=$0
  list=$(mysql -uroot -N -B -e "SET SESSION group_concat_max_len = 1048576; SELECT GROUP_CONCAT(CONCAT(CHAR(96), table_name, CHAR(96)) ORDER BY table_name SEPARATOR \", \")
    FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = \"BASE TABLE\"" "$db") &&
  [ -n "$list" ] && mysql -uroot -N -B -e "CHECK TABLE $list" "$db"' "$2")" || { echo "CHECK TABLE could not run (see the error above)"; exit 1; }
total=$(printf '%s\n' "$out" | grep -c . || true)
bad=$(printf '%s\n' "$out" | awk -F'\t' '$3 != "status" || $4 != "OK"')
if [ "$total" -eq 0 ] || [ -n "$bad" ]; then printf 'CHECK TABLE problems:\n%s\n' "${bad:-no tables checked}"; exit 1; fi
echo "CHECK TABLE: $total of $total tables OK"
