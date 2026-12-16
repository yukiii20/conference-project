-- Rollback of 2026-12-15_attendance.sql (data-preserving). Run last (after the live_qa_polls rollback, which alters
-- session_live_settings). Requires 2026-12-15_archive.sql first whenever ticket history, corrections, session settings,
-- revoked/reissued tickets or voided check-ins exist (the guard enforces it). So that the previous application cannot
-- count or accept what was corrected: revoked tickets get a fresh random token (the old QR keeps failing; the holder
-- gets the new one from "My ticket"), and voided check-ins are removed after the archive holds their whole rows.
SET NAMES utf8mb4; -- literals in CHECK constraints and triggers must not depend on the client's character set
-- Data-preserving guard: refuses to run while feature data exists that 2026-12-15_archive.sql has not archived
-- (or that changed since). With no feature data (e.g. right after the forward migration) it passes.
DROP PROCEDURE IF EXISTS feature_rollback_guard;
DELIMITER ;;
CREATE PROCEDURE feature_rollback_guard(IN counts JSON)
BEGIN
  DECLARE total BIGINT DEFAULT 0;
  DECLARE archived INT DEFAULT 0;
  DECLARE mismatch INT DEFAULT 0;
  SELECT IFNULL(SUM(j.n), 0) INTO total FROM JSON_TABLE(counts, '$[*]' COLUMNS (t VARCHAR(64) PATH '$.t', n BIGINT PATH '$.n')) j;
  IF total > 0 THEN
    SELECT COUNT(*) INTO archived FROM information_schema.tables WHERE table_schema = 'conference_feature_archive' AND table_name = 'manifest';
    IF archived = 0 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Feature data exists: run 2026-12-15_archive.sql first (data-preserving rollback).';
    END IF;
    SELECT COUNT(*) INTO mismatch FROM JSON_TABLE(counts, '$[*]' COLUMNS (t VARCHAR(64) PATH '$.t', n BIGINT PATH '$.n')) j
      LEFT JOIN conference_feature_archive.manifest m ON m.table_name = j.t WHERE m.row_count IS NULL OR m.row_count <> j.n;
    IF mismatch > 0 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Feature data changed since it was archived: rename conference_feature_archive and run 2026-12-15_archive.sql again.';
    END IF;
  END IF;
END;;
DELIMITER ;
CALL feature_rollback_guard(JSON_ARRAY(JSON_OBJECT('t', 'attendance_ticket_events', 'n', (SELECT COUNT(*) FROM attendance_ticket_events)),
  JSON_OBJECT('t', 'attendance_corrections', 'n', (SELECT COUNT(*) FROM attendance_corrections)),
  JSON_OBJECT('t', 'session_live_settings', 'n', (SELECT COUNT(*) FROM session_live_settings)),
  JSON_OBJECT('t', 'registrations_ticket_state', 'n', (SELECT COUNT(*) FROM registrations WHERE ticket_revoked_at IS NOT NULL OR ticket_revoked_reason IS NOT NULL OR ticket_issued_at IS NOT NULL)),
  JSON_OBJECT('t', 'conference_attendance_voided', 'n', (SELECT COUNT(*) FROM conference_attendance WHERE voided_at IS NOT NULL)),
  JSON_OBJECT('t', 'session_attendance_voided', 'n', (SELECT COUNT(*) FROM session_attendance WHERE voided_at IS NOT NULL))));
DROP PROCEDURE feature_rollback_guard;
UPDATE registrations SET qr_token = LEFT(REPLACE(REPLACE(TO_BASE64(RANDOM_BYTES(36)), '+', '-'), '/', '_'), 48) WHERE ticket_revoked_at IS NOT NULL;
-- (The guard has checked that the archive holds exactly these rows.)
DELETE FROM conference_attendance WHERE voided_at IS NOT NULL;
DELETE FROM session_attendance WHERE voided_at IS NOT NULL;
DROP TABLE IF EXISTS session_live_settings;
DROP TABLE IF EXISTS attendance_corrections;
DROP TABLE IF EXISTS attendance_ticket_events;
ALTER TABLE session_attendance DROP COLUMN voided_at, ALGORITHM=INSTANT;
ALTER TABLE conference_attendance DROP COLUMN voided_at, ALGORITHM=INSTANT;
ALTER TABLE registrations DROP COLUMN ticket_revoked_at, DROP COLUMN ticket_revoked_reason, DROP COLUMN ticket_issued_at, ALGORITHM=INSTANT;
