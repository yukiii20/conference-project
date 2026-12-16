#!/usr/bin/env bash
# Reviewed schema changes (database-schema/changes/*.sql): version tracking, ordering, applied/partial detection,
# pre-checks, apply/rollback one change at a time, post-verification. Prepared 2026-12-16 (DATABASE_MIGRATIONS.md).
#
#   scripts/db-changes.sh TARGET status                 state of every change (from the structure AND the record)
#   scripts/db-changes.sh TARGET precheck [--backup DIR] checks before a change (nothing is changed)
#   scripts/db-changes.sh TARGET apply next  [--backup DIR]   the next change in MANIFEST order
#   scripts/db-changes.sh TARGET rollback last [--backup DIR] the newest applied change (data-preserving guards inside)
#   scripts/db-changes.sh TARGET adopt                 records changes made before tracking existed (structure must match)
#   scripts/db-changes.sh TARGET verify                structure == expected state, CHECK TABLE of the touched tables
#   scripts/db-changes.sh TARGET snapshot              the structure fingerprint (used by the manifest generator)
#
# TARGET:  --lab DB                    lab MySQL 127.0.0.1:3399 (scripts/test-lab), databases conference_cms_php_* only
#          --container NAME DB         MySQL in a Docker container, as root over its socket (live copy / server)
#
# Safety: on a container target, apply/rollback/adopt also need CMS_CHANGE_APPROVED=<change id> (the owner's
# approval of exactly that change) and --backup DIR (a verified backup taken in the last 6 hours). Every change runs
# with lock_wait_timeout=10 s, so DDL never queues behind a long transaction and blocks the site. Files must match the
# checksum in MANIFEST (the reviewed, rehearsed version). One change per call.
#
# MySQL commits each DDL statement on its own (implicit commit): a change that fails part-way is NOT undone. The
# runner then marks it 'failed', shows which expected objects exist, and stops; nothing runs automatically after that.
set -euo pipefail
export MSYS_NO_PATHCONV=1
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CH="$ROOT/database-schema/changes"
MANIFEST="$CH/MANIFEST"; STATES="$CH/STATES"
die() { echo "PROBLEM: $*" >&2; exit 1; }
note() { echo "  $*"; }

KIND="${1:-}"; case "$KIND" in
  --lab) DB="${2:?database}"; shift 2
         case "$DB" in conference_cms_php_*) ;; *) die "lab target: only conference_cms_php_* databases";; esac
         MYSQL="${MYSQL_EXE:-$( [ -x "/c/Program Files/MySQL/MySQL Server 8.0/bin/mysql.exe" ] && echo "/c/Program Files/MySQL/MySQL Server 8.0/bin/mysql.exe" || command -v mysql )}"
         sql() { "$MYSQL" --no-defaults -uroot --skip-password -h127.0.0.1 -P3399 --default-character-set=utf8mb4 -N -B "$DB" "$@"; }
         DFREE() { echo 999999999; } ;;
  --container) C="${2:?container}"; DB="${3:?database}"; shift 3
         sql() { docker exec -i "$C" sh -c 'MYSQL_PWD=$MYSQL_ROOT_PASSWORD exec mysql -uroot --default-character-set=utf8mb4 -N -B "$0" "$@"' "$DB" "$@"; }
         DFREE() { docker exec "$C" df -Pk /var/lib/mysql | awk 'NR==2{print $4}'; } ;;
  *) sed -n '2,22p' "$0"; exit 2 ;;
