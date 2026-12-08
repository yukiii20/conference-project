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
