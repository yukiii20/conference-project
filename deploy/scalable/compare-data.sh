#!/bin/bash
# Compares two database dumps (/a.sql and /b.sql) inside a throwaway MySQL container with no network.
# Prints the name of every table whose content differs, one per line, then "compared N tables".
# Not counted as changes: sign-in sessions (auth_sessions) and the sign-in bookkeeping columns of users
# (last sign-in, failed attempts, lock, updated_at), and the email worker's heartbeat. Used by scripts/scalable.ps1 -Live cutover / cutover-check / migrate.
set -u
export MYSQL_PWD="$MYSQL_ROOT_PASSWORD"
q() { mysql -uroot -h127.0.0.1 -N "$@"; }
# The image's first-time setup runs a temporary server without networking; wait for the real one.
for i in $(seq 1 90); do q -e 'SELECT 1' >/dev/null 2>&1 && break; sleep 2; done
q -e 'SELECT 1' >/dev/null || { echo 'ERROR the comparison database did not start' >&2; exit 2; }
q -e 'CREATE DATABASE a; CREATE DATABASE b' || exit 2
q a < /a.sql || { echo 'ERROR the first dump could not be loaded' >&2; exit 2; }
q b < /b.sql || { echo 'ERROR the second dump could not be loaded' >&2; exit 2; }
for d in a b; do
  q "$d" -e 'ALTER TABLE users DROP COLUMN last_login_at, DROP COLUMN updated_at, DROP COLUMN failed_login_count, DROP COLUMN locked_until' || exit 2
  # The email worker's and the scheduler's heartbeats (written every 30 / 60 seconds) are not data.
  q "$d" -e "DELETE FROM platform_settings WHERE setting_key IN ('email_worker_status', 'scheduler_status')" || exit 2
done
n=0
for t in $(q -e "SELECT DISTINCT table_name FROM information_schema.tables WHERE table_schema IN ('a','b') AND table_type='BASE TABLE' AND table_name <> 'auth_sessions' ORDER BY 1"); do
  x=$(q -e "CHECKSUM TABLE a.\`$t\`" 2>/dev/null | cut -f2)
  y=$(q -e "CHECKSUM TABLE b.\`$t\`" 2>/dev/null | cut -f2)
  { [ -n "$x" ] && [ "$x" = "$y" ]; } || echo "$t"
  n=$((n + 1))
done
echo "compared $n tables"
