-- Rollback of 2026-12-15_certificates.sql: restores the exact previous structure.
-- PRECONDITION: the old unique key cannot be restored while a revoked certificate and its reissue share a key.
-- This check lists such pairs; the rollback stops (duplicate-key error on certificates_no_duplicates_uq) if any exist,
-- and nothing is lost. Decide with the owner what to keep before rolling back after reissues have happened.
SET NAMES utf8mb4; -- literals in CHECK constraints and triggers must not depend on the client's character set
SELECT conference_id, recipient_user_id, certificate_type, dedupe_key, COUNT(*) AS rows_sharing_key
FROM certificates GROUP BY conference_id, recipient_user_id, certificate_type, dedupe_key HAVING COUNT(*) > 1;

ALTER TABLE certificates
  ADD UNIQUE KEY certificates_no_duplicates_uq (conference_id, recipient_user_id, certificate_type, dedupe_key),
  ALGORITHM=INPLACE, LOCK=NONE;
ALTER TABLE certificates DROP FOREIGN KEY certificates_replaces_fk, DROP FOREIGN KEY certificates_revoked_by_fk;
ALTER TABLE certificates
  DROP INDEX certificates_one_active_uq, DROP INDEX certificates_replaces_uq, DROP INDEX certificates_revoked_by_fk,
  ALGORITHM=INPLACE, LOCK=NONE;
ALTER TABLE certificates
  DROP COLUMN active_flag, DROP COLUMN content_sha256, DROP COLUMN eligibility_evidence, DROP COLUMN issuance_basis,
  DROP COLUMN revoked_by, DROP COLUMN replaces_certificate_id, DROP COLUMN version,
  ALGORITHM=INSTANT;
ANALYZE TABLE certificates;
