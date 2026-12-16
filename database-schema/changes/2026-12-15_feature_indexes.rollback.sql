-- Rollback of 2026-12-15_feature_indexes.sql: restores the previous index set exactly (same names and columns).
-- Online; no data changes. Run before the other 2026-12-15 rollbacks.
SET NAMES utf8mb4;
ALTER TABLE conference_attendance
  ADD INDEX conference_attendance_conf_day_idx (conference_id, attendance_date),
  ADD INDEX conference_attendance_registration_fk (registration_id, conference_id),
  ALGORITHM=INPLACE, LOCK=NONE;
ALTER TABLE conference_attendance
  DROP INDEX conference_attendance_conf_day_live_idx,
  DROP INDEX conference_attendance_registration_live_fk,
  ALGORITHM=INPLACE, LOCK=NONE;
ALTER TABLE session_attendance
  ADD INDEX session_attendance_session_fk (session_id, conference_id),
  ADD INDEX session_attendance_registration_fk (registration_id, conference_id),
  ADD INDEX session_attendance_conf_idx (conference_id),
  ALGORITHM=INPLACE, LOCK=NONE;
ALTER TABLE session_attendance
  DROP INDEX session_attendance_session_live_fk,
  DROP INDEX session_attendance_registration_live_fk,
  DROP INDEX session_attendance_conf_live_idx,
  ALGORITHM=INPLACE, LOCK=NONE;
ANALYZE TABLE conference_attendance, session_attendance;
