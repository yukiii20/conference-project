-- Synthetic scale data for the conference-feature database tests (lab only; every account @example.com).
-- Run on conference_cms_php_scale after the lab seed, feature-fixture.sql and the 2026-12-15 changes, with
-- @n = number of participants (1000 or 10000). Produces, for @n = 10000:
--   10,000 participants (users + registrations: 90 % confirmed) in feat-conf, 20 sessions in 20 rooms,
--   ~100,000 attendance events (≈ 30,000 conference-day check-ins + ≈ 70,000 session check-ins; 1 % voided),
--   6,000 questions and ≈ 60,000 question votes, 10 polls × 10,000 ballots = 100,000 poll responses,
--   100,000 certificates (10 conferences × 10,000 people; 2 % revoked).
-- For @n = 1000 every count is a tenth.
SET time_zone = '+00:00';
SET SESSION cte_max_recursion_depth = 1000000;
SET @conf = 'f0000000-0000-4000-8000-000000000001';
SET @pw = (SELECT password_hash FROM users WHERE email = 'e2e-author@example.com');
SET @staff = (SELECT id FROM users WHERE email = 'e2e-staff@example.com');
SET @cat1 = 'f0000000-0000-4000-8000-000000000021';
SET @cat2 = 'f0000000-0000-4000-8000-000000000022';
SET @today = DATE(UTC_TIMESTAMP() + INTERVAL 345 MINUTE);

-- Participants
INSERT INTO users (id, email, password_hash, email_verified_at, full_name)
WITH RECURSIVE s(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM s WHERE n < @n)
SELECT CONCAT('5ca1e000-0000-4000-8000-', LPAD(n, 12, '0')), CONCAT('scale-', n, '@example.com'), @pw, UTC_TIMESTAMP(3),
       CONCAT(ELT(1 + n % 8, 'Aarav', 'Bina', 'Chirag', 'Diya', 'Esha', 'Firoj', 'Gita', 'Hari'), ' Scale ', n) FROM s;
INSERT INTO registrations (id, conference_id, user_id, category_id, registration_number, status, amount_due, currency, qr_token, confirmed_at, registered_at)
SELECT CONCAT('5ca1e001-0000-4000-8000-', RIGHT(u.id, 12)), @conf, u.id, IF(CAST(RIGHT(u.id, 12) AS UNSIGNED) % 3 = 0, @cat2, @cat1),
       CONCAT('FEAT-S', RIGHT(u.id, 6)), IF(CAST(RIGHT(u.id, 12) AS UNSIGNED) % 10 = 0, 'pending', 'confirmed'), 0, 'NPR',
       LOWER(HEX(RANDOM_BYTES(24))), UTC_TIMESTAMP(3), UTC_TIMESTAMP(3) - INTERVAL CAST(RIGHT(u.id, 12) AS UNSIGNED) MINUTE
FROM users u WHERE u.id LIKE '5ca1e000-%';
INSERT INTO conference_members (conference_id, user_id, role_code, added_by) SELECT @conf, id, 'attendee', @staff FROM users WHERE id LIKE '5ca1e000-%';
UPDATE conference_counters SET current_value = current_value + @n WHERE conference_id = @conf AND counter_key = 'registration';

-- 20 sessions in 20 rooms, two days back to now
INSERT INTO rooms (id, conference_id, name)
WITH RECURSIVE s(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM s WHERE n < 20)
SELECT CONCAT('5ca1e002-0000-4000-8000-', LPAD(n, 12, '0')), @conf, CONCAT('Scale room ', n) FROM s;
INSERT INTO conference_sessions (id, conference_id, room_id, title, session_type, starts_at, ends_at, status)
WITH RECURSIVE s(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM s WHERE n < 20)
SELECT CONCAT('5ca1e003-0000-4000-8000-', LPAD(n, 12, '0')), @conf, CONCAT('5ca1e002-0000-4000-8000-', LPAD(n, 12, '0')),
       CONCAT('Scale session ', n), 'paper', UTC_TIMESTAMP(3) - INTERVAL (n * 2) HOUR, UTC_TIMESTAMP(3) - INTERVAL (n * 2) HOUR + INTERVAL 90 MINUTE, 'published' FROM s;

