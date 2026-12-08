-- Rollback of 2026-12-08_log_indexes.sql: restores the exact previous index set. Online; no data is changed.
ALTER TABLE audit_logs DROP INDEX audit_logs_time_idx, DROP INDEX audit_logs_action_time_idx, ALGORITHM=INPLACE, LOCK=NONE;
ALTER TABLE email_logs DROP INDEX email_logs_queued_idx, ALGORITHM=INPLACE, LOCK=NONE;
ANALYZE TABLE audit_logs, email_logs;
