# Operational database release procedure

Prepared 2026-12-23 for release candidate 533e289. **Nothing in this file has been run on the operational database.**
Every step marked **APPROVAL** needs the owner's written approval of exactly that step. The operational database is
`conference_cms_local` in the container `cms-live-mysql-1` (project `cms-live`, http://localhost:8080). The Windows
MySQL on port 3306 (XAMPP) and any other project are never touched by these commands.

**Rehearsed exactly as written on 2026-12-23** on the Docker test copy (`cms-scalable-mysql-1`, `conference_cms_scale`),
restored from UAT baseline 2, which had the same structure as live today (2 of 7). With the old application running:
- backup; precheck OK; the 5 changes applied in 5 / 4 / 4 / 3 / 2 s; health 200 after each one;
- adopt; verify: structure = the expected state after 7 changes, CHECK TABLE 18/18;
- feature grants: UPDATE 73 / DELETE 24.

The same 5 changes passed three earlier rehearsals:
- on a copy of a real live backup with no network (row hashes unchanged, rollback byte-identical; 12-20);
- on the test copy (12-21);
- in the Linux rehearsal (12-23).

**Read-only checks of live on 2026-12-23** (`db-changes.sh … status`, `db-hardening.ps1 -Live status`):
- 2 of 7 changes applied, all 7 files "file ok";
- binary log ON, kept 14 days, `sync_binlog=1`;
- root only `root@127.0.0.1` and `root@localhost`;
- restricted monitoring account `cms_local_monitor`.

Point-in-time recovery and these controls stay exactly as they are: no step below turns the binary log off, widens
root, or changes any account except the application account's five-table feature grants (step 6).

Commands are for **Git Bash** (bash) or **PowerShell**, from the project folder `C:\Users\ADMIN\Projects\conference-project`.

## 0. Before the window (no approval needed: read only)

```bash
git rev-parse --short HEAD                     # 533e289 (or the documentation commit after it; no code change)
bash scripts/db-changes.sh --container cms-live-mysql-1 conference_cms_local status    # expect: 2 of 7, every "file ok"
```
```powershell
scripts\db-hardening.ps1 -Live status           # binary log ON (14 days); root@127.0.0.1, root@localhost; monitor account
scripts\scalable.ps1 -Live status               # 8 containers up, /api/health ok, "Last backup: … OK"
```

**Checksums.** `status` prints "file ok" only when each change file and its rollback file match the SHA-256 in
`database-schema/changes/MANIFEST` (carriage returns removed). `apply` refuses a file that does not match. To see it
yourself: `for f in 2026-12-16_schema_changes 2026-12-15_attendance 2026-12-15_certificates 2026-12-15_live_qa_polls
2026-12-15_feature_indexes; do tr -d '\r' < database-schema/changes/$f.sql | sha256sum; grep "^$f " database-schema/changes/MANIFEST; done`
(the first hash on each MANIFEST line must equal the computed one).

Choose a quiet time (no conference activity). The whole window takes about 30–45 minutes. A backup older than
6 hours is refused by `apply`, so steps 1–7 happen in one sitting.

## 1. Fresh verified backup — APPROVAL ("live backup")

```powershell
backup-live.bat
```
It dumps the database (single transaction, with the binary-log position) and the files, writes SHA-256 checksums,
restores the dump into a throw-away MySQL and compares every table. Success: the last lines say the backup is
verified, and `scripts\scalable.ps1 -Live status` shows `Last backup: <time> OK <folder>`. Write the folder down:

```bash
B="$LOCALAPPDATA/ConferenceCMS/live/backups/<YYYYMMDD-HHMMSS>"     # the folder just made
ls "$B"                                         # database.sql.gz  files.tar.gz  SHA256SUMS.txt
```
Keep this backup (create `KEEP.txt` in it with one line: "pre-features release <date>").

## 2. Prove the changes on a copy of that backup (no network; never touches live)

```bash
bash scripts/test-lab/feature-rehearsal.sh "$B/database.sql.gz"
```
Expected: the copy restores; the 5 changes apply; every original table keeps its exact rows (row count + row hash);
new tables empty; result = `database-schema/current_schema.sql`; CHECK TABLE OK; rollback gives byte-identical data;
re-apply identical; final line PASS. **Stop here if anything else is printed.**

## 3. Record the existing records (read only)

```bash
bash scripts/db-rowcounts.sh cms-live-mysql-1 conference_cms_local > "$B/rowcounts-before.txt"
wc -l "$B/rowcounts-before.txt"                 # 71 tables today
```
(Writes only into the backup folder; the file has table names and counts, no personal data. Tested read-only on the
test copy 2026-12-23: 79 tables after the changes; `--check` 79 of 79 OK, and a wrong database name exits 1.)

## 4. Pre-check

```bash
bash scripts/db-changes.sh --container cms-live-mysql-1 conference_cms_local precheck --backup "$B"
```
Expected last line `precheck: OK`: MySQL 8.0, utf8mb4, no long transaction, no metadata-lock waits, enough disk,
backup verified by checksums and less than 6 hours old.

## 5. Apply the five changes, one at a time, in this order — APPROVAL for each change

The application keeps running (the old version works on the new, additive structure; rehearsed). After each change,
read its output and check the site before the next one.

```bash
D="bash scripts/db-changes.sh --container cms-live-mysql-1 conference_cms_local"
CMS_CHANGE_APPROVED=2026-12-16_schema_changes $D apply next --backup "$B"    # approval 5.1
curl -s -o /dev/null -w "%{http_code}\n" http://localhost:8080/api/health    # 200
CMS_CHANGE_APPROVED=2026-12-15_attendance     $D apply next --backup "$B"    # approval 5.2
curl -s -o /dev/null -w "%{http_code}\n" http://localhost:8080/api/health
CMS_CHANGE_APPROVED=2026-12-15_certificates   $D apply next --backup "$B"    # approval 5.3
curl -s -o /dev/null -w "%{http_code}\n" http://localhost:8080/api/health
CMS_CHANGE_APPROVED=2026-12-15_live_qa_polls  $D apply next --backup "$B"    # approval 5.4
curl -s -o /dev/null -w "%{http_code}\n" http://localhost:8080/api/health
CMS_CHANGE_APPROVED=2026-12-15_feature_indexes $D apply next --backup "$B"   # approval 5.5
curl -s -o /dev/null -w "%{http_code}\n" http://localhost:8080/api/health
```
Each prints `precheck: OK` and `applied <id> in N s; structure verified`. `apply next` always takes the next change in
MANIFEST order and refuses when `CMS_CHANGE_APPROVED` names another change, so the order cannot be mixed up. Every
statement runs with `lock_wait_timeout=10`: if a long query holds the table, the change stops instead of blocking the
site (see §9).

Then record the two older changes that were applied before tracking existed, and verify everything:

```bash
CMS_CHANGE_APPROVED=adopt $D adopt --backup "$B"   # recorded 2026-12-07_query_indexes, 2026-12-08_log_indexes
$D verify                                           # structure = expected state after 7 change(s); CHECK TABLE 18/18 OK
$D status                                           # 7 of 7, every record "applied", every "file ok"
```

## 6. Restricted feature grants — APPROVAL ("live database permissions")

```powershell
scripts\db-hardening.ps1 -Live feature-grants            # shows what it would grant; nothing changes
scripts\db-hardening.ps1 -Live feature-grants -Apply     # GRANT UPDATE on 8 feature tables, DELETE on 3 poll tables
```
Only the application account `cms_local_app` changes; its existing rights stay as they are. Check the result:

```bash
docker exec cms-live-mysql-1 sh -c 'MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysql -uroot -N -e "SELECT SUM(privilege_type=\"UPDATE\"), SUM(privilege_type=\"DELETE\") FROM information_schema.TABLE_PRIVILEGES WHERE grantee=\"'"'"'cms_local_app'"'"'@'"'"'%'"'"'\" AND table_schema=\"conference_cms_local\""'
```
Expected `73  24` (the same as the test copy). `audit_logs` stays append-only (no UPDATE or DELETE).

## 7. Integrity and existing records (read only)

```bash
bash scripts/db-rowcounts.sh --check cms-live-mysql-1 conference_cms_local   # CHECK TABLE on every table
bash scripts/db-rowcounts.sh cms-live-mysql-1 conference_cms_local > "$B/rowcounts-after.txt"
diff "$B/rowcounts-before.txt" "$B/rowcounts-after.txt"
```
Expected: `CHECK TABLE: 79 of 79 tables OK` (exit 0; anything else exits 1 and lists the table); the diff shows only the **added** feature tables with 0 rows (attendance and ticket events,
certificate events, live settings, questions, polls …) and, at most, tables the running system writes to on its own
(`auth_sessions`, `email_logs`, `notifications`, `audit_logs`, `platform_settings`). Any other changed count: stop
and compare with the rehearsal (step 2) before continuing.

```powershell
scripts\db-hardening.ps1 -Live status           # unchanged: binary log ON, root@127.0.0.1/localhost, monitor account
```

Then continue with the application release (DOCKER_RELEASE_PROCEDURE.md §3), and afterwards take the next backup:
`backup-live.bat` (it must say verified).

## 8. Rollback (only with approval; choose the smallest that fixes the problem)

- **Only the application misbehaves:** application rollback (DOCKER_RELEASE_PROCEDURE.md §5). The old version runs on
  the new structure (rehearsed 2026-12-23). No database change.
- **Undo the schema, before any feature data exists** (no tickets revoked, no attendance, certificates, questions or
  polls recorded since the release):
  ```powershell
  scripts\db-hardening.ps1 -Live feature-revoke -Apply           # first: take back the feature grants
  ```
  ```bash
  CMS_CHANGE_APPROVED=2026-12-15_feature_indexes $D rollback last --backup "$B"
  CMS_CHANGE_APPROVED=2026-12-15_live_qa_polls  $D rollback last --backup "$B"
  CMS_CHANGE_APPROVED=2026-12-15_certificates   $D rollback last --backup "$B"
  CMS_CHANGE_APPROVED=2026-12-15_attendance     $D rollback last --backup "$B"
  CMS_CHANGE_APPROVED=2026-12-16_schema_changes $D rollback last --backup "$B"
  $D status                                                      # 2 of 7 again
  ```
  `rollback last` always takes the newest applied change; its guards refuse when that would lose feature data.
  (A backup taken in the last 6 hours is needed; make a new one with `backup-live.bat` if the window took longer.)
- **Undo after feature data exists:** first `database-schema/changes/2026-12-15_archive.sql` (copies the feature data
  into archive tables; data-preserving rollback passed 14/14 in the lab), then the rollback above.
- **Last resort: restore the pre-release backup.** DISASTER_RECOVERY.md §0 (restore of `$B` into the live copy,
  replacing everything written since). With the binary log (14 days) the database can be rolled forward to just
  before a fault (point-in-time recovery, PITR drill passed 12-21; uses the Windows `mysqlbinlog.exe` 8.0.46).

## 9. If a change fails part-way

MySQL commits each DDL statement on its own, so a failed change is **not** undone automatically. The runner then:
- marks the change `failed`;
- prints which of its objects exist;
- stops, and runs nothing after it.

1. Do not run another `apply`. Copy the full output.
2. `$D status` and `$D verify`: these show the partial state.
3. Common causes:
   - `lock_wait_timeout` (a long query held the table): nothing of that statement was applied. Wait for a quiet
     moment, then run the same `apply next` again with the same approval.
   - Disk full: free space first.
4. Anything else: `rollback last` for that change (its rollback file handles a partial state), or restore the
   pre-release backup (§8, last resort). Rehearse the chosen fix on the test copy first.
5. The application keeps working throughout: every change is additive, and the old version ignores the new objects.
