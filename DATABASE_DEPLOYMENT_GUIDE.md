# Database deployment guide

Prepared 2026-12-26. Entry point for the database on the public server. It reuses, and does not repeat, the detailed
records: OPERATIONAL_DATABASE_RELEASE.md (the live release on this computer, step by step), DATABASE_MIGRATIONS.md
(how reviewed changes work), DATABASE_SECURITY_REPORT.md, DATABASE_OPTIMIZATION_REPORT.md,
DATABASE_BENCHMARK_REPORT.md, DISASTER_RECOVERY.md. **Nothing here has been applied to the operational database.**

## 1. Readiness review (what is already verified; not repeated)

| Area | State | Evidence |
|---|---|---|
| Structure | 71 tables, 14 triggers, 148 foreign keys before the feature changes; 79 tables, 24 triggers after all 7 | `database-schema/current_schema.sql`, `cms.sh verify` |
| Indexes and plans | 5 tested indexes (12-07/12-08) on live; every benchmarked query ≤ 13 ms at 100,000 users; the e-mail worker claim forced onto `email_logs_queue_idx` (FV-16); 2 unused indexes kept by your decision | DATABASE_BENCHMARK_REPORT.md, FINAL_RELEASE_READINESS_REPORT.md step 24–25 |
| Integrity | foreign keys incl. composite `(parent_id, conference_id)` keys (no cross-conference references possible), CHECK constraints, unique keys, triggers (audit log append-only, lifecycle rules) | DATABASE_SECURITY_REPORT.md |
| SQL safety | PDO prepared statements everywhere; transaction boundaries (`Db::tx`, `Db::txRetry` for deadlocks); `FOR UPDATE SKIP LOCKED` for queue claims | code review CODE_REVIEW_COVERAGE.md |
| Concurrency | 250 simulated users: 0 deadlocks, 0 lock timeouts, max row-lock wait 12 ms | step 25 |
| Accounts | application account: SELECT, INSERT; UPDATE on 73 / DELETE on 24 tables after the feature grants; no DDL; cannot change `audit_logs`. Owner account locked. Monitoring accounts: server status only / five e-mail-log columns, max 3 connections. `root` only inside the container (no `root@'%'`) | `database-schema/app-privileges.txt`, `cms.sh grants` |
| Connections | `--max-connections=80`; PHP-FPM 2 × 8 children + worker + scheduler ≈ 20 at most | compose.yaml |
| Encoding and time | `utf8mb4` / `utf8mb4_0900_ai_ci`; every connection `SET time_zone = '+00:00'` (UTC stored; conference time zones applied in code) | `app/Db/Connection.php` |
| Point-in-time recovery | binary log (ROW, 14 days) on live and in production; PITR drill passed | DISASTER_RECOVERY.md |
| Backups | daily dump + files + SHA-256, restore-verified; server: `cms.sh backup` + `verify` + restic off-site | §5 |

## 2. Pending schema changes (reviewed, in `database-schema/changes/`, checksums in MANIFEST)

| Order | Change | What | Live today |
|---|---|---|---|
| 1 | `2026-12-07_query_indexes` | indexes | applied |
| 2 | `2026-12-08_log_indexes` | indexes | applied |
| 3 | `2026-12-16_schema_changes` | the change-tracking table | **pending** |
| 4 | `2026-12-15_attendance` | QR attendance tables | **pending** |
| 5 | `2026-12-15_certificates` | certificates (+ lifecycle triggers) | **pending** |
| 6 | `2026-12-15_live_qa_polls` | live Q&A and polls | **pending** |
| 7 | `2026-12-15_feature_indexes` | indexes for 4–6 | **pending** |

All are additive (new tables, columns with defaults, indexes): the running old application ignores them, so the
database can be changed before the application. Each has a rollback file. Then the feature grants
(UPDATE 73 / DELETE 24). Each step needs your approval.

The runner (`scripts/db-changes.sh`, also `cms.sh schema …`) refuses a file whose checksum differs from MANIFEST, a
change out of order, a missing approval token (`CMS_CHANGE_APPROVED=<change id>`), and a backup older than 6 hours; it
detects a change left incomplete (status `applying`) and verifies the structure after each change.

## 3. Rehearsal on a copy of a verified backup (no network; never touches live)

