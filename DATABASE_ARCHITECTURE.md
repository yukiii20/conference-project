# Database architecture

How the Conference CMS stores its data (December 2026). Companion reports: [audit](DATABASE_AUDIT.md),
[optimization](DATABASE_OPTIMIZATION_REPORT.md), [security](DATABASE_SECURITY_REPORT.md),
[benchmarks](DATABASE_BENCHMARK_REPORT.md), [maintenance](DATABASE_MAINTENANCE_GUIDE.md).

## 1. Copies

| Copy | Where | Database | Data | Used for |
|---|---|---|---|---|
| Operational | Docker project `cms-live` (site on 127.0.0.1:8080) | `conference_cms_local` | real, 4.6 MB | the CMS in use |
| Test copy | Docker project `cms-scalable` (127.0.0.1:8090) | `conference_cms_scale` | synthetic (10k users) | load tests, drills, rehearsals |
| Test lab | throwaway `mysqld` on 127.0.0.1:3399 | `conference_cms_php_test`, `_verify` | synthetic seed | browser and contract tests |
| Throwaway | containers started with `--network none` | as restored | synthetic or a restored backup | large-dataset benchmark, change rehearsals |

All run MySQL 8.0.46 (InnoDB). The Windows MySQL service on port 3306 and the XAMPP database are separate and are not
used by any of these copies. The MySQL containers publish no port: only the application containers on the private
Docker network can reach them.

## 2. Schema

The data-free schema is `database-schema/current_schema.sql`; each later change is a pair of files in
`database-schema/changes/` (change + rollback).

- **71 tables**, all InnoDB, `utf8mb4` / `utf8mb4_0900_ai_ci`. Business tables use UUID primary keys (`char(36)`);
  high-volume logs (`audit_logs`, `email_logs`) use `bigint` auto-increment keys.
- **148 foreign keys, 67 unique keys, 89 check constraints, 14 triggers, 292 indexes** (289 before the 2026-12-08
  change: +5 query indexes, −2 duplicates). No views, stored routines or events.
- **Conference isolation in the database itself.** A child row refers to its parent with a composite key
  `(parent_id, conference_id) → parent (id, conference_id)`, so a record can never point at a record of another
  conference, whatever the application sends. These foreign keys rely on the `*_id_conf_uq` unique indexes.
- **Time:** every timestamp is `datetime(3)` in UTC; each conference has its own time zone for display and deadlines.
- **Soft deletion** with `deleted_at` where records must stay referable (submissions, conferences).
- **Append-only audit log:** triggers refuse UPDATE and DELETE on `audit_logs`, and the application account has no
  UPDATE/DELETE privilege on it.
- **The other 12 triggers** keep rules the application could otherwise race on: no overlapping sessions in one room,
  no overlapping registration fee periods or session-chair bookings, presentation rules, locked reviews and decisions
  stay locked, allowed submission status transitions, and a status-history row for every submission insert/update.

## 3. Main tables by size (test copy, 10k users)

| Table | Rows | Data + indexes | Notes |
|---|---|---|---|
| audit_logs | 101k | 46 MB | every change; append-only |
| notifications | 101k | 43 MB | in-app messages |
| registrations | 7.9k | 17 MB | one active registration per person and conference (`registrations_one_active_uq`) |
| submissions | 3.3k | 7 MB | abstracts stored in the row; files in object storage |
| users | 9.5k | 4 MB | passwords as bcrypt hashes |

Files (papers, receipts, photos) are not stored in MySQL: the table holds a storage key, the bytes are in the S3-
compatible object store (private bucket; public images are served separately). There are no BLOB columns.

## 4. Access

| Account | Used by | Rights |
|---|---|---|
| `cms_local_app` | PHP application, worker, scheduler | SELECT/INSERT everywhere; UPDATE/DELETE on 70 of 71 tables (not the audit log); no DDL |
| `cms_local_owner` | schema work only | locked when not in use |
| `root` | backups, schema changes, administration from inside the container | all |
| `cms_scale_monitor` (test copy) | MySQL exporter for Grafana | PROCESS, REPLICATION CLIENT only: no access to data |

Connections: each PHP-FPM child holds at most two; 2 application replicas × 8 children plus worker, scheduler,
exporter and backup is about 38 of the 80 allowed (4 replicas about 70). Measured peak: 23 at 500 simultaneous users.

## 5. Around the database

- **Redis** caches a few public pages (`cache:` namespace) and holds shared rate-limit counters; if it stops, pages are
  read from MySQL and rate limits fall back to each server's memory.
- **E-mail** is queued in `email_logs` and sent by the worker (claimed with `FOR UPDATE SKIP LOCKED`, so several
  workers never send the same message); one-time links are removed from the log once sent.
- **Scheduler** (`php artisan schedule:work`) runs periodic jobs every minute to daily.
- **Backups**: `scripts/scalable.ps1 -Live backup` (daily task at 13:00) dumps the database and the file storage,
  restores the dump into a separate MySQL and proves it is identical (see the maintenance guide, section 6).
- **Monitoring** (optional profile): Prometheus + Grafana with five database panels (answering, connections used,
  reads from memory, lock waits and slow queries, sorts and temporary tables on disk).
