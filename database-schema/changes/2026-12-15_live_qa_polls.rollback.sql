-- Rollback of 2026-12-15_live_qa_polls.sql (data-preserving). Run after 2026-12-15_feature_indexes.rollback.sql and
-- before 2026-12-15_certificates.rollback.sql. Requires 2026-12-15_archive.sql first whenever polls, Q&A settings or
-- question states exist (the guard below enforces it). Pending questions become 'hidden' (moderators still see them):
-- the previous status list has no 'pending'; their earlier state is in the archive.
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
CALL feature_rollback_guard(JSON_ARRAY(JSON_OBJECT('t', 'session_polls', 'n', (SELECT COUNT(*) FROM session_polls)),
  JSON_OBJECT('t', 'session_poll_options', 'n', (SELECT COUNT(*) FROM session_poll_options)),
  JSON_OBJECT('t', 'session_poll_ballots', 'n', (SELECT COUNT(*) FROM session_poll_ballots)),
  JSON_OBJECT('t', 'session_poll_votes', 'n', (SELECT COUNT(*) FROM session_poll_votes)),
  JSON_OBJECT('t', 'session_live_settings', 'n', (SELECT COUNT(*) FROM session_live_settings)),
  JSON_OBJECT('t', 'session_questions_state', 'n', (SELECT COUNT(*) FROM session_questions WHERE status = 'pending' OR is_highlighted <> 0 OR answered_at IS NOT NULL))));
DROP PROCEDURE feature_rollback_guard;
UPDATE session_questions SET status = 'hidden' WHERE status = 'pending';
DROP TRIGGER IF EXISTS session_questions_bu;
DROP TRIGGER IF EXISTS session_poll_votes_ad;
DROP TRIGGER IF EXISTS session_poll_votes_ai;
DROP TRIGGER IF EXISTS session_poll_votes_bi;
DROP TRIGGER IF EXISTS session_polls_bu;
DROP TRIGGER IF EXISTS session_poll_options_bd;
DROP TRIGGER IF EXISTS session_poll_options_bu;
DROP TRIGGER IF EXISTS session_poll_options_bi;
DROP TABLE IF EXISTS session_poll_votes;
DROP TABLE IF EXISTS session_poll_ballots;
DROP TABLE IF EXISTS session_poll_options;
DROP TABLE IF EXISTS session_polls;
ALTER TABLE session_live_settings DROP COLUMN qa_premoderation, DROP COLUMN qa_state, ALGORITHM=INSTANT;
ALTER TABLE session_questions DROP COLUMN answered_at, DROP COLUMN is_highlighted, ALGORITHM=INSTANT;
ALTER TABLE session_questions
  MODIFY COLUMN status enum('visible','answered','hidden','deleted') NOT NULL DEFAULT 'visible',
  ALGORITHM=COPY;
