-- Rollback of 2026-12-15_attendance.sql. Run after rolling back 2026-12-15_live_qa_polls.sql (which alters
-- session_live_settings). Destroys the data held only by the new structures: ticket history, correction records,
-- session settings, revocation state and the voided flags. Export them first if they matter
-- (CONFERENCE_FEATURES_ARCHITECTURE.md "Rollback"). A voided attendance row becomes ordinary attendance again.
SET NAMES utf8mb4; -- literals in CHECK constraints and triggers must not depend on the client's character set
DROP TABLE IF EXISTS session_live_settings;
DROP TABLE IF EXISTS attendance_corrections;
DROP TABLE IF EXISTS attendance_ticket_events;
ALTER TABLE session_attendance DROP COLUMN voided_at, ALGORITHM=INSTANT;
ALTER TABLE conference_attendance DROP COLUMN voided_at, ALGORITHM=INSTANT;
ALTER TABLE registrations DROP COLUMN ticket_revoked_at, DROP COLUMN ticket_revoked_reason, DROP COLUMN ticket_issued_at, ALGORITHM=INSTANT;
