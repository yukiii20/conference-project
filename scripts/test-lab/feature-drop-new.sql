-- Lab only: removes the tables added by the 2026-12-15 and 2026-12-16 changes, which a restore of an older dump leaves behind,
-- so the changes can be applied again (scripts/test-lab/contract.mjs and lab.sh restore_db with LAB_SCHEMA_CHANGES).
SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS session_poll_votes, session_poll_ballots, session_poll_options, session_polls,
  session_live_settings, attendance_corrections, attendance_ticket_events,
  -- 2026-12-16_schema_changes (tracking table): without this, re-applying it failed and the later changes never ran.
  schema_changes;
SET FOREIGN_KEY_CHECKS = 1;
