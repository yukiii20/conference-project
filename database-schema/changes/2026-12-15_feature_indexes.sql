-- 2026-12-15: indexes for the conference-feature queries, chosen by measurement at 10,000 participants /
-- 100,000 attendance events / 100,000 poll responses / 100,000 certificates (CONFERENCE_FEATURES_DATABASE_REPORT.md).
-- Apply after 2026-12-15_live_qa_polls.sql. Online (INPLACE, LOCK=NONE); no data changes. Rollback: .rollback.sql.
-- Existing indexes are only EXTENDED (same leading columns, so every earlier query keeps its plan): a new index is
-- added first and the old one dropped in a second statement, because MySQL will not drop an index a foreign key
-- relies on before another usable index exists.
SET NAMES utf8mb4;

-- conference_attendance: every reader now filters voided_at IS NULL. Carrying voided_at (and the columns read)
-- in the index lets the dashboard, eligibility and list queries answer from the index without reading rows.
ALTER TABLE conference_attendance
  ADD INDEX conference_attendance_conf_day_live_idx (conference_id, attendance_date, voided_at, registration_id),
  ADD INDEX conference_attendance_registration_live_fk (registration_id, conference_id, voided_at, checked_in_at),
  ALGORITHM=INPLACE, LOCK=NONE;
ALTER TABLE conference_attendance
  DROP INDEX conference_attendance_conf_day_idx,
  DROP INDEX conference_attendance_registration_fk,
  ALGORITHM=INPLACE, LOCK=NONE;

-- session_attendance: per-session counts and per-person counts, both excluding voided rows.
ALTER TABLE session_attendance
  ADD INDEX session_attendance_session_live_fk (session_id, conference_id, voided_at),
  ADD INDEX session_attendance_registration_live_fk (registration_id, conference_id, voided_at),
  ADD INDEX session_attendance_conf_live_idx (conference_id, voided_at, registration_id),
  ALGORITHM=INPLACE, LOCK=NONE;
ALTER TABLE session_attendance
  DROP INDEX session_attendance_session_fk,
  DROP INDEX session_attendance_registration_fk,
  DROP INDEX session_attendance_conf_idx,
  ALGORITHM=INPLACE, LOCK=NONE;

ANALYZE TABLE conference_attendance, session_attendance;
