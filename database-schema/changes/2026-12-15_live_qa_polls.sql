-- 2026-12-15: live Q&A moderation and session polls (CONFERENCE_FEATURES_PROGRESS.md phases 13 and 16).
-- Requires 2026-12-15_attendance.sql (session_live_settings). Additive only; existing questions keep their status.
-- Rollback: 2026-12-15_live_qa_polls.rollback.sql.
SET NAMES utf8mb4; -- literals in CHECK constraints and triggers must not depend on the client's character set

-- Q&A: 'pending' (appended to the enum, so existing values keep their stored numbers; INSTANT) is used only when a
-- session turns on moderation before display. Highlight and answered time are new, nullable/default columns.
ALTER TABLE session_questions
  MODIFY COLUMN status enum('visible','answered','hidden','deleted','pending') NOT NULL DEFAULT 'visible',
  ADD COLUMN is_highlighted tinyint(1) NOT NULL DEFAULT '0',
  ADD COLUMN answered_at datetime(3) DEFAULT NULL,
  ALGORITHM=INSTANT;

-- Q&A room state per session. 'scheduled' = previous behaviour (open from the session start until
-- qa_minutes_after_end after its end); 'open' / 'closed' = a moderator's explicit choice.
ALTER TABLE session_live_settings
  ADD COLUMN qa_state enum('scheduled','open','closed') NOT NULL DEFAULT 'scheduled',
  ADD COLUMN qa_premoderation tinyint(1) NOT NULL DEFAULT '0' COMMENT 'New questions wait for approval before anyone else sees them',
  ALGORITHM=INSTANT;