```bash
bash scripts/test-lab/feature-rehearsal.sh "%LOCALAPPDATA%/ConferenceCMS/live/backups/<newest>/database.sql.gz"
```
Proves: the copy restores; the five changes apply; every original table keeps its exact rows (count + hash of every
row over the original columns); new tables are empty; the result equals `current_schema.sql`; CHECK TABLE OK; rollback
in reverse order gives the original schema and byte-identical data; re-apply gives the same schema. Results of the
2026-12-26 run: FINAL_HOSTING_PROGRESS.md (Phase 7).

## 4. Choose one path for the server

**Path A (recommended): release on this computer first, then move.** Follow OPERATIONAL_DATABASE_RELEASE.md steps
0–7 on live (backup, rehearsal, five changes, grants, checks). Live then has 7 of 7. The server receives a backup
that already has the final structure:
```bash
sudo deploy/production/cms.sh migrate /root/migrate     # checksums, restore, grants --apply, monitoring accounts, files, e-mail cut-off
sudo deploy/production/cms.sh schema status             # must say 7 of 7
sudo deploy/production/cms.sh schema verify             # expected state, CHECK TABLE 18/18
sudo deploy/production/cms.sh grants                    # "already exactly as app-privileges.txt"
```

**Path B: move first, change on the server.** `cms.sh migrate` with a backup that has 2 of 7, then on the server, one
approval per change (each takes the newest backup in `/var/backups/conference-cms`; take one first):
```bash
sudo deploy/production/cms.sh backup
sudo deploy/production/cms.sh schema precheck
sudo CMS_CHANGE_APPROVED=2026-12-16_schema_changes deploy/production/cms.sh schema apply next
sudo CMS_CHANGE_APPROVED=2026-12-15_attendance      deploy/production/cms.sh schema apply next
sudo CMS_CHANGE_APPROVED=2026-12-15_certificates    deploy/production/cms.sh schema apply next
sudo CMS_CHANGE_APPROVED=2026-12-15_live_qa_polls   deploy/production/cms.sh schema apply next
sudo CMS_CHANGE_APPROVED=2026-12-15_feature_indexes deploy/production/cms.sh schema apply next
sudo CMS_CHANGE_APPROVED=adopt deploy/production/cms.sh schema adopt   # records the two 12-07/12-08 index changes live already has (needs its own token)
sudo deploy/production/cms.sh schema verify
sudo deploy/production/cms.sh grants --apply            # UPDATE 73 / DELETE 24
```
(Path B was rehearsed in the Linux rehearsals of 2026-12-23 and 2026-12-26: 2 of 7 → 7 of 7, CHECK TABLE 18/18, grants 73/24.)
`cms.sh migrate` also refuses a backup whose triggers run as an account that does not exist on the server (it would
make every write to those tables fail): live's backups use `cms_local_owner`, which `cms.sh init` creates.

The server always starts from a verified backup of live (`cms.sh migrate`, which refuses a database that is not empty),
so existing data, accounts and password hashes are kept; `cms.sh init` only creates the empty database and accounts.

## 5. Backups and restore on the server

| What | Command / schedule |
|---|---|
| Daily backup (dump with binlog position, files, SHA-256, 14 kept; off-site restic copy) | `cms.sh backup`, cron 02:30 (`cms.sh schedule`) |
| Weekly full restore check into a throw-away MySQL (tables, triggers, foreign keys, row counts) | `cms.sh verify`, cron Sunday 04:00 |
| Restore from the off-site copy (before launch, then monthly) | `restic restore latest --target /tmp/r`, then `cms.sh verify /tmp/r/backups/<ts>` |
| Point-in-time recovery to a second | DISASTER_RECOVERY.md §3 (rehearsed with `scripts/test-lab/pitr-test.sh`) |

## 6. Rollback

1. Application only misbehaves: `cms.sh rollback` (the old version works on the new structure; rehearsed).
2. A schema change must be undone: `cms.sh grants` back to the pre-feature list (revoke), then
   `CMS_CHANGE_APPROVED=<id> cms.sh schema rollback last`, newest first, **only while the new tables hold no data**
   (otherwise archive first: `database-schema/changes/2026-12-15_archive.sql`).
3. Data damaged: restore the newest backup and replay the binary log to just before the damage (PITR).

## 7. Audit log protection

`audit_logs` rejects UPDATE and DELETE by trigger, and the application account has neither right on it. The only
sanctioned change is an erasure request (`cms.sh erase-person`, RETENTION_AND_ERASURE.md §2), which suspends and
always restores the two triggers and records a `user.erase` entry. Retention: DATA_PRIVACY_AND_RETENTION.md.
