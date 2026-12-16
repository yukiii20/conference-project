-- Rollback of 2026-12-16_schema_changes.sql. Only the record of applied changes is lost (no application data); the
-- runner can still recognise every change from the structure. Run only after rolling back every later change.
SET NAMES utf8mb4;
DROP TABLE IF EXISTS schema_changes;
