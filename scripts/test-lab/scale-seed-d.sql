-- Scenario D growth (SYNTHETIC ONLY; the throwaway, network-less database already grown by scale-seed-c.sql; never the
-- operational one). Adds 50,000 users (about 100k in total), 99,912 registrations for them in the 184 scale conferences
-- (about 300k in total; 1,586 per scale conference), 100,000 sessions with a mix of live, expired and revoked rows, and
-- 20,000 e-mail rows of which 2,000 failed, to measure the queries named in FINAL_DATABASE_ENGINEERING_REPORT.md §9.
-- Every foreign key, unique key, check constraint and trigger stays enabled. Prepared 2026-12-20; NOT YET RUN.
SET SESSION cte_max_recursion_depth = 1000000;
DROP TEMPORARY TABLE IF EXISTS seq;
CREATE TEMPORARY TABLE seq (n INT PRIMARY KEY) AS
  WITH RECURSIVE s AS (SELECT 1 n UNION ALL SELECT n + 1 FROM s WHERE n < 100000) SELECT n FROM s;

-- 50,000 users (scale-d-*), created over the last two years.
INSERT INTO users (id, email, full_name, created_at)
  SELECT UUID(), CONCAT('scale-d-', n, '@example.com'), CONCAT('Scale D User ', n), NOW(3) - INTERVAL (n MOD 730) DAY - INTERVAL (n MOD 1440) MINUTE
  FROM seq WHERE n <= 50000;
DROP TEMPORARY TABLE IF EXISTS sd;
CREATE TEMPORARY TABLE sd (n INT PRIMARY KEY, id CHAR(36)) AS
  SELECT ROW_NUMBER() OVER (ORDER BY id) n, id FROM users WHERE email LIKE 'scale-d-%@example.com';
SET @dusers = (SELECT COUNT(*) FROM sd);

DROP TEMPORARY TABLE IF EXISTS sc;
CREATE TEMPORARY TABLE sc (k INT PRIMARY KEY, id CHAR(36), code VARCHAR(20), category_id CHAR(36)) AS
  SELECT CAST(SUBSTRING(c.slug, 12) AS UNSIGNED) k, c.id, c.code,
         (SELECT g.id FROM registration_categories g WHERE g.conference_id = c.id LIMIT 1) category_id
  FROM conferences c WHERE c.slug LIKE 'scale-conf-%';

-- 543 more registrations per scale conference, numbered after C's 1,043; only new users, distinct per conference.
INSERT INTO registrations (conference_id, user_id, category_id, registration_number, status, amount_due, currency, qr_token, confirmed_at, registered_at)
  SELECT sc.id, sd.id, sc.category_id, CONCAT(sc.code, '-R', LPAD(1043 + seq.n, 4, '0')),
         IF(seq.n MOD 5 = 0, 'pending', 'confirmed'), 0, 'NPR', SHA1(CONCAT('d-', sc.k, '-', seq.n)),
         IF(seq.n MOD 5 = 0, NULL, NOW(3) - INTERVAL seq.n MINUTE), NOW(3) - INTERVAL (seq.n * 5 + sc.k) MINUTE
  FROM sc JOIN seq ON seq.n <= 543 JOIN sd ON sd.n = 1 + ((sc.k * 543 + seq.n) MOD @dusers);

-- 100,000 sign-in sessions: 70 % live, 20 % expired, 10 % revoked (the daily SessionCleanup deletes the last two).
SET @conf = (SELECT id FROM sc ORDER BY k LIMIT 1);
INSERT INTO auth_sessions (user_id, token_hash, conference_id, expires_at, revoked_at, last_seen_at, created_at)
  SELECT sd.id, SHA2(CONCAT('scale-d-session-', seq.n), 256), @conf,
         IF(seq.n MOD 10 IN (1, 2), NOW(3) - INTERVAL (seq.n MOD 30) DAY, NOW(3) + INTERVAL 7 DAY),
         IF(seq.n MOD 10 = 3, NOW(3) - INTERVAL 1 DAY, NULL),
         NOW(3) - INTERVAL (seq.n MOD 600) MINUTE, NOW(3) - INTERVAL (seq.n MOD 30) DAY
  FROM seq JOIN sd ON sd.n = 1 + (seq.n MOD @dusers);

-- 20,000 e-mail rows: 18,000 sent, 2,000 finally failed (attempts = 5), so the worker's claim query sees history.
INSERT INTO email_logs (conference_id, recipient_email, template_key, subject, status, attempts, queued_at, sent_at, error_message)
  SELECT sc.id, CONCAT('scale-d-', seq.n, '@example.com'), 'registration_confirmation', 'Scale D test',
         IF(seq.n MOD 10 = 0, 'failed', 'sent'), IF(seq.n MOD 10 = 0, 5, 1),
         NOW(3) - INTERVAL (seq.n * 2) MINUTE, IF(seq.n MOD 10 = 0, NULL, NOW(3) - INTERVAL (seq.n * 2) MINUTE + INTERVAL 2 SECOND),
         IF(seq.n MOD 10 = 0, 'Synthetic permanent failure', NULL)
  FROM seq JOIN sc ON sc.k = 1 + (seq.n MOD 184) WHERE seq.n <= 20000;

ANALYZE TABLE users, registrations, auth_sessions, email_logs;