-- Attendance: confirmed people, up to 3 days (≈ 30 % of n × 3 days... see header), 1 % voided
INSERT INTO conference_attendance (conference_id, registration_id, user_id, attendance_date, method, checked_in_by, checked_in_at, voided_at)
SELECT @conf, r.id, r.user_id, @today - INTERVAL d.d DAY, 'qr', @staff, UTC_TIMESTAMP(3) - INTERVAL d.d DAY,
       IF(CAST(RIGHT(r.id, 12) AS UNSIGNED) % 100 = 7, UTC_TIMESTAMP(3), NULL)
FROM registrations r JOIN (SELECT 0 AS d UNION ALL SELECT 1 UNION ALL SELECT 2) d
WHERE r.id LIKE '5ca1e001-%' AND r.status = 'confirmed' AND (CAST(RIGHT(r.id, 12) AS UNSIGNED) + d.d) % 10 <> 3
  AND (d.d < 2 OR CAST(RIGHT(r.id, 12) AS UNSIGNED) % 4 <> 0) AND (d.d < 1 OR CAST(RIGHT(r.id, 12) AS UNSIGNED) % 5 <> 1);
INSERT INTO session_attendance (conference_id, session_id, user_id, registration_id, method, recorded_by, checked_in_at, voided_at)
SELECT @conf, s.id, r.user_id, r.id, 'qr', @staff, s.starts_at + INTERVAL 5 MINUTE, IF(CAST(RIGHT(r.id, 12) AS UNSIGNED) % 100 = 11, UTC_TIMESTAMP(3), NULL)
FROM registrations r JOIN conference_sessions s ON s.id LIKE '5ca1e003-%'
WHERE r.id LIKE '5ca1e001-%' AND r.status = 'confirmed'
  AND (CAST(RIGHT(r.id, 12) AS UNSIGNED) * 7 + CAST(RIGHT(s.id, 12) AS UNSIGNED) * 13) % 20 < 9;

-- Questions (300 per session) and votes (~10 per question)
INSERT INTO session_questions (id, conference_id, session_id, user_id, body, is_anonymous, status, vote_count, is_highlighted, created_at)
WITH RECURSIVE s(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM s WHERE n < 300 * 20 * @n / 10000)
SELECT CONCAT('5ca1e004-0000-4000-8000-', LPAD(n, 12, '0')), @conf, CONCAT('5ca1e003-0000-4000-8000-', LPAD(1 + n % 20, 12, '0')),
       CONCAT('5ca1e000-0000-4000-8000-', LPAD(1 + (n * 37) % @n, 12, '0')), CONCAT('Synthetic scale question ', n, '?'), n % 4 = 0,
       ELT(1 + n % 10, 'visible', 'visible', 'visible', 'visible', 'answered', 'answered', 'hidden', 'pending', 'visible', 'deleted'), 0, n % 97 = 0,
       UTC_TIMESTAMP(3) - INTERVAL n SECOND FROM s;
INSERT IGNORE INTO session_question_votes (question_id, user_id)
SELECT q.id, CONCAT('5ca1e000-0000-4000-8000-', LPAD(1 + (CAST(RIGHT(q.id, 12) AS UNSIGNED) * 11 + k.k * 131) % @n, 12, '0'))
FROM session_questions q JOIN (WITH RECURSIVE s(k) AS (SELECT 1 UNION ALL SELECT k + 1 FROM s WHERE k < 10) SELECT k FROM s) k
WHERE q.id LIKE '5ca1e004-%' AND q.status IN ('visible', 'answered');
UPDATE session_questions q JOIN (SELECT question_id, COUNT(*) c FROM session_question_votes GROUP BY question_id) v ON v.question_id = q.id SET q.vote_count = v.c;

