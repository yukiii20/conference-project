#!/usr/bin/env bash
# Concurrency race test on the Docker TEST copy (synthetic data only). See concurrency-race.php.
#   bash scripts/test-lab/concurrency-race.sh [processes]
# Scenario 1: N processes register the SAME user at once  -> expect exactly 1 ok, N-1 conflict, 0 error.
# Scenario 2: N processes register N DIFFERENT users at once -> expect N ok, N distinct consecutive numbers, 0 error.
set -euo pipefail
export MSYS_NO_PATHCONV=1
export PATH="$PATH:/c/Program Files/Docker/Docker/resources/bin"
N=${1:-20}; APP=$(docker ps --format '{{.Names}}' | grep -E '^cms-scalable-app-' | head -1); DB=cms-scalable-mysql-1
[ -n "$APP" ] || { echo "test copy not running"; exit 2; }
docker cp "$(dirname "$0")/concurrency-race.php" "$APP:/tmp/race.php" >/dev/null
sql() { docker exec -i $DB sh -c 'MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysql -uroot -N conference_cms_scale'; }
# A future synthetic conference with an open registration window (test copy only; idempotent setup).
cat <<'SQL' | sql
SET @c = (SELECT id FROM conferences WHERE slug='load-conf-299');
INSERT IGNORE INTO conference_settings (conference_id) VALUES (@c);
INSERT INTO conference_deadlines (conference_id, deadline_type, opens_at, closes_at) VALUES (@c, 'registration', NOW(3) - INTERVAL 1 DAY, NULL)
  ON DUPLICATE KEY UPDATE opens_at = VALUES(opens_at), closes_at = NULL;
INSERT IGNORE INTO registration_categories (conference_id, code, name) VALUES (@c, 'race', 'Race test');
SQL
read -r CONF CAT < <(echo "SELECT c.id, g.id FROM conferences c JOIN registration_categories g ON g.conference_id=c.id AND g.code='race' WHERE c.slug='load-conf-299'" | sql)
mapfile -t USERS < <(echo "SELECT u.id FROM users u WHERE u.email LIKE 'load-%@example.com' AND NOT EXISTS (SELECT 1 FROM registrations r WHERE r.user_id=u.id AND r.conference_id='$CONF') ORDER BY u.email LIMIT $((N+1))" | sql)
[ ${#USERS[@]} -ge $((N+1)) ] || { echo "not enough unused synthetic users"; exit 2; }
before=$(echo "SELECT VARIABLE_VALUE FROM performance_schema.global_status WHERE VARIABLE_NAME='Innodb_row_lock_waits'" | sql 2>/dev/null || echo "?")
dl0=$(echo "SELECT count FROM information_schema.innodb_metrics WHERE name='lock_deadlocks'" | sql)
run() { # $1 = label, rest = user ids (one per process)
  local label=$1; shift; local start=$(( $(date +%s%3N) + 3000 )); local cmd=""
  local i=0; for u in "$@"; do i=$((i+1)); cmd+="php /tmp/race.php register $u $CONF $CAT $start > /tmp/race-out-$i.txt 2>&1 & "; done
  docker exec "$APP" sh -c "rm -f /tmp/race-out-*.txt; ${cmd} wait; cat /tmp/race-out-*.txt" > "/tmp/race-$label.txt"
  echo "== $label: $(cut -d' ' -f1 "/tmp/race-$label.txt" | sort | uniq -c | tr '\n' ' ')"
}
same=(); for i in $(seq $N); do same+=("${USERS[0]}"); done
run same-user "${same[@]}"
run distinct-users "${USERS[@]:1:$N}"
echo "-- same user: active registrations in the database = $(echo "SELECT COUNT(*) FROM registrations WHERE user_id='${USERS[0]}' AND conference_id='$CONF'" | sql)"
nums=$(grep '^ok' /tmp/race-distinct-users.txt | awk '{print $2}' | sed 's/.*-R0*//' | sort -n)
echo "-- distinct users: $(echo "$nums" | wc -l) numbers, $(echo "$nums" | uniq | wc -l) unique, consecutive: $([ "$(echo "$nums" | tail -1)" -eq $(( $(echo "$nums" | head -1) + $(echo "$nums" | wc -l) - 1 )) ] && echo yes || echo no)"
grep -h '^error' /tmp/race-*.txt | sort | uniq -c | head -5 || true
echo "-- deadlocks during the test: $(( $(echo "SELECT count FROM information_schema.innodb_metrics WHERE name='lock_deadlocks'" | sql) - dl0 ))"
