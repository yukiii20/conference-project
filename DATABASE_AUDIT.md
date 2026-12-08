# Database audit

Read-only audit of the MySQL databases behind the Conference CMS (December 2026). Nothing in the operational database
was changed while this audit ran. Companion reports: [architecture](DATABASE_ARCHITECTURE.md),
[optimization](DATABASE_OPTIMIZATION_REPORT.md), [security](DATABASE_SECURITY_REPORT.md),
[benchmarks](DATABASE_BENCHMARK_REPORT.md), [maintenance](DATABASE_MAINTENANCE_GUIDE.md).

## 1. What was audited

| Copy | Database | Purpose | Data |
|---|---|---|---|
| Operational ("live", port 8080) | `conference_cms_local` | the CMS in real use since the 2026-12-06 cutover | real; small (4 users, 4 conferences, 4.5 MB) |
| Test copy (port 8090) | `conference_cms_scale` | load tests, migrations, drills | synthetic only (10,031 users, 316 conferences, 8,001 registrations, 102,480 audit entries; 143 MB) |

Both run MySQL 8.0.46 (InnoDB) in Docker. The schema is identical in both, and identical to
`database-schema/current_schema.sql` (the published, data-free schema).

## 2. Structure

- 71 tables, all InnoDB, utf8mb4; every table has a primary key (UUID `char(36)` for business tables).
- 148 foreign keys, 67 unique keys, 89 check constraints, 289 indexes, 14 triggers. No views, stored routines or events.
- Conference consistency is enforced by the database itself: child tables reference their parent with a composite key
  `(x_id, conference_id) → parent (id, conference_id)`, so a row can never point at a record of another conference.
  These foreign keys need the `*_id_conf_uq` unique indexes.
- `sys.schema_redundant_indexes` reports 12 "redundant" indexes. 10 are false positives (they back composite foreign
  keys and cannot be removed). 2 are true duplicates: `agenda_items_session_idx` and `payments_registration_idx`
  (their single column is the first column of a composite foreign-key index). The proposed change removes them.
- Timestamps are `datetime(3)` stored in UTC; soft deletion uses `deleted_at`; `audit_logs` cannot be updated or deleted
  by the application account (see section 5).

## 3. Configuration (both copies, identical)

| Setting | Value | Assessment |
|---|---|---|
| `innodb_buffer_pool_size` | 256 MB | Enough: 99.9996% of reads served from memory on the test copy after 500-user load tests (1,866 disk reads of 504 million requests). |
| `innodb_flush_log_at_trx_commit` / `innodb_doublewrite` | 1 / ON | Full durability: a committed transaction survives a crash. Not to be weakened. |
| `log_bin` | OFF | No binary log, therefore no point-in-time recovery. Recovery is to the last backup (section 6 of the maintenance guide). |
| `max_connections` | 80 | Peak in use: 23 (test copy, 500 simultaneous users), 6 (live). |
| `transaction_isolation` | REPEATABLE-READ | MySQL default; the application's locking patterns rely on it. |
| `innodb_lock_wait_timeout` | 50 s | Default. Row lock waits observed: 0 on both copies. |
| `sort_buffer_size` | 256 KB | Default. 11,285 sort merge passes on the test copy, all from the full submissions list (3,001 rows); see the optimization report. |
| `slow_query_log` / `long_query_time` | ON / 0.5 s | Kept; no statement exceeded 0.5 s in the measured runs. |
| `performance_schema` | OFF | Saves memory on a small host; profiling used the slow log at 0 s on the test copy instead. |
| `require_secure_transport` | OFF | TLS is available but not required; see the security report. |

## 4. Runtime evidence (read-only counters)

| Counter | Live | Test copy (after load tests) |
|---|---|---|
| Max used connections | 6 | 23 |
| Aborted connects / clients | 0 / 0 | 0 / 0 |
| Row lock waits / time | 0 / 0 ms | 0 / 0 ms |
| Temporary tables on disk | 0 | 0 |
| Buffer pool disk reads / read requests | 1,233 / 116,342 (cold start) | 1,866 / 504,903,319 |

## 5. Accounts and privileges

| Account | Host | State | Privileges |
|---|---|---|---|
| `cms_local_app` (test: `cms_scale_app`) | `%` (private network only) | active | SELECT, INSERT on the schema; UPDATE, DELETE on 70 of 71 tables: **not** on `audit_logs` (append-only) |
| `cms_local_owner` (test: `cms_scale_owner`) | localhost | **locked** | SELECT, INSERT, UPDATE, DELETE, TRIGGER; used only for schema work |
| `root` | `%` and localhost | active | everything; used by backups and administration from inside the container |
| `mysql.*` | localhost | locked | MySQL system accounts |

The application cannot create, alter or drop tables. Findings and proposals are in the security report.

## 6. Data integrity (read-only checks, both copies)

- **Foreign keys:** each of the 148 foreign keys was checked for child rows without a parent: **0 orphans** in either database.
- **Domain checks** (all 0 on both copies): conferences ending before they start; sessions ending before they start;
  negative payments; refunds larger than the payment; negative amounts due; duplicate e-mail addresses (case-insensitive);
  e-mails stuck in "sending"; sent e-mails without a send time; confirmed registrations without a confirmation time;
  payments whose conference differs from their registration's; audit entries dated in the future.
- **One expected finding on the live copy:** e-mail #51 (a convenor invitation) has been queued since 2026-12-05. It is
  held deliberately at the owner's request and was not touched.
- `CHECK TABLE … QUICK` on users, conferences, registrations, submissions, payments, audit_logs and email_logs: OK on both.

No record was repaired, merged or deleted.

## 7. Findings

| # | Finding | Severity | Action |
|---|---|---|---|
| F1 | Submissions list for review used 3 dependent subqueries per row (36% of all database time under load) | High (performance) | Rewritten (9f5669e); the operational application runs it (same file in the running image, checked 2026-12-08) |
| F2 | Registrations list sorted every registration of a conference per page (26% of database time) | High (performance) | New index; **applied to the operational database 2026-12-08** (approved) |
| F3 | Super Admin user list scanned and sorted all users | Medium | New index; **applied 2026-12-08** |
| F4 | Two duplicate indexes | Low | Removed in the same change; **applied 2026-12-08** |
| F5 | No binary log, so no point-in-time recovery; RPO = time since the daily 13:00 backup | Medium (reliability) | Recommendation only (needs a restart and approval) |
| F6 | MySQL exporter connects with the application account, which can write | Low (security) | Read-only monitor account done and tested on the test copy; operational copy: proposal |
| F7 | Encryption at rest not enabled; TLS not required on the private network | Low in this deployment | Documented; see the security report |
| F8 | `root@'%'` exists | Low: MySQL has no published port and sits on an internal-only Docker network | Documented; restrict when access permissions are next changed with approval |
| F9 | At 10× data the Super Admin audit log (by date, by action) and the e-mail log page read and sorted every entry (273 / 205 / 68 ms) | Medium (growth) | Three indexes (2026-12-08 change file); **applied 2026-12-08**: 0.13 / 0.34 / 0.06 ms |

Status updated 2026-12-08: the operational database now has 292 indexes (289 + 5 − 2); every other count above is
unchanged. Details: [optimization report](DATABASE_OPTIMIZATION_REPORT.md) section 7.