esac
CMD="${1:-status}"; ARG="${2:-}"; BACKUP=""
for ((i=1; i<=$#; i++)); do [ "${!i}" = "--backup" ] && { j=$((i+1)); BACKUP="${!j:-}"; }; done

[ -f "$MANIFEST" ] && [ -f "$STATES" ] || die "MANIFEST/STATES missing (scripts/test-lab/schema-manifest.sh writes them)"
# Read without carriage returns, whatever line endings the checkout has.
TMPD="$(mktemp -d)"; trap 'rm -rf "$TMPD"' EXIT
tr -d '\r' < "$MANIFEST" > "$TMPD/manifest"; tr -d '\r' < "$STATES" > "$TMPD/states"; MANIFEST="$TMPD/manifest"; STATES="$TMPD/states"
mapfile -t IDS < <(grep -vE '^\s*(#|$)' "$MANIFEST" | awk '{print $1}')
sha_of() { tr -d '\r' < "$1" | sha256sum | awk '{print $1}'; }
manifest_sha() { awk -v id="$1" -v col="$2" '$1==id{print $col}' "$MANIFEST"; }   # col 2 forward, 3 rollback

# Structure fingerprint: one line per table, column (type, nullability, extra), index (columns, uniqueness), constraint
# and trigger (body hash without CR). Only objects some change touches are compared (the STATES universe).
snapshot() {
  sql <<'SQL' | tr -d '\r' | LC_ALL=C sort
SELECT CONCAT('table:', table_name) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE';
SELECT CONCAT('column:', table_name, '.', column_name, ':', column_type, ':', is_nullable, ':', REPLACE(extra, ' ', '_')) FROM information_schema.columns WHERE table_schema = DATABASE();
SELECT CONCAT('index:', table_name, '.', index_name, ':', IF(non_unique, 'key', 'unique'), ':', GROUP_CONCAT(column_name ORDER BY seq_in_index)) FROM information_schema.statistics WHERE table_schema = DATABASE() GROUP BY table_name, index_name, non_unique;
SELECT CONCAT('constraint:', table_name, '.', constraint_name, ':', REPLACE(constraint_type, ' ', '_')) FROM information_schema.table_constraints WHERE table_schema = DATABASE();
SELECT CONCAT('trigger:', trigger_name, ':', event_object_table, ':', action_timing, ':', event_manipulation, ':', MD5(REPLACE(action_statement, CHAR(13), ''))) FROM information_schema.triggers WHERE trigger_schema = DATABASE();
SQL
}

# Expected fingerprint after change k (0 = before the first change in MANIFEST), restricted to the universe.
universe() { cut -f3 "$STATES" | LC_ALL=C sort -u; }
expected() { local k=$1 i=0 id set; set="$(awk -F'\t' '$1=="base"{print $3}' "$STATES")"
  for id in "${IDS[@]}"; do [ $i -ge "$k" ] && break; i=$((i+1))
    set="$( { printf '%s\n' "$set" | grep -vxF -f <(awk -F'\t' -v id="$id" '$1==id && $2=="-"{print $3}' "$STATES") || true; awk -F'\t' -v id="$id" '$1==id && $2=="+"{print $3}' "$STATES"; } | grep . | LC_ALL=C sort -u)"
  done; printf '%s\n' "$set" | grep . || true; }

# Which state k the database is in (k changes applied, in order), or "partial".
detect() { local now u k; u="$(universe)"; now="$(snapshot | grep -xF -f <(printf '%s\n' "$u") || true)"
  for ((k=${#IDS[@]}; k>=0; k--)); do [ "$now" = "$(expected $k)" ] && { echo $k; return; }; done; echo partial; }
closest() { local now u k best=-1 bestn=999999 n; u="$(universe)"; now="$(snapshot | grep -xF -f <(printf '%s\n' "$u") || true)"
  for ((k=0; k<=${#IDS[@]}; k++)); do n=$(diff <(printf '%s\n' "$now") <(expected $k) | grep -c '^[<>]' || true); [ "$n" -lt "$bestn" ] && { best=$k; bestn=$n; }; done
  local name=none; [ "$best" -gt 0 ] && name="${IDS[$((best-1))]}"
  echo "closest expected state: after ${best} change(s) (last: $name); differences:"
  diff <(printf '%s\n' "$now") <(expected $best) | grep '^[<>]' | sed 's/^</  present but not expected:/; s/^>/  expected but missing:/' | head -40 || true; }

tracked() { sql -e "SELECT change_id, status, file_sha256, IFNULL(detail,'') FROM schema_changes ORDER BY started_at" 2>/dev/null | tr -d '\r' || true; }
has_tracker() { [ "$(sql -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'schema_changes'" | tr -d '\r')" = 1 ]; }
record() { # id status sha detail
  has_tracker || return 0
  sql -e "INSERT INTO schema_changes (change_id, file_sha256, status, applied_by, detail) VALUES ('$1', '$3', '$2', CURRENT_USER(), NULLIF('$(printf '%s' "$4" | tr -d "'\\\\" | head -c 480)', ''))
    ON DUPLICATE KEY UPDATE status = VALUES(status), file_sha256 = VALUES(file_sha256), applied_by = VALUES(applied_by), detail = VALUES(detail),
      started_at = IF(VALUES(status) IN ('applying', 'rolling_back'), CURRENT_TIMESTAMP(3), started_at),
      finished_at = IF(VALUES(status) IN ('applying', 'rolling_back'), NULL, CURRENT_TIMESTAMP(3))"; }

status() {
  local state rec i=0 id st
  state="$(detect)"; rec="$(tracked)"
  echo "database $DB: $( [ "$state" = partial ] && echo 'PARTIAL / UNKNOWN structure' || echo "$state of ${#IDS[@]} changes applied (structure)")"
  for id in "${IDS[@]}"; do i=$((i+1))
    st="$(printf '%s\n' "$rec" | awk -F'\t' -v id="$id" '$1==id{print $2}')"
    if [ "$state" = partial ]; then s='?'; elif [ "$i" -le "$state" ]; then s='applied'; else s='not applied'; fi
    local f="$CH/$id.sql" ok='file ok'; [ -f "$f" ] || ok='FILE MISSING'; [ -f "$f" ] && [ "$(sha_of "$f")" != "$(manifest_sha "$id" 2)" ] && ok='FILE CHANGED since review'
    printf '  %2d %-34s structure: %-11s record: %-12s %s\n' "$i" "$id" "$s" "${st:--}" "$ok"
  done
  if [ "$state" = partial ]; then closest; fi
  printf '%s\n' "$rec" | awk -F'\t' '$2=="applying"||$2=="failed"||$2=="rolling_back"{print "  STOPPED PART-WAY: " $1 " (" $2 ") " $4}'
}

precheck() { # what: apply|rollback
  local bad=0 v cs long mdl size free
  v="$(sql -e 'SELECT VERSION()' | tr -d '\r')"; case "$v" in 8.*) note "MySQL $v";; *) note "MySQL $v: 8.0 or newer required"; bad=1;; esac
  cs="$(sql -e "SELECT CONCAT(default_character_set_name, '/', default_collation_name) FROM information_schema.schemata WHERE schema_name = DATABASE()" | tr -d '\r')"
  [ "$cs" = "utf8mb4/utf8mb4_0900_ai_ci" ] && note "database character set $cs" || { note "database character set $cs (utf8mb4/utf8mb4_0900_ai_ci expected)"; bad=1; }
  long="$(sql -e "SELECT COUNT(*) FROM information_schema.innodb_trx WHERE trx_started < NOW() - INTERVAL 60 SECOND" | tr -d '\r')"
  [ "$long" = 0 ] && note "no transaction open longer than 60 s" || { note "$long transaction(s) open longer than 60 s: DDL would wait; try later"; bad=1; }
  mdl="$(sql -e "SELECT COUNT(*) FROM information_schema.processlist WHERE state LIKE 'Waiting for%metadata lock%'" | tr -d '\r')"
  [ "$mdl" = 0 ] && note "no metadata-lock waits" || { note "$mdl session(s) waiting for a metadata lock"; bad=1; }
  size="$(sql -e "SELECT CEIL(IFNULL(SUM(data_length + index_length), 0) / 1024) FROM information_schema.tables WHERE table_schema = DATABASE()" | tr -d '\r')"
  free="$(DFREE | tr -d '\r')"
  [ "$free" -gt $(( size * 3 + 1048576 )) ] && note "disk: ${free} KB free, database ${size} KB" || { note "disk: ${free} KB free, need > 3 x ${size} KB + 1 GB"; bad=1; }
  if [ "$KIND" = --container ]; then
    if [ -z "$BACKUP" ]; then note "--backup DIR missing (a verified backup is required before a change)"; bad=1
    elif ! (cd "$BACKUP" 2>/dev/null && tr -d '\r' < SHA256SUMS.txt | grep -E '  (database\.sql\.gz|files\.tar\.gz)$' | awk '{print tolower($1)"  "$2}' | sha256sum -c --quiet >/dev/null 2>&1); then
      note "backup $BACKUP: checksums missing or wrong"; bad=1
    elif [ -n "$(find "$BACKUP/database.sql.gz" -mmin +360 2>/dev/null)" ]; then note "backup $BACKUP is older than 6 hours"; bad=1
    else note "backup $BACKUP verified (checksums), less than 6 hours old"; fi
  fi
  [ $bad = 0 ] && echo "precheck: OK" || { echo "precheck: NOT OK"; return 1; }
}

approved() { [ "$KIND" = --lab ] && return 0
  [ "${CMS_CHANGE_APPROVED:-}" = "$1" ] || die "not approved: set CMS_CHANGE_APPROVED=$1 only after the owner approved exactly this change"; }

run_file() { # file -> runs it with a 10 s lock-wait limit; stderr in $ERR
  ERR="$TMPD/err"; { echo "SET SESSION lock_wait_timeout = 10;"; tr -d '\r' < "$1"; } | sql >/dev/null 2>"$ERR"; }

case "$CMD" in
  snapshot) snapshot ;;
  status) status ;;
  precheck) precheck ;;
  apply)
    [ "$ARG" = next ] || die "use: apply next (one change per call, in MANIFEST order)"
    state="$(detect)"; [ "$state" = partial ] && { status; die "the structure matches no expected state: review (DATABASE_MIGRATIONS.md, 'Stopped part-way') before anything else"; }
    [ "$state" -lt "${#IDS[@]}" ] || { echo "nothing to apply: all ${#IDS[@]} changes are present"; exit 0; }
    id="${IDS[$state]}"; f="$CH/$id.sql"; sha="$(sha_of "$f")"
    [ "$sha" = "$(manifest_sha "$id" 2)" ] || die "$id.sql differs from the reviewed version in MANIFEST"
    st="$(tracked | awk -F'\t' -v id="$id" '$1==id{print $2}')"
    case "$st" in applying|failed|rolling_back) die "$id is recorded as '$st': it stopped part-way earlier; review first";; esac
    echo "next change: $id"; precheck; approved "$id"
    record "$id" applying "$sha" ""
    t0=$(date +%s)
    if run_file "$f"; then
      after="$(detect)"
      if [ "$after" = $((state + 1)) ]; then record "$id" applied "$sha" "$(( $(date +%s) - t0 )) s"; echo "applied $id in $(( $(date +%s) - t0 )) s; structure verified"
      else record "$id" failed "$sha" "ran, but the structure is not the expected one"; status; die "$id ran but the result is not the expected structure"; fi
    else
      msg="$(grep -m1 -E 'ERROR' "$ERR" || head -c 300 "$ERR")"; record "$id" failed "$sha" "$msg"
      echo "FAILED: $msg"; echo "Statements before the error ARE committed (DDL implicit commit). Current structure:"; status; exit 1
    fi ;;
  rollback)
    [ "$ARG" = last ] || die "use: rollback last (newest change first)"
    state="$(detect)"; [ "$state" = partial ] && { status; die "structure matches no expected state: review first"; }
    [ "$state" -gt 0 ] || die "nothing applied"
    id="${IDS[$((state - 1))]}"; f="$CH/$id.rollback.sql"; [ -f "$f" ] || die "$id has no rollback file"
    [ "$(sha_of "$f")" = "$(manifest_sha "$id" 3)" ] || die "$id.rollback.sql differs from the reviewed version in MANIFEST"
    echo "rollback of: $id"; precheck; approved "$id"
    sha="$(sha_of "$CH/$id.sql")"; record "$id" rolling_back "$sha" ""
    if run_file "$f"; then
      after="$(detect)"; [ "$after" = $((state - 1)) ] || { record "$id" failed "$sha" "rollback ran, structure not as expected"; status; die "rollback result unexpected"; }
      record "$id" rolled_back "$sha" ""; echo "rolled back $id; structure verified"
    else
      msg="$(grep -m1 -E 'ERROR' "$ERR" || head -c 300 "$ERR")"
      record "$id" applied "$sha" "rollback refused or failed: $msg"
      echo "ROLLBACK STOPPED: $msg"; echo "(A guard refusal changes nothing; see DATABASE_MIGRATIONS.md for the archive step.)"; status; exit 1
    fi ;;
  adopt)
    has_tracker || die "schema_changes does not exist yet: apply it first (apply next)"
    state="$(detect)"; [ "$state" = partial ] && die "structure matches no expected state"
    approved adopt
    for ((i=0; i<state; i++)); do id="${IDS[$i]}"
      [ -n "$(tracked | awk -F'\t' -v id="$id" '$1==id')" ] && continue
      record "$id" applied "$(manifest_sha "$id" 2)" "adopted: recognised from the structure (applied before tracking)"; echo "recorded $id"
    done ;;
  verify)
    state="$(detect)"; [ "$state" = partial ] && { status; die "structure matches no expected state"; }
    echo "structure = expected state after $state change(s)"
    tabs="$(universe | sed -nE 's/^table:(.*)$/\1/p; s/^(column|index|constraint):([^.]+)\..*/\2/p' | sort -u)"
    present="$(sql -e "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()" | tr -d '\r')"
    list="$(comm -12 <(printf '%s\n' "$tabs") <(printf '%s\n' "$present" | sort) | sed 's/.*/`&`/' | paste -sd, -)"
    res="$(sql -e "CHECK TABLE $list" | tr -d '\r' | awk -F'\t' '$3=="status"{n++; if ($4=="OK") ok++} END {print ok+0 "/" n+0}')"
    echo "CHECK TABLE on the touched tables: $res OK"; [ "${res%/*}" = "${res#*/}" ] || exit 1
    rec="$(tracked)"; [ -n "$rec" ] && printf '%s\n' "$rec" | awk -F'\t' '$2!="applied"&&$2!="rolled_back"{bad=1; print "  record: " $1 " " $2} END{exit bad}' || true ;;
  *) sed -n '2,22p' "$0"; exit 2 ;;
esac
