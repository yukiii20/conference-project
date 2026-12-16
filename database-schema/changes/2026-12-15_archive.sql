-- Data-preserving step BEFORE any rollback of the 2026-12-15 changes (run as root, with the new application
-- version stopped or rolled back, after a verified backup). Copies every row and value that only the new structures
-- hold into the separate database conference_feature_archive. CREATE DATABASE fails if an archive already exists,
-- so an earlier archive is never overwritten (rename it first if a second archive is needed).
-- The rollback files refuse to run while feature data exists that this archive does not match.
-- The daily backup dumps only the application database: dump the archive too, e.g.
--   mysqldump --single-transaction conference_feature_archive | gzip > feature-archive-<date>.sql.gz
SET NAMES utf8mb4;
CREATE DATABASE conference_feature_archive CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;

CREATE TABLE conference_feature_archive.attendance_ticket_events AS SELECT * FROM attendance_ticket_events;
CREATE TABLE conference_feature_archive.attendance_corrections AS SELECT * FROM attendance_corrections;
CREATE TABLE conference_feature_archive.session_live_settings AS SELECT * FROM session_live_settings;
CREATE TABLE conference_feature_archive.session_polls AS SELECT * FROM session_polls;
CREATE TABLE conference_feature_archive.session_poll_options AS SELECT * FROM session_poll_options;
CREATE TABLE conference_feature_archive.session_poll_ballots AS SELECT * FROM session_poll_ballots;
CREATE TABLE conference_feature_archive.session_poll_votes AS SELECT * FROM session_poll_votes;
-- New columns of existing tables (only rows where they differ from the default).
CREATE TABLE conference_feature_archive.registrations_ticket_state AS
  SELECT id, conference_id, user_id, ticket_revoked_at, ticket_revoked_reason, ticket_issued_at FROM registrations
  WHERE ticket_revoked_at IS NOT NULL OR ticket_revoked_reason IS NOT NULL OR ticket_issued_at IS NOT NULL;
CREATE TABLE conference_feature_archive.conference_attendance_voided AS SELECT * FROM conference_attendance WHERE voided_at IS NOT NULL;
CREATE TABLE conference_feature_archive.session_attendance_voided AS SELECT * FROM session_attendance WHERE voided_at IS NOT NULL;
CREATE TABLE conference_feature_archive.certificates_lifecycle AS
  SELECT id, conference_id, recipient_user_id, certificate_number, version, replaces_certificate_id, revoked_by, issuance_basis,
         eligibility_evidence, content_sha256 FROM certificates
  WHERE version <> 1 OR replaces_certificate_id IS NOT NULL OR revoked_by IS NOT NULL OR issuance_basis <> 'eligibility'
     OR eligibility_evidence IS NOT NULL OR content_sha256 IS NOT NULL;
-- Whole rows of revoked certificates that were replaced: the previous schema allows one row per person and purpose.
CREATE TABLE conference_feature_archive.certificates_superseded AS
  SELECT o.* FROM certificates o WHERE o.status = 'revoked' AND EXISTS (SELECT 1 FROM certificates n WHERE n.replaces_certificate_id = o.id);
CREATE TABLE conference_feature_archive.session_questions_state AS
  SELECT id, conference_id, session_id, status, is_highlighted, answered_at FROM session_questions
  WHERE status = 'pending' OR is_highlighted <> 0 OR answered_at IS NOT NULL;

CREATE TABLE conference_feature_archive.manifest (
  table_name varchar(64) NOT NULL PRIMARY KEY, row_count bigint NOT NULL, archived_at datetime(3) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
INSERT INTO conference_feature_archive.manifest (table_name, row_count, archived_at)
SELECT 'attendance_ticket_events', COUNT(*), UTC_TIMESTAMP(3) FROM conference_feature_archive.attendance_ticket_events UNION ALL
SELECT 'attendance_corrections', COUNT(*), UTC_TIMESTAMP(3) FROM conference_feature_archive.attendance_corrections UNION ALL
SELECT 'session_live_settings', COUNT(*), UTC_TIMESTAMP(3) FROM conference_feature_archive.session_live_settings UNION ALL
SELECT 'session_polls', COUNT(*), UTC_TIMESTAMP(3) FROM conference_feature_archive.session_polls UNION ALL
SELECT 'session_poll_options', COUNT(*), UTC_TIMESTAMP(3) FROM conference_feature_archive.session_poll_options UNION ALL
SELECT 'session_poll_ballots', COUNT(*), UTC_TIMESTAMP(3) FROM conference_feature_archive.session_poll_ballots UNION ALL
SELECT 'session_poll_votes', COUNT(*), UTC_TIMESTAMP(3) FROM conference_feature_archive.session_poll_votes UNION ALL
SELECT 'registrations_ticket_state', COUNT(*), UTC_TIMESTAMP(3) FROM conference_feature_archive.registrations_ticket_state UNION ALL
SELECT 'conference_attendance_voided', COUNT(*), UTC_TIMESTAMP(3) FROM conference_feature_archive.conference_attendance_voided UNION ALL
SELECT 'session_attendance_voided', COUNT(*), UTC_TIMESTAMP(3) FROM conference_feature_archive.session_attendance_voided UNION ALL
SELECT 'certificates_lifecycle', COUNT(*), UTC_TIMESTAMP(3) FROM conference_feature_archive.certificates_lifecycle UNION ALL
SELECT 'certificates_superseded', COUNT(*), UTC_TIMESTAMP(3) FROM conference_feature_archive.certificates_superseded UNION ALL
SELECT 'session_questions_state', COUNT(*), UTC_TIMESTAMP(3) FROM conference_feature_archive.session_questions_state;
SELECT table_name, row_count FROM conference_feature_archive.manifest ORDER BY table_name;
