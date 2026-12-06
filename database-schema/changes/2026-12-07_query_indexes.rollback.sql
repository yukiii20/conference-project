-- Rollback of 2026-12-07_query_indexes.sql: restores the exact previous index set. Online; no data is changed.
ALTER TABLE registrations DROP INDEX registrations_conf_registered_idx, ALGORITHM=INPLACE, LOCK=NONE;
ALTER TABLE users DROP INDEX users_created_idx, ALGORITHM=INPLACE, LOCK=NONE;
ALTER TABLE agenda_items ADD INDEX agenda_items_session_idx (session_id), ALGORITHM=INPLACE, LOCK=NONE;
ALTER TABLE payments ADD INDEX payments_registration_idx (registration_id), ALGORITHM=INPLACE, LOCK=NONE;
ANALYZE TABLE registrations, users, agenda_items, payments;
