-- Rollback of 2026-12-15_certificates.sql (data-preserving): restores the exact previous structure.
-- Requires 2026-12-15_archive.sql first whenever lifecycle data exists (the guard enforces it). The previous schema
-- allows one certificate per person and purpose, so revoked certificates that were REPLACED are removed from the table
-- after the archive holds their whole rows (archive table certificates_superseded); every other certificate stays.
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
CALL feature_rollback_guard(JSON_ARRAY(JSON_OBJECT('t', 'certificates_lifecycle', 'n', (SELECT COUNT(*) FROM certificates WHERE version <> 1 OR replaces_certificate_id IS NOT NULL OR revoked_by IS NOT NULL OR issuance_basis <> 'eligibility' OR eligibility_evidence IS NOT NULL OR content_sha256 IS NOT NULL)),
  JSON_OBJECT('t', 'certificates_superseded', 'n', (SELECT COUNT(*) FROM certificates o WHERE o.status = 'revoked' AND EXISTS (SELECT 1 FROM certificates n WHERE n.replaces_certificate_id = o.id)))));
DROP PROCEDURE feature_rollback_guard;
DROP TRIGGER IF EXISTS certificates_lifecycle_bu;
DROP TRIGGER IF EXISTS certificates_lifecycle_bi;
ALTER TABLE certificates DROP FOREIGN KEY certificates_replaces_fk, DROP FOREIGN KEY certificates_revoked_by_fk;
-- (The guard has checked that the archive holds exactly these rows. DISTINCT materialises the id list first.)
DELETE o FROM certificates o JOIN (SELECT DISTINCT replaces_certificate_id AS id FROM certificates WHERE replaces_certificate_id IS NOT NULL) n ON n.id = o.id WHERE o.status = 'revoked';
ALTER TABLE certificates
  ADD UNIQUE KEY certificates_no_duplicates_uq (conference_id, recipient_user_id, certificate_type, dedupe_key),
  ALGORITHM=INPLACE, LOCK=NONE;
ALTER TABLE certificates
  DROP INDEX certificates_one_active_uq, DROP INDEX certificates_replaces_uq, DROP INDEX certificates_revoked_by_fk,
  ALGORITHM=INPLACE, LOCK=NONE;
ALTER TABLE certificates
  DROP COLUMN active_flag, DROP COLUMN content_sha256, DROP COLUMN eligibility_evidence, DROP COLUMN issuance_basis,
  DROP COLUMN revoked_by, DROP COLUMN replaces_certificate_id, DROP COLUMN version,
  ALGORITHM=INSTANT;
ANALYZE TABLE certificates;
