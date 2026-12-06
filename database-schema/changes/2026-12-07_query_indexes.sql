-- 2026-12-07: indexes justified by measured workloads (DATABASE_OPTIMIZATION_REPORT.md section 3).
-- Additive except for two duplicate indexes whose columns are the first columns of a composite foreign-key index.
-- Online on InnoDB (MySQL 8): reads and writes continue while each statement runs. No data is changed.
-- Rollback: 2026-12-07_query_indexes.rollback.sql
-- Apply only after a verified backup (DATABASE_MAINTENANCE_GUIDE.md "Applying a schema change").

-- Registrations list ("newest first", 50 per page): the page used to sort every registration of the conference
-- (8,001 rows: 6.1 ms per query under 8 clients); with this index it reads 50 entries (0.24-0.36 ms).
ALTER TABLE registrations
  ADD INDEX registrations_conf_registered_idx (conference_id, registered_at),
  ALGORITHM=INPLACE, LOCK=NONE;

-- Super Admin user list (ORDER BY created_at DESC LIMIT 50): full scan and sort of all users (1.1 ms with 10,000
-- users) became an index read (0.06-0.17 ms).
ALTER TABLE users
  ADD INDEX users_created_idx (created_at),
  ALGORITHM=INPLACE, LOCK=NONE;

-- Duplicates: (session_id) is the first column of agenda_items_session_fk (session_id, conference_id), and
-- (registration_id) of payments_registration_fk (registration_id, conference_id). Both foreign keys and all lookups
-- keep using the composite indexes (verified with EXPLAIN); removing them saves a little write work and space.
ALTER TABLE agenda_items DROP INDEX agenda_items_session_idx, ALGORITHM=INPLACE, LOCK=NONE;
ALTER TABLE payments DROP INDEX payments_registration_idx, ALGORITHM=INPLACE, LOCK=NONE;

ANALYZE TABLE registrations, users, agenda_items, payments;
