-- 2026-12-16: records which reviewed schema changes this database has, for scripts/db-changes.sh (version tracking,
-- applied-change detection, partial-run detection). Apply after 2026-12-08_log_indexes.sql and before the 2026-12-15
-- feature changes (order: database-schema/changes/MANIFEST). Only the administrative account writes here; the
-- application account gets no UPDATE or DELETE on this table. No other table changes. Rollback: .rollback.sql.
-- A row in state 'applying' or 'failed' means a change stopped part-way: MySQL commits every DDL statement on its own,
-- so the statements before the failure stay applied. `scripts/db-changes.sh status` shows which objects exist.
SET NAMES utf8mb4; -- literals in CHECK constraints must not depend on the client's character set
CREATE TABLE schema_changes (
  change_id varchar(100) NOT NULL COMMENT 'File name without .sql, e.g. 2026-12-15_attendance',
  file_sha256 char(64) NOT NULL COMMENT 'SHA-256 of the change file with carriage returns removed',
  status enum('applying','applied','failed','rolling_back','rolled_back') NOT NULL,
  started_at datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  finished_at datetime(3) DEFAULT NULL,
  applied_by varchar(288) NOT NULL COMMENT 'MySQL account that ran it',
  detail varchar(500) DEFAULT NULL COMMENT 'Error, or how an earlier change was recognised (adopted)',
  PRIMARY KEY (change_id),
  CONSTRAINT schema_changes_id_chk CHECK (regexp_like(change_id, _utf8mb4'^[0-9]{4}-[0-9]{2}-[0-9]{2}_[a-z0-9_]+$')),
  CONSTRAINT schema_changes_sha_chk CHECK (regexp_like(file_sha256, _utf8mb4'^[0-9a-f]{64}$'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Reviewed schema changes applied to this database (scripts/db-changes.sh)';