-- Polls: 10 polls (in sessions 1..10) × 4 options; every participant votes once while open; then closed (one stays open)
INSERT INTO session_polls (id, conference_id, session_id, question, results_visibility, status, opened_at)
WITH RECURSIVE s(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM s WHERE n < 10)
SELECT CONCAT('5ca1e005-0000-4000-8000-', LPAD(n, 12, '0')), @conf, CONCAT('5ca1e003-0000-4000-8000-', LPAD(n, 12, '0')), CONCAT('Scale poll ', n, '?'), 'live', 'draft', NULL FROM s;
INSERT INTO session_poll_options (id, poll_id, label, position)
SELECT CONCAT('5ca1e006-0000-4000-', LPAD(RIGHT(p.id, 4), 4, '0'), '-', LPAD(o.o, 12, '0')), p.id, CONCAT('Option ', o.o), o.o
FROM session_polls p JOIN (SELECT 1 o UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4) o WHERE p.id LIKE '5ca1e005-%';
UPDATE session_polls SET status = 'open', opened_at = UTC_TIMESTAMP(3) - INTERVAL 1 HOUR WHERE id LIKE '5ca1e005-%';
INSERT INTO session_poll_ballots (poll_id, user_id) SELECT p.id, u.id FROM session_polls p JOIN users u ON u.id LIKE '5ca1e000-%' WHERE p.id LIKE '5ca1e005-%';
INSERT INTO session_poll_votes (poll_id, user_id, option_id)
-- (from polls x users, not from the ballots table: the vote triggers update ballots, which MySQL forbids reading in the same statement)
SELECT p.id, u.id, CONCAT('5ca1e006-0000-4000-', LPAD(RIGHT(p.id, 4), 4, '0'), '-', LPAD(1 + (CAST(RIGHT(u.id, 12) AS UNSIGNED) * 7 + CAST(RIGHT(p.id, 12) AS UNSIGNED)) % 4, 12, '0'))
FROM session_polls p JOIN users u ON u.id LIKE '5ca1e000-%' WHERE p.id LIKE '5ca1e005-%';
UPDATE session_polls SET status = 'closed', closed_at = UTC_TIMESTAMP(3) WHERE id LIKE '5ca1e005-%' AND id <> '5ca1e005-0000-4000-8000-000000000001';

-- Certificates: 10 conferences × n people (participation), 2 % revoked
INSERT INTO conferences (id, slug, code, name, timezone, start_date, end_date, status)
WITH RECURSIVE s(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM s WHERE n < 10)
SELECT CONCAT('5ca1e007-0000-4000-8000-', LPAD(n, 12, '0')), CONCAT('scale-conf-', n), CONCAT('SC', n), CONCAT('Scale Conference ', n), 'Asia/Kathmandu', @today - INTERVAL 30 DAY, @today - INTERVAL 28 DAY, 'completed' FROM s;
INSERT INTO certificates (id, conference_id, recipient_user_id, recipient_name, certificate_type, certificate_number, verification_token, issued_by, issued_at, status, revoked_at, revoked_reason, content_sha256, eligibility_evidence)
SELECT UUID(), c.id, u.id, u.full_name, 'participation', CONCAT(c.code, '-C', RIGHT(u.id, 6)),
       REPLACE(REPLACE(LEFT(TO_BASE64(RANDOM_BYTES(24)), 32), '+', '-'), '/', '_'), @staff, UTC_TIMESTAMP(3) - INTERVAL 20 DAY,
       IF(CAST(RIGHT(u.id, 12) AS UNSIGNED) % 50 = 0, 'revoked', 'issued'), IF(CAST(RIGHT(u.id, 12) AS UNSIGNED) % 50 = 0, UTC_TIMESTAMP(3), NULL),
       IF(CAST(RIGHT(u.id, 12) AS UNSIGNED) % 50 = 0, 'Synthetic revocation', NULL), SHA2(u.id, 256), JSON_OBJECT('rule', 'participation')
FROM conferences c JOIN users u ON u.id LIKE '5ca1e000-%' WHERE c.id LIKE '5ca1e007-%';
ANALYZE TABLE users, registrations, conference_attendance, session_attendance, session_questions, session_question_votes,
  session_polls, session_poll_options, session_poll_ballots, session_poll_votes, certificates, conference_sessions;
