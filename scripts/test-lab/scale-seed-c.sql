-- Scenario C growth (SYNTHETIC ONLY; throwaway database restored from the test copy, never the operational one).
-- Grows the load-seeded test copy (10k users, 316 conferences, 8k registrations, 3.2k submissions, 100k audit rows)
-- to about 50k users, 500 conferences, 200k registrations, 50k submissions and 1M audit rows, plus 150k e-mail log
-- rows. Every foreign key, unique key, check constraint and trigger stays enabled. Dates are spread over two years.
SET SESSION cte_max_recursion_depth = 1000000;
SET @o = (SELECT id FROM users WHERE email = 'e2e-convenor@example.com');
DROP TEMPORARY TABLE IF EXISTS seq;
CREATE TEMPORARY TABLE seq (n INT PRIMARY KEY) AS
  WITH RECURSIVE s AS (SELECT 1 n UNION ALL SELECT n + 1 FROM s WHERE n < 300000) SELECT n FROM s;

-- 40,000 users, created over the last two years.
INSERT INTO users (id, email, full_name, created_at)
  SELECT UUID(), CONCAT('scale-', n, '@example.com'), CONCAT('Scale User ', n), NOW(3) - INTERVAL (n MOD 730) DAY - INTERVAL (n MOD 1440) MINUTE
  FROM seq WHERE n <= 40000;
DROP TEMPORARY TABLE IF EXISTS su;
CREATE TEMPORARY TABLE su (n INT PRIMARY KEY, id CHAR(36)) AS
  SELECT ROW_NUMBER() OVER (ORDER BY id) n, id FROM users;
SET @users = (SELECT COUNT(*) FROM su);

-- 184 conferences (500 in total), each with one track and one registration category.
INSERT INTO conferences (slug, code, name, start_date, end_date, status, country, timezone, social_links, created_by)
  SELECT CONCAT('scale-conf-', n), CONCAT('SC', n), CONCAT('Scale Conference ', n),
         CURDATE() + INTERVAL (n MOD 400) - 200 DAY, CURDATE() + INTERVAL (n MOD 400) - 198 DAY,
         'published', 'NP', 'Asia/Kathmandu', JSON_OBJECT(), @o
  FROM seq WHERE n <= 184;
DROP TEMPORARY TABLE IF EXISTS sc;
CREATE TEMPORARY TABLE sc (k INT PRIMARY KEY, id CHAR(36), code VARCHAR(20)) AS
  SELECT CAST(SUBSTRING(slug, 12) AS UNSIGNED) k, id, code FROM conferences WHERE slug LIKE 'scale-conf-%';
INSERT INTO conference_tracks (conference_id, name) SELECT id, 'Scale Track' FROM sc;
INSERT INTO registration_categories (conference_id, code, name) SELECT id, 'general', 'General' FROM sc;
ALTER TABLE sc ADD COLUMN track_id CHAR(36), ADD COLUMN category_id CHAR(36);
UPDATE sc SET track_id = (SELECT t.id FROM conference_tracks t WHERE t.conference_id = sc.id LIMIT 1),
              category_id = (SELECT g.id FROM registration_categories g WHERE g.conference_id = sc.id LIMIT 1);

-- 191,912 registrations: 1,043 distinct people per conference (200k in total).
INSERT INTO registrations (conference_id, user_id, category_id, registration_number, status, amount_due, currency, qr_token, confirmed_at, registered_at)
  SELECT sc.id, su.id, sc.category_id, CONCAT(sc.code, '-R', LPAD(seq.n, 4, '0')),
         IF(seq.n MOD 5 = 0, 'pending', 'confirmed'), 0, 'NPR', SHA1(CONCAT(sc.k, '-', seq.n)),
         IF(seq.n MOD 5 = 0, NULL, NOW(3) - INTERVAL seq.n MINUTE), NOW(3) - INTERVAL (seq.n * 7 + sc.k) MINUTE
  FROM sc JOIN seq ON seq.n <= 1043 JOIN su ON su.n = 1 + ((sc.k * 1043 + seq.n) MOD @users);

-- 46,736 submissions: 254 per conference (50k in total). The AFTER INSERT trigger records each one's history.
INSERT INTO submissions (id, conference_id, track_id, submission_code, title, abstract, status, created_by, submitted_at)
  SELECT UUID(), sc.id, sc.track_id, CONCAT(sc.code, '-', seq.n), CONCAT('Scale paper ', sc.k, '-', seq.n),
         REPEAT('Synthetic abstract text. ', 40), ELT(1 + (seq.n MOD 4), 'submitted', 'under_review', 'accepted', 'rejected'),
         su.id, NOW(3) - INTERVAL seq.n HOUR
  FROM sc JOIN seq ON seq.n <= 254 JOIN su ON su.n = 1 + ((sc.k * 254 + seq.n * 13) MOD @users);

-- 900,000 audit entries over the last year, spread over conferences, actors and actions (three batches).
INSERT INTO audit_logs (conference_id, actor_user_id, action, entity_type, entity_id, occurred_at)
  SELECT sc.id, su.id, ELT(1 + (seq.n MOD 6), 'registration.create', 'submission.update', 'review.submit', 'member.add', 'conference.update', 'payment.record'),
         'registrations', su.id, NOW(3) - INTERVAL (seq.n + 0) MINUTE
  FROM seq JOIN sc ON sc.k = 1 + (seq.n MOD 184) JOIN su ON su.n = 1 + ((seq.n * 7) MOD @users);
INSERT INTO audit_logs (conference_id, actor_user_id, action, entity_type, entity_id, occurred_at)
  SELECT sc.id, su.id, ELT(1 + (seq.n MOD 6), 'registration.create', 'submission.update', 'review.submit', 'member.add', 'conference.update', 'payment.record'),
         'submissions', su.id, NOW(3) - INTERVAL (seq.n + 300000) MINUTE
  FROM seq JOIN sc ON sc.k = 1 + ((seq.n + 7) MOD 184) JOIN su ON su.n = 1 + ((seq.n * 11) MOD @users);
INSERT INTO audit_logs (conference_id, actor_user_id, action, entity_type, entity_id, occurred_at)
  SELECT sc.id, su.id, ELT(1 + (seq.n MOD 6), 'registration.create', 'submission.update', 'review.submit', 'member.add', 'conference.update', 'payment.record'),
         'users', su.id, NOW(3) - INTERVAL (seq.n + 600000) MINUTE
  FROM seq JOIN sc ON sc.k = 1 + ((seq.n + 13) MOD 184) JOIN su ON su.n = 1 + ((seq.n * 17) MOD @users);

-- 150,000 sent e-mails over the last year (no e-mail is ever delivered: this database has no network).
INSERT INTO email_logs (conference_id, recipient_email, template_key, subject, status, queued_at, sent_at)
  SELECT sc.id, CONCAT('scale-', seq.n, '@example.com'), 'registration_confirmation', 'Scale test', 'sent',
         NOW(3) - INTERVAL (seq.n * 3) MINUTE, NOW(3) - INTERVAL (seq.n * 3) MINUTE + INTERVAL 2 SECOND
  FROM seq JOIN sc ON sc.k = 1 + (seq.n MOD 184) WHERE seq.n <= 150000;

ANALYZE TABLE users, conferences, registrations, submissions, audit_logs, email_logs, conference_tracks, registration_categories;
