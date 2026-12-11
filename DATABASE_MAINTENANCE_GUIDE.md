# Database maintenance guide

Routine care of the Conference CMS database. Operational copy: Docker project `cms-live`, database
`conference_cms_local`. Run commands from the project folder (the repository root) in Git
Bash unless a `.bat`/PowerShell command is shown. Never run tests, benchmarks or experiments against the operational
copy: use the test copy (`cms-scalable`) or a throwaway container.

## 1. Daily and weekly checks

| What | How | Healthy |
|---|---|---|
| Site and database answer | `status-live.bat`, or `curl http://localhost:8080/api/health` | `"ok":true`, database latency a few ms |
| Last backup | `status-live.bat` ("Last backup") | `OK` from today 13:00 |
| E-mail queue | health answer `email_queue` | `failed_24h` 0; `queued` only the held invitation |
| Worker alive | heartbeat `email_worker_status` in `platform_settings` | updated within the last minute |
| Scheduler | `docker logs --tail 20 cms-live-scheduler-1` | a `Running [announcement-publisher] … DONE` line every minute |

## 2. Monitoring

"Open Grafana" (desktop) or `scripts\open-grafana.ps1` starts Prometheus and Grafana for the operational copy
(http://localhost:3000, user `admin`, password `GRAFANA_PASSWORD` in `live.env`). Database panels: *Database answering*
(must be 1), *connections used of the limit* (alert above 70 %), *reads served from memory* (expect > 99 %), *waiting
and slow work* (row-lock waits and slow queries; expect 0), *sorts and temporary tables on disk* (expect 0). To read
metrics without the application account, add a monitor account first (security report, F6).

## 3. Applying a schema change

1. Write the change as `database-schema/changes/<date>_<name>.sql` plus `<…>.rollback.sql`. Only online, additive
   statements where possible (`ALGORITHM=INPLACE, LOCK=NONE`). No data changes inside an index change.
2. Update `database-schema/current_schema.sql` to the expected result.
3. Prove it on the test copy, then on a restored copy of a fresh operational backup:
   ```bash
   backup-live.bat                                    # makes and restore-verifies a backup
   bash scripts/test-lab/index-rehearsal.sh "$LOCALAPPDATA/ConferenceCMS/live/backups/<folder>/database.sql.gz" <change-name> ...
   ```
   It must print `PASS` (apply, data unchanged, schema equals the file, CHECK TABLE, rollback, re-apply, backup
   round trip).
4. Get the owner's approval. Pick a quiet moment: no requests for some minutes, not near 13:00 (backup), and
   `SELECT COUNT(*) FROM information_schema.innodb_trx` = 0.
5. Record exact row counts and `CHECKSUM TABLE` of all tables (the rehearsal script's `data` function shows how).
6. Apply as root inside the container with a lock-wait limit, one file at a time, stopping at the first error:
   ```bash
   { echo "SET SESSION lock_wait_timeout = 10;"; cat database-schema/changes/<file>.sql; } |
     docker exec -i cms-live-mysql-1 sh -c 'MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysql -uroot conference_cms_local'
   ```
7. Verify: the new objects exist; counts of triggers, foreign keys and check constraints unchanged; `CHECK TABLE`
   OK; row counts and checksums unchanged (a moving worker heartbeat is normal); the site, sign-in, worker and
   scheduler work.
8. Record it in `DATABASE_OPTIMIZATION_PROGRESS.md` (or the relevant log) and commit.

## 4. Rolling a change back

If a statement fails or anything in step 7 is wrong: run the rollback files in reverse order, the same way as in
step 6, and check again. A rollback that re-adds a dropped index puts it last in `SHOW CREATE TABLE`; the definition
is the same. If data were ever damaged (an index change cannot do that), restore the backup from step 3 (section 6).

## 5. Tests and benchmarks

| Purpose | Command | Where it runs |
|---|---|---|
| Query timings at two data sizes | `scripts/test-lab/scale-bench.sh` | test copy / throwaway (refuses `cms-live`) |
| Change rehearsal | `scripts/test-lab/index-rehearsal.sh` | throwaway, network-less |
| Concurrency | `scripts/test-lab/concurrency-race.sh` | test copy |
| Security and isolation | `node scripts/security-probe.mjs` | test copy (refuses anything else) |
| Replicas, Redis, MySQL failure, e-mail once-only | `node scripts/scalable-test.mjs` | test copy (refuses anything else) |
| Browser and Node/PHP comparison | `bash scripts/test-lab/lab.sh e2e|contract` | throwaway MySQL on 127.0.0.1:3399 |

## 6. Backup and recovery

- **Automatic:** task `ConferenceCMS-LiveBackup`, daily at 13:00 (database dump, file storage archive, settings,
  checksums). Each backup is restored into a separate MySQL and compared with the live database; the result is in
  `%LOCALAPPDATA%\ConferenceCMS\live\backups\LAST-RESULT.txt`. The newest 14 are kept; folders containing `KEEP.txt`
  are never removed.
- **Manual:** `backup-live.bat` (same checks). With a second copy: `scripts\scalable.ps1 -Live backup -CopyTo E:\cms-backups`.
- **Restore** (replaces the operational data; asks first):
  `powershell -ExecutionPolicy Bypass -File scripts\scalable.ps1 -Live restore -Backup <folder>`.
- **Recovery point:** without a binary log (finding F5) the most recent state you can return to is the last backup.
- **Measured:** test-copy backup 4.3 s (2.4 MB compressed); restore into a network-less container 11.1 s with tables,
  rows, 148 foreign keys, indexes and 14 triggers identical. A backup of the changed schema (2026-12-08) restores
  identically (rehearsal step "backup compatibility").
- Backups are on the same disk: copy them to an external disk regularly.

## 7. Integrity checks (read-only)

```sql
CHECK TABLE <every table>;                                  -- expect OK
SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = DATABASE();                -- 14
SELECT COUNT(*) FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE(); -- 148
SELECT COUNT(*) FROM information_schema.check_constraints WHERE constraint_schema = DATABASE();       -- 89
```
Orphan checks for each foreign key and the domain checks of the audit (section 6 there) found 0 problems.

## 8. Known operational quirks

- After an unclean Docker Desktop restart, a container's log file can contain NUL bytes; `docker logs` (reading from
  the start, or with `--since`) then stops at that point and seems to show nothing new. `docker logs --tail N` reads
  from the end and works. Seen on `cms-live-scheduler-1` on 2026-12-08 while the scheduler was running normally.
- `php artisan schedule:list` and other ad-hoc Laravel cache commands fail in the containers (Laravel's own cache
  defaults to a database store that is not configured). The scheduler itself (`schedule:work`/`schedule:run`) does
  not use it and is unaffected.
- Inside Docker the MySQL error log is `docker logs cms-live-mysql-1`; slow statements (over 0.5 s) go to the slow log
  in the data directory.

## Hardening and PITR (prepared 2026-12-09; live: awaiting the owner's approval)

Tool: `scripts\db-hardening.ps1` (dry run unless `-Apply`; `-Live` for the operational copy, which also requires a
verified backup from the last two hours). All three were applied and verified on the test copy on 2026-12-09.

| Change | Live command | What it does | Downtime | Reversal |
|---|---|---|---|---|
| Point-in-time recovery | `db-hardening.ps1 -Live binlog-on -Apply` | `MYSQL_BINLOG=log-bin=binlog` in live.env, MySQL container recreated, `binlog_expire_logs_seconds` = 14 days (persisted). Daily backups then record their binary-log position (`--source-data=2`, added automatically when the log is on) | MySQL restart ~10-20 s (the site answers 503 meanwhile and recovers by itself; measured 4.6 s on 2026-12-08) | `binlog-off -Apply` |
| Monitoring account | `db-hardening.ps1 -Live monitor-account -Apply` | `cms_local_monitor`@'%': PROCESS, REPLICATION CLIENT, 3 connections, random password in live.env (`DB_MONITOR_USER/PASSWORD`) | none | `monitor-remove -Apply` |
| Root only inside the DB container | `db-hardening.ps1 -Live root-local -Apply` | `RENAME USER root@'%' TO root@'127.0.0.1'`; checks the health-check login and rolls back by itself if it fails | none | `root-remote -Apply` |

Why the compose change is safe: the line is `--${MYSQL_BINLOG:-skip-log-bin}`, which renders exactly as the old
`--skip-log-bin` while the setting is unset (checked with `docker compose config` for both copies, and
`up --dry-run` on live shows MySQL "Running", not "Recreate").

Test-copy evidence: binary log on, 14 days, `sync_binlog=1`, `innodb_flush_log_at_trx_commit=1` (no durability
change); backup dump records `CHANGE MASTER TO MASTER_LOG_FILE=…, MASTER_LOG_POS=…`; `scripts/test-lab/pitr-test.sh`
PASS twice (restored copy holds the change before T, not the one after, 71 tables); root from another container
refused with the right password, MySQL restart healthy in 6 s, socket backup fine, app 200; monitor account reads
status, SELECT and UPDATE on application tables denied; every reversal run once and re-applied.

### Point-in-time recovery: the procedure (after a bad change at a known time)

1. Note the time T (UTC) just **before** the bad change. The site can keep running while you prepare.
2. Take a verified backup of the current state (`backup-live.bat`), so nothing is lost if you change your mind.
3. Choose the newest daily backup older than T; its `database.sql.gz` line 22 holds
   `MASTER_LOG_FILE='binlog.N', MASTER_LOG_POS=P`.
4. Copy the binary logs `binlog.N` … newest out of the live MySQL container (`docker cp cms-live-mysql-1:/var/lib/mysql/binlog.N …`).
5. Restore into a **separate** MySQL first (as `scripts/test-lab/pitr-test.sh` does): dump, then
   `TZ=UTC0 mysqlbinlog --database=conference_cms_local --start-position=P --stop-datetime="T" binlog.N … | mysql`.
   `mysqlbinlog` is not in the `mysql:8.0` image; use `C:\Program Files\MySQL\MySQL Server 8.0\bin\mysqlbinlog.exe`
   (8.0.46, same version; only its file decoder is used).
6. Check the result there; only then replace the live database with it (`scalable.ps1 -Live restore` style, with the
   owner's approval), and take a fresh backup.
Limits: the binary logs live in the same Docker volume as the database, so PITR protects against wrong changes and
mistakes, not against losing the disk (the off-site backup is still open, REMAINING_TASKS.md §2).

## Maintenance window 2026-12-11 (applied on the live copy, owner-approved)

Window 19:38–19:43 (+05:45). Preconditions: identity `conference_cms_local` (only application schema), quiet (0 user
requests in 30 min, 0 open transactions), 49.7 GB free, verified backup `backups\20261211-193928` (restore identical;
marked KEEP.txt), configuration and grants recorded (`%LOCALAPPDATA%\ConferenceCMS\live\maintenance-20261211\before-*`),
every reversal tested on the test copy.

| Step | Command | Result |
|---|---|---|
| A. Binary log | `scripts\db-hardening.ps1 -Live binlog-on -Apply` | ON, ROW, `sync_binlog=1`, `innodb_flush_log_at_trx_commit=1`, `binlog_expire_logs_seconds=1209600` (14 days); MySQL recreated in 14 s; the app reconnected by itself |
| B. Root | `… -Live root-local -Apply` | accounts `root@127.0.0.1`, `root@localhost`; root from another container refused (1045) even with the right password; health check and socket root (backups) work |
| C. DELETE narrowing | `… -Live delete-narrow -Apply` | `cms_local_app`: DELETE on 21 tables (the ones the code deletes from), UPDATE on 70, never on `audit_logs` |
| D. Monitoring accounts | `… -Live monitor-account -Apply` | `cms_local_monitor` (PROCESS, REPLICATION CLIENT; database access denied); `cms_local_grafana` (column SELECT on 5 email_logs + 3 platform_settings columns; 6/6 dashboard queries ok; addresses, users, UPDATE denied); credentials only in live.env |

After: counts users/conferences/audit/email 4/4/18/6 (= before); 71 tables, 14 triggers, 148 foreign keys, 292 indexes
(= before); `/`, `/api/health`, public list, sign-in page 200; admin unsigned 401; cross-origin write 403; worker
heartbeat 12 s, queue 1 held / 0 stuck / 0 failed; scheduler jobs DONE every minute; backup `20261211-194214` OK with
`MASTER_LOG_FILE='binlog.000001', MASTER_LOG_POS=19244` in the dump; the live binary log decodes with `mysqlbinlog`.
Records: `maintenance-20261211\after-summary.txt`, `after-grants.txt` (no passwords).

**Final accounts:** `cms_local_app@%` (application, worker, scheduler), `cms_local_owner@localhost` (locked; trigger
definer), `cms_local_monitor@%`, `cms_local_grafana@%`, `root@localhost` (backups/restores/administration inside the
container), `root@127.0.0.1` (MySQL health check). No `root@'%'`.

**Rollback (each tested on the test copy):** `-Live binlog-off -Apply` · `-Live root-remote -Apply` · `-Live
delete-restore -Apply` · `-Live monitor-remove -Apply`. Emergency administration: `docker exec -it cms-live-mysql-1 sh
-c 'MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysql -uroot'` (socket root, always available while the container runs).

**Point-in-time recovery on live (procedure; rehearsed by scripts/test-lab/pitr-drill.sh):** take the newest daily
backup's `MASTER_LOG_FILE/POS`; copy `binlog.*` from that file onward out of `cms-live-mysql-1`; restore the dump into a
**separate** MySQL; replay with `mysqlbinlog --database=conference_cms_local --start-position=<POS> [--stop-datetime=…
or --stop-position=…]` (Windows `mysqlbinlog.exe` from MySQL Server 8.0, `TZ=UTC0`); compare; copy back only what is
needed. Binary logs live on the same volume as the data (protects against mistakes, not disk loss).
