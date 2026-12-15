-- Synthetic data for the conference-feature tests (lab databases only; every account is @example.com, password the
-- same as the e2e seed's). Two conferences around today (Asia/Kathmandu), so cross-conference rules can be tested.
-- Fixed ids: f0000000-0000-4000-8000-0000000000NN. Loaded by scripts/test-lab/feature-api.mjs and feature-migrations.sh.
SET time_zone = '+00:00'; -- the application stores UTC; so must the fixture
SET @pw = (SELECT password_hash FROM users WHERE email = 'e2e-author@example.com');
SET @today = DATE(UTC_TIMESTAMP() + INTERVAL 345 MINUTE);
SET @convenor = (SELECT id FROM users WHERE email = 'e2e-convenor@example.com');
SET @staff = (SELECT id FROM users WHERE email = 'e2e-staff@example.com');
SET @chair = (SELECT id FROM users WHERE email = 'e2e-chair@example.com');
SET @manager = (SELECT id FROM users WHERE email = 'e2e-manager@example.com');

INSERT INTO conferences (id, slug, code, name, short_name, timezone, start_date, end_date, status, published_at, created_by) VALUES
 ('f0000000-0000-4000-8000-000000000001', 'feat-conf', 'FEAT', 'Feature Test Conference 2026', 'FTC', 'Asia/Kathmandu', @today - INTERVAL 1 DAY, @today + INTERVAL 2 DAY, 'ongoing', UTC_TIMESTAMP(3), @convenor),
 ('f0000000-0000-4000-8000-000000000002', 'feat-other', 'FOTH', 'Other Feature Conference 2026', 'OTH', 'Asia/Kathmandu', @today - INTERVAL 1 DAY, @today + INTERVAL 2 DAY, 'ongoing', UTC_TIMESTAMP(3), @manager);
INSERT INTO conference_settings (conference_id, registration_requires_payment, session_attendance_enabled) VALUES
 ('f0000000-0000-4000-8000-000000000001', 0, 1), ('f0000000-0000-4000-8000-000000000002', 0, 1);

INSERT INTO users (id, email, password_hash, email_verified_at, full_name) VALUES
 ('f0000000-0000-4000-8000-000000000011', 'feat-a1@example.com', @pw, UTC_TIMESTAMP(3), 'Asha Attendee'),
 ('f0000000-0000-4000-8000-000000000012', 'feat-a2@example.com', @pw, UTC_TIMESTAMP(3), 'Bikash Attendee'),
 ('f0000000-0000-4000-8000-000000000013', 'feat-a3@example.com', @pw, UTC_TIMESTAMP(3), 'Chandra Attendee'),
 ('f0000000-0000-4000-8000-000000000014', 'feat-a4@example.com', @pw, UTC_TIMESTAMP(3), 'Deepa Attendee'),
 ('f0000000-0000-4000-8000-000000000015', 'feat-a5@example.com', @pw, UTC_TIMESTAMP(3), 'Eshan Pending'),
 ('f0000000-0000-4000-8000-000000000016', 'feat-o1@example.com', @pw, UTC_TIMESTAMP(3), 'Other Conference Attendee'),
 ('f0000000-0000-4000-8000-000000000017', 'feat-x1@example.com', @pw, UTC_TIMESTAMP(3), '=HYPERLINK("http://example.com","x")');

INSERT INTO conference_members (conference_id, user_id, role_code, added_by) VALUES
 ('f0000000-0000-4000-8000-000000000001', @convenor, 'convenor', @convenor),
 ('f0000000-0000-4000-8000-000000000001', @staff, 'staff', @convenor),
 ('f0000000-0000-4000-8000-000000000001', @chair, 'session_chair', @convenor),
 ('f0000000-0000-4000-8000-000000000002', @manager, 'convenor', @manager),
 ('f0000000-0000-4000-8000-000000000001', 'f0000000-0000-4000-8000-000000000011', 'attendee', @convenor),
 ('f0000000-0000-4000-8000-000000000001', 'f0000000-0000-4000-8000-000000000012', 'attendee', @convenor),
 ('f0000000-0000-4000-8000-000000000001', 'f0000000-0000-4000-8000-000000000013', 'attendee', @convenor),
 ('f0000000-0000-4000-8000-000000000001', 'f0000000-0000-4000-8000-000000000014', 'attendee', @convenor),
 ('f0000000-0000-4000-8000-000000000001', 'f0000000-0000-4000-8000-000000000015', 'attendee', @convenor),
 ('f0000000-0000-4000-8000-000000000001', 'f0000000-0000-4000-8000-000000000017', 'attendee', @convenor),
 ('f0000000-0000-4000-8000-000000000002', 'f0000000-0000-4000-8000-000000000016', 'attendee', @manager);

INSERT INTO registration_categories (id, conference_id, code, name) VALUES
 ('f0000000-0000-4000-8000-000000000021', 'f0000000-0000-4000-8000-000000000001', 'student', 'Student'),
 ('f0000000-0000-4000-8000-000000000022', 'f0000000-0000-4000-8000-000000000001', 'professional', 'Professional'),
 ('f0000000-0000-4000-8000-000000000023', 'f0000000-0000-4000-8000-000000000002', 'general', 'General');

INSERT INTO registrations (id, conference_id, user_id, category_id, registration_number, status, amount_due, currency, qr_token, confirmed_at) VALUES
 ('f0000000-0000-4000-8000-000000000031', 'f0000000-0000-4000-8000-000000000001', 'f0000000-0000-4000-8000-000000000011', 'f0000000-0000-4000-8000-000000000021', 'FEAT-R0001', 'confirmed', 0, 'NPR', LOWER(HEX(RANDOM_BYTES(24))), UTC_TIMESTAMP(3)),
 ('f0000000-0000-4000-8000-000000000032', 'f0000000-0000-4000-8000-000000000001', 'f0000000-0000-4000-8000-000000000012', 'f0000000-0000-4000-8000-000000000021', 'FEAT-R0002', 'confirmed', 0, 'NPR', LOWER(HEX(RANDOM_BYTES(24))), UTC_TIMESTAMP(3)),
 ('f0000000-0000-4000-8000-000000000033', 'f0000000-0000-4000-8000-000000000001', 'f0000000-0000-4000-8000-000000000013', 'f0000000-0000-4000-8000-000000000022', 'FEAT-R0003', 'confirmed', 0, 'NPR', LOWER(HEX(RANDOM_BYTES(24))), UTC_TIMESTAMP(3)),
 ('f0000000-0000-4000-8000-000000000034', 'f0000000-0000-4000-8000-000000000001', 'f0000000-0000-4000-8000-000000000014', 'f0000000-0000-4000-8000-000000000022', 'FEAT-R0004', 'confirmed', 0, 'NPR', LOWER(HEX(RANDOM_BYTES(24))), UTC_TIMESTAMP(3)),
 ('f0000000-0000-4000-8000-000000000035', 'f0000000-0000-4000-8000-000000000001', 'f0000000-0000-4000-8000-000000000015', 'f0000000-0000-4000-8000-000000000021', 'FEAT-R0005', 'pending',   0, 'NPR', LOWER(HEX(RANDOM_BYTES(24))), NULL),
 ('f0000000-0000-4000-8000-000000000037', 'f0000000-0000-4000-8000-000000000001', 'f0000000-0000-4000-8000-000000000017', 'f0000000-0000-4000-8000-000000000022', 'FEAT-R0007', 'confirmed', 0, 'NPR', LOWER(HEX(RANDOM_BYTES(24))), UTC_TIMESTAMP(3)),
 ('f0000000-0000-4000-8000-000000000036', 'f0000000-0000-4000-8000-000000000002', 'f0000000-0000-4000-8000-000000000016', 'f0000000-0000-4000-8000-000000000023', 'FOTH-R0001', 'confirmed', 0, 'NPR', LOWER(HEX(RANDOM_BYTES(24))), UTC_TIMESTAMP(3));

INSERT INTO rooms (id, conference_id, name) VALUES
 ('f0000000-0000-4000-8000-000000000041', 'f0000000-0000-4000-8000-000000000001', 'Hall A'),
 ('f0000000-0000-4000-8000-000000000042', 'f0000000-0000-4000-8000-000000000002', 'Other Hall');
-- S1 live now, S2 tomorrow, S3 yesterday (Hall A); S4 live now in the other conference.
INSERT INTO conference_sessions (id, conference_id, room_id, title, session_type, starts_at, ends_at, status) VALUES
 ('f0000000-0000-4000-8000-000000000051', 'f0000000-0000-4000-8000-000000000001', 'f0000000-0000-4000-8000-000000000041', 'Live Session on Testing', 'paper', UTC_TIMESTAMP(3) - INTERVAL 30 MINUTE, UTC_TIMESTAMP(3) + INTERVAL 90 MINUTE, 'published'),
 ('f0000000-0000-4000-8000-000000000052', 'f0000000-0000-4000-8000-000000000001', 'f0000000-0000-4000-8000-000000000041', 'Tomorrow Keynote', 'keynote', UTC_TIMESTAMP(3) + INTERVAL 1 DAY, UTC_TIMESTAMP(3) + INTERVAL 1 DAY + INTERVAL 1 HOUR, 'published'),
 ('f0000000-0000-4000-8000-000000000053', 'f0000000-0000-4000-8000-000000000001', 'f0000000-0000-4000-8000-000000000041', 'Yesterday Workshop', 'workshop', UTC_TIMESTAMP(3) - INTERVAL 1 DAY, UTC_TIMESTAMP(3) - INTERVAL 1 DAY + INTERVAL 1 HOUR, 'published'),
 ('f0000000-0000-4000-8000-000000000054', 'f0000000-0000-4000-8000-000000000002', 'f0000000-0000-4000-8000-000000000042', 'Other Live Session', 'paper', UTC_TIMESTAMP(3) - INTERVAL 30 MINUTE, UTC_TIMESTAMP(3) + INTERVAL 90 MINUTE, 'published');
INSERT INTO session_chairs (session_id, user_id) VALUES ('f0000000-0000-4000-8000-000000000051', @chair);

-- Historical rows that must survive the migrations unchanged.
INSERT INTO conference_attendance (conference_id, registration_id, user_id, attendance_date, method, checked_in_by, checked_in_at) VALUES
 ('f0000000-0000-4000-8000-000000000001', 'f0000000-0000-4000-8000-000000000031', 'f0000000-0000-4000-8000-000000000011', @today - INTERVAL 1 DAY, 'qr', @staff, UTC_TIMESTAMP(3) - INTERVAL 1 DAY);
INSERT INTO session_attendance (conference_id, session_id, user_id, registration_id, method, recorded_by) VALUES
 ('f0000000-0000-4000-8000-000000000001', 'f0000000-0000-4000-8000-000000000053', 'f0000000-0000-4000-8000-000000000011', 'f0000000-0000-4000-8000-000000000031', 'qr', @staff);
INSERT INTO certificates (id, conference_id, recipient_user_id, recipient_name, certificate_type, certificate_number, verification_token, issued_by, issued_at) VALUES
 ('f0000000-0000-4000-8000-000000000061', 'f0000000-0000-4000-8000-000000000001', @staff, 'E2E Staff', 'staff', 'FEAT-C0001', LOWER(HEX(RANDOM_BYTES(16))), @convenor, UTC_TIMESTAMP(3) - INTERVAL 2 HOUR);
INSERT INTO conference_counters (conference_id, counter_key, current_value) VALUES ('f0000000-0000-4000-8000-000000000001', 'certificate', 1), ('f0000000-0000-4000-8000-000000000001', 'registration', 7);
INSERT INTO session_questions (id, conference_id, session_id, user_id, body, status, vote_count) VALUES
 ('f0000000-0000-4000-8000-000000000071', 'f0000000-0000-4000-8000-000000000001', 'f0000000-0000-4000-8000-000000000051', 'f0000000-0000-4000-8000-000000000012', 'A question asked before the migration?', 'visible', 0);
-- Registration window open (needed for the end-to-end demonstration's real sign-up and registration).
INSERT INTO conference_deadlines (conference_id, deadline_type, opens_at, closes_at) VALUES
 ('f0000000-0000-4000-8000-000000000001', 'registration', UTC_TIMESTAMP(3) - INTERVAL 10 DAY, UTC_TIMESTAMP(3) + INTERVAL 2 DAY);
