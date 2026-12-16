-- 2026-12-15: certificate verification and lifecycle (CONFERENCE_FEATURES_PROGRESS.md phase 8).
-- Every existing certificate already has a unique 32-character random verification_token (192 bits, not sequential),
-- so NO backfill is needed and no issued certificate changes: existing rows get version 1, basis 'eligibility',
-- no evidence and no file hash (they were not recorded at the time; the verification page says so).
-- Rollback: 2026-12-15_certificates.rollback.sql.
SET NAMES utf8mb4; -- literals in CHECK constraints and triggers must not depend on the client's character set

-- New columns: INSTANT, no table rebuild. active_flag is VIRTUAL (computed, not stored).
ALTER TABLE certificates
  ADD COLUMN version smallint NOT NULL DEFAULT '1' COMMENT '1 = first issue; a reissue is the replaced version + 1',
  ADD COLUMN replaces_certificate_id char(36) DEFAULT NULL COMMENT 'The revoked certificate this one corrects',
  ADD COLUMN revoked_by char(36) DEFAULT NULL,
  ADD COLUMN issuance_basis enum('eligibility','manual_override') NOT NULL DEFAULT 'eligibility',
  ADD COLUMN eligibility_evidence json DEFAULT NULL COMMENT 'Snapshot of the rule checks or the override reason at issue',
  ADD COLUMN content_sha256 char(64) DEFAULT NULL COMMENT 'SHA-256 of the stored PDF; NULL for certificates issued before 2026-12-15',
  ADD COLUMN active_flag tinyint GENERATED ALWAYS AS (if(`status` = 'issued',1,NULL)) VIRTUAL,
  ALGORITHM=INSTANT;

-- Duplicate guard: previously one row per (conference, person, type, paper|session) whatever its status, so a
-- revoked certificate could never be corrected. Now: at most one *issued* certificate per key (NULLs do not
-- collide in a unique index), so revoked rows are kept and a corrected one can be issued. Both indexes exist
-- briefly in the same statement; online.
ALTER TABLE certificates
  ADD UNIQUE KEY certificates_one_active_uq (conference_id, recipient_user_id, certificate_type, dedupe_key, active_flag),
  ADD UNIQUE KEY certificates_replaces_uq (replaces_certificate_id),
  ADD KEY certificates_revoked_by_fk (revoked_by),
  DROP INDEX certificates_no_duplicates_uq,
  ALGORITHM=INPLACE, LOCK=NONE;

-- Foreign keys on the two new, all-NULL columns. With foreign_key_checks=0 MySQL adds them in place (no copy);
-- nothing can violate them because every value is NULL. Checks are switched back on at once.
SET SESSION foreign_key_checks = 0;
ALTER TABLE certificates
  ADD CONSTRAINT certificates_replaces_fk FOREIGN KEY (replaces_certificate_id) REFERENCES certificates (id),
  ADD CONSTRAINT certificates_revoked_by_fk FOREIGN KEY (revoked_by) REFERENCES users (id) ON DELETE SET NULL,
  ALGORITHM=INPLACE, LOCK=NONE;
SET SESSION foreign_key_checks = 1;

-- Lifecycle rules in the database (the application already follows them; these stop any other path):
-- a replacement corrects a REVOKED certificate of the same person, conference and purpose; a revoked certificate
-- never becomes valid again; certificate numbers and verification IDs never change.
DELIMITER ;;
CREATE TRIGGER certificates_lifecycle_bi BEFORE INSERT ON certificates FOR EACH ROW BEGIN
  IF NEW.replaces_certificate_id IS NOT NULL AND NOT EXISTS (
       SELECT 1 FROM certificates o WHERE o.id = NEW.replaces_certificate_id AND o.status = 'revoked'
         AND o.conference_id = NEW.conference_id AND o.recipient_user_id = NEW.recipient_user_id
         AND o.certificate_type = NEW.certificate_type AND o.submission_id <=> NEW.submission_id AND o.session_id <=> NEW.session_id) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A replacement must correct a revoked certificate of the same person, conference and purpose.';
  END IF;
END;;
CREATE TRIGGER certificates_lifecycle_bu BEFORE UPDATE ON certificates FOR EACH ROW BEGIN
  IF OLD.status = 'revoked' AND NEW.status <> 'revoked' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A revoked certificate cannot become valid again; issue a corrected one.';
  END IF;
  IF NEW.verification_token <> OLD.verification_token OR NEW.certificate_number <> OLD.certificate_number THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Certificate numbers and verification IDs never change.';
  END IF;
END;;
DELIMITER ;

ANALYZE TABLE certificates;
