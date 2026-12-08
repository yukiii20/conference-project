-- 2026-12-08: indexes for the Super Admin audit log and the e-mail log, justified by the large-dataset test
-- (DATABASE_OPTIMIZATION_PROGRESS.md phase 12; logs/final-2026-12-06/db-scale-bench.csv).
-- Additive only. Online on InnoDB (MySQL 8): reads and writes continue while each statement runs. No data is changed.
-- Rollback: 2026-12-08_log_indexes.rollback.sql
-- Apply only after a verified backup (DATABASE_MAINTENANCE_GUIDE.md "Applying a schema change").
-- Measured with 1M audit rows and 200k e-mail rows (synthetic Scenario C); figures are MySQL's own EXPLAIN ANALYZE
-- times, the "before" figures the benchmark's per-call times. Inserting 100,000 audit rows took 1.6-3.6 s with or
-- without these indexes (no measurable difference).

-- Audit log filtered by date ("from"/"to", AdminAuditLog / ActivityLogService, ORDER BY occurred_at DESC LIMIT 50):
-- every entry was read and sorted. 36 ms at 100k rows, 273 ms at 1M rows; with the index 0.13 ms.
-- Audit log filtered by action (a.action = ? ORDER BY occurred_at DESC LIMIT 50): 21 ms at 100k rows, 205 ms at 1M;
-- with the index 0.34 ms.
ALTER TABLE audit_logs
  ADD INDEX audit_logs_time_idx (occurred_at),
  ADD INDEX audit_logs_action_time_idx (action, occurred_at),
  ALGORITHM=INPLACE, LOCK=NONE;

-- E-mail log, newest first (EmailLogService: ORDER BY queued_at DESC, id DESC LIMIT 50): every entry was sorted.
-- 20 ms at 50k rows, 68 ms at 200k rows; with the index 0.06 ms (the primary key id is part of every InnoDB index,
-- so the index also gives the id tie-break order).
ALTER TABLE email_logs
  ADD INDEX email_logs_queued_idx (queued_at),
  ALGORITHM=INPLACE, LOCK=NONE;

ANALYZE TABLE audit_logs, email_logs;
