-- 2026-12-15: QR attendance extensions (CONFERENCE_FEATURES_PROGRESS.md phase 1).
-- Additive only: two new tables, nullable columns on three existing tables. No existing row is changed.
-- Rollback: 2026-12-15_attendance.rollback.sql (drops only what this file adds).
-- Apply only after a verified backup (DATABASE_MAINTENANCE_GUIDE.md "Applying a schema change"), then the grants in
-- 2026-12-15_conference_features.grants.sql. Order: attendance, certificates, live_qa_polls.
SET NAMES utf8mb4; -- literals in CHECK constraints and triggers must not depend on the client's character set

-- Ticket state. qr_token stays the only scannable secret. A revoked ticket keeps its token so a scan can say
-- "revoked" instead of "unknown"; reissuing replaces the token and clears these columns.
ALTER TABLE registrations
  ADD COLUMN ticket_revoked_at datetime(3) DEFAULT NULL COMMENT 'Set while the QR ticket is revoked; cleared by a reissue',
  ADD COLUMN ticket_revoked_reason varchar(500) DEFAULT NULL,
  ADD COLUMN ticket_issued_at datetime(3) DEFAULT NULL COMMENT 'When the current qr_token was reissued; NULL = original token',
  ALGORITHM=INSTANT;

-- Corrections never delete attendance (the application account has no DELETE there): a wrong check-in is voided,
-- and every count ignores voided rows. A later genuine check-in revives the row.
ALTER TABLE conference_attendance
  ADD COLUMN voided_at datetime(3) DEFAULT NULL COMMENT 'Set by an audited correction; voided rows are not attendance',
  ALGORITHM=INSTANT;
ALTER TABLE session_attendance
  ADD COLUMN voided_at datetime(3) DEFAULT NULL COMMENT 'Set by an audited correction; voided rows are not attendance',
  ALGORITHM=INSTANT;

-- History of ticket revocations and reissues. old_token_sha256 is the SHA-256 of a retired token (never the token
-- itself), so a scan of an old printout is reported as "replaced" rather than "not recognised".
CREATE TABLE attendance_ticket_events (
  id char(36) NOT NULL DEFAULT (uuid()),
  conference_id char(36) NOT NULL,
  registration_id char(36) NOT NULL,
  event enum('revoked','reissued') NOT NULL,
  old_token_sha256 char(64) DEFAULT NULL,
  reason varchar(500) NOT NULL,
  actor_user_id char(36) DEFAULT NULL,
  created_at datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  UNIQUE KEY attendance_ticket_events_old_token_uq (old_token_sha256),
  KEY attendance_ticket_events_registration_idx (registration_id, created_at),
  KEY attendance_ticket_events_conf_idx (conference_id, created_at),
  KEY attendance_ticket_events_actor_fk (actor_user_id),
  CONSTRAINT attendance_ticket_events_registration_fk FOREIGN KEY (registration_id, conference_id) REFERENCES registrations (id, conference_id),
  CONSTRAINT attendance_ticket_events_actor_fk FOREIGN KEY (actor_user_id) REFERENCES users (id) ON DELETE SET NULL,
  CONSTRAINT attendance_ticket_events_reason_chk CHECK (char_length(trim(reason)) between 3 and 500),
  CONSTRAINT attendance_ticket_events_token_chk CHECK (event <> 'reissued' OR old_token_sha256 IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Ticket revocations and reissues; tokens only as SHA-256';

-- Every manual attendance change, with its mandatory reason. 'add' records attendance that was missed;
-- 'remove' voids a wrong check-in. The attendance rows themselves carry the result.
CREATE TABLE attendance_corrections (
  id char(36) NOT NULL DEFAULT (uuid()),
  conference_id char(36) NOT NULL,
  registration_id char(36) NOT NULL,
  scope enum('conference','session') NOT NULL,
  session_id char(36) DEFAULT NULL,
  attendance_date date DEFAULT NULL,
  action enum('add','remove') NOT NULL,
  reason varchar(500) NOT NULL,
  corrected_by char(36) DEFAULT NULL,
  created_at datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  KEY attendance_corrections_conf_idx (conference_id, created_at),
  KEY attendance_corrections_registration_fk (registration_id, conference_id),
  KEY attendance_corrections_session_fk (session_id, conference_id),
  KEY attendance_corrections_actor_fk (corrected_by),
  CONSTRAINT attendance_corrections_registration_fk FOREIGN KEY (registration_id, conference_id) REFERENCES registrations (id, conference_id),
  CONSTRAINT attendance_corrections_session_fk FOREIGN KEY (session_id, conference_id) REFERENCES conference_sessions (id, conference_id) ON DELETE CASCADE,
  CONSTRAINT attendance_corrections_actor_fk FOREIGN KEY (corrected_by) REFERENCES users (id) ON DELETE SET NULL,
  CONSTRAINT attendance_corrections_reason_chk CHECK (char_length(trim(reason)) between 3 and 500),
  CONSTRAINT attendance_corrections_scope_chk CHECK (
    (scope = 'conference' AND attendance_date IS NOT NULL AND session_id IS NULL)
    OR (scope = 'session' AND session_id IS NOT NULL AND attendance_date IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Audited manual attendance changes';

-- Per-session live settings. No row = previous behaviour (conference switch, no time window, not mandatory).
-- Q&A columns are added by 2026-12-15_live_qa_polls.sql.
CREATE TABLE session_live_settings (
  session_id char(36) NOT NULL,
  conference_id char(36) NOT NULL,
  attendance_enabled tinyint(1) DEFAULT NULL COMMENT 'NULL = follow conference_settings.session_attendance_enabled',
  checkin_window_enforced tinyint(1) NOT NULL DEFAULT '0',
  checkin_opens_minutes_before smallint NOT NULL DEFAULT '30',
  checkin_closes_minutes_after smallint NOT NULL DEFAULT '30',
  required_for_certificate tinyint(1) NOT NULL DEFAULT '0',
  updated_by char(36) DEFAULT NULL,
  created_at datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  updated_at datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (session_id),
  KEY session_live_settings_conf_fk (session_id, conference_id),
  KEY session_live_settings_conf_idx (conference_id),
  KEY session_live_settings_actor_fk (updated_by),
  CONSTRAINT session_live_settings_session_fk FOREIGN KEY (session_id, conference_id) REFERENCES conference_sessions (id, conference_id) ON DELETE CASCADE,
  CONSTRAINT session_live_settings_actor_fk FOREIGN KEY (updated_by) REFERENCES users (id) ON DELETE SET NULL,
  CONSTRAINT session_live_settings_window_chk CHECK (checkin_opens_minutes_before between 0 and 1440 AND checkin_closes_minutes_after between 0 and 1440)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Per-session attendance (and Q&A) settings';
