-- Rollback of 2026-12-15_live_qa_polls.sql. Run before 2026-12-15_attendance.rollback.sql.
-- Destroys every poll, option and ballot, the highlight/answered-time values and the Q&A room settings.
-- PRECONDITION: no question may be 'pending' (the shorter enum cannot hold it). The first statement makes pending
-- questions 'hidden' (moderators can still see them), which is the closest earlier state; it is the only data change.
SET NAMES utf8mb4; -- literals in CHECK constraints and triggers must not depend on the client's character set
UPDATE session_questions SET status = 'hidden' WHERE status = 'pending';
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