CREATE TABLE session_polls (
  id char(36) NOT NULL DEFAULT (uuid()),
  conference_id char(36) NOT NULL,
  session_id char(36) NOT NULL,
  question varchar(300) NOT NULL,
  allow_multiple tinyint(1) NOT NULL DEFAULT '0',
  max_choices smallint DEFAULT NULL COMMENT 'Multiple choice only; NULL = any number of options',
  allow_vote_change tinyint(1) NOT NULL DEFAULT '0',
  results_visibility enum('live','after_close','hidden') NOT NULL DEFAULT 'after_close',
  status enum('draft','open','closed') NOT NULL DEFAULT 'draft',
  opened_at datetime(3) DEFAULT NULL,
  closed_at datetime(3) DEFAULT NULL,
  created_by char(36) DEFAULT NULL,
  created_at datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  updated_at datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  KEY session_polls_session_fk (session_id, conference_id, status, created_at),
  KEY session_polls_creator_fk (created_by),
  CONSTRAINT session_polls_session_fk FOREIGN KEY (session_id, conference_id) REFERENCES conference_sessions (id, conference_id) ON DELETE CASCADE,
  CONSTRAINT session_polls_creator_fk FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL,
  CONSTRAINT session_polls_question_chk CHECK (char_length(trim(question)) between 3 and 300),
  CONSTRAINT session_polls_choices_chk CHECK (max_choices IS NULL OR (allow_multiple = 1 AND max_choices between 2 and 20)),
  CONSTRAINT session_polls_opened_chk CHECK (status = 'draft' OR opened_at IS NOT NULL),
  CONSTRAINT session_polls_closed_chk CHECK (status <> 'closed' OR (closed_at IS NOT NULL AND closed_at >= opened_at))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Live polls in a session; draft -> open -> closed, never reopened';

CREATE TABLE session_poll_options (
  id char(36) NOT NULL DEFAULT (uuid()),
  poll_id char(36) NOT NULL,
  label varchar(200) NOT NULL,
  position smallint NOT NULL,
  created_at datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  UNIQUE KEY session_poll_options_id_poll_uq (id, poll_id),
  UNIQUE KEY session_poll_options_position_uq (poll_id, position),
  CONSTRAINT session_poll_options_poll_fk FOREIGN KEY (poll_id) REFERENCES session_polls (id) ON DELETE CASCADE,
  CONSTRAINT session_poll_options_label_chk CHECK (char_length(trim(label)) between 1 and 200),
  CONSTRAINT session_poll_options_position_chk CHECK (position between 1 and 20)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- One ballot per person per poll (the primary key is the duplicate-vote guard); its rows in session_poll_votes are
-- the chosen options. Individual ballots are never returned by the API: only per-option totals.
CREATE TABLE session_poll_ballots (
  poll_id char(36) NOT NULL,
  user_id char(36) NOT NULL,
  choices smallint NOT NULL DEFAULT '0' COMMENT 'Number of options on this ballot (kept by the vote triggers)',
  submitted_at datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  updated_at datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (poll_id, user_id),
  KEY session_poll_ballots_user_idx (user_id),
  CONSTRAINT session_poll_ballots_poll_fk FOREIGN KEY (poll_id) REFERENCES session_polls (id) ON DELETE CASCADE,
  CONSTRAINT session_poll_ballots_user_fk FOREIGN KEY (user_id) REFERENCES users (id),
  CONSTRAINT session_poll_ballots_choices_chk CHECK (choices between 0 and 20)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='One ballot per person per poll';

CREATE TABLE session_poll_votes (
  poll_id char(36) NOT NULL,
  user_id char(36) NOT NULL,
  option_id char(36) NOT NULL,
  created_at datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (poll_id, user_id, option_id),
  KEY session_poll_votes_option_fk (option_id, poll_id), -- also serves the per-option tally (measured: a separate (poll_id, option_id) index was not faster)
  CONSTRAINT session_poll_votes_ballot_fk FOREIGN KEY (poll_id, user_id) REFERENCES session_poll_ballots (poll_id, user_id) ON DELETE CASCADE,
  CONSTRAINT session_poll_votes_option_fk FOREIGN KEY (option_id, poll_id) REFERENCES session_poll_options (id, poll_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Options chosen on a ballot; the option must belong to the same poll';

-- Database-level rules, independent of the application code. (Foreign-key cascades do not fire triggers, so
-- deleting a whole draft poll still works.) The application takes the locks that make these checks race-free:
-- poll row FOR SHARE, then the ballot row.
DELIMITER ;;
CREATE TRIGGER session_poll_options_bi BEFORE INSERT ON session_poll_options FOR EACH ROW BEGIN
  IF (SELECT status FROM session_polls WHERE id = NEW.poll_id) <> 'draft' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Answer options cannot change after the poll has been opened.';
  END IF;
END;;
CREATE TRIGGER session_poll_options_bu BEFORE UPDATE ON session_poll_options FOR EACH ROW BEGIN
  IF (SELECT status FROM session_polls WHERE id = OLD.poll_id) <> 'draft' OR NEW.poll_id <> OLD.poll_id THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Answer options cannot change after the poll has been opened.';
  END IF;
END;;
CREATE TRIGGER session_poll_options_bd BEFORE DELETE ON session_poll_options FOR EACH ROW BEGIN
  IF (SELECT status FROM session_polls WHERE id = OLD.poll_id) <> 'draft' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Answer options cannot change after the poll has been opened.';
  END IF;
END;;
CREATE TRIGGER session_polls_bu BEFORE UPDATE ON session_polls FOR EACH ROW BEGIN
  IF OLD.status <> 'draft' AND (NEW.question <> OLD.question OR NEW.allow_multiple <> OLD.allow_multiple
       OR NOT (NEW.max_choices <=> OLD.max_choices) OR NEW.session_id <> OLD.session_id OR NEW.conference_id <> OLD.conference_id) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A poll cannot be edited after it has been opened.';
  END IF;
  IF (OLD.status = 'closed' AND NEW.status <> 'closed') OR (OLD.status = 'open' AND NEW.status = 'draft') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A poll cannot go back to an earlier state.';
  END IF;
END;;
-- Vote rules read only rows this transaction already holds (the poll row it locked FOR SHARE and its own ballot row,
-- by primary key): no range read of session_poll_votes, so concurrent voters take no gap locks on each other
-- (measured: the earlier range check deadlocked neighbouring voters under 250 concurrent users).
CREATE TRIGGER session_poll_votes_bi BEFORE INSERT ON session_poll_votes FOR EACH ROW BEGIN
  DECLARE v_status VARCHAR(10);
  DECLARE v_multiple TINYINT;
  DECLARE v_max SMALLINT;
  DECLARE v_choices SMALLINT;
  SELECT status, allow_multiple, max_choices INTO v_status, v_multiple, v_max FROM session_polls WHERE id = NEW.poll_id;
  IF v_status <> 'open' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This poll is not open for voting.';
  END IF;
  SELECT choices INTO v_choices FROM session_poll_ballots WHERE poll_id = NEW.poll_id AND user_id = NEW.user_id;
  IF v_multiple = 0 AND v_choices >= 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This poll allows one answer only.';
  END IF;
  IF v_max IS NOT NULL AND v_choices >= v_max THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Too many answers chosen for this poll.';
  END IF;
END;;
CREATE TRIGGER session_poll_votes_ai AFTER INSERT ON session_poll_votes FOR EACH ROW BEGIN
  UPDATE session_poll_ballots SET choices = choices + 1 WHERE poll_id = NEW.poll_id AND user_id = NEW.user_id;
END;;
CREATE TRIGGER session_poll_votes_ad AFTER DELETE ON session_poll_votes FOR EACH ROW BEGIN
  UPDATE session_poll_ballots SET choices = choices - 1 WHERE poll_id = OLD.poll_id AND user_id = OLD.user_id;
END;;
-- A deleted question stays deleted; a question never moves to another session, conference or person.
CREATE TRIGGER session_questions_bu BEFORE UPDATE ON session_questions FOR EACH ROW BEGIN
  IF OLD.status = 'deleted' AND NEW.status <> 'deleted' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A deleted question cannot be restored.';
  END IF;
  IF NEW.session_id <> OLD.session_id OR NEW.conference_id <> OLD.conference_id OR NEW.user_id <> OLD.user_id THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A question cannot move to another session or person.';
  END IF;
END;;
DELIMITER ;
