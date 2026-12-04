-- Lab database only: one large conference (e2e-conf) inside a busy platform.
SET SESSION cte_max_recursion_depth = 200000;
SET @c = (SELECT id FROM conferences WHERE slug='e2e-conf'), @o = (SELECT id FROM users WHERE email='e2e-convenor@example.com');
CREATE TEMPORARY TABLE seq (n INT PRIMARY KEY) AS WITH RECURSIVE s AS (SELECT 1 n UNION ALL SELECT n+1 FROM s WHERE n < 100000) SELECT n FROM s;
INSERT INTO users (id,email,full_name) SELECT UUID(), CONCAT('load-',n,'@example.com'), CONCAT('Load User ',n) FROM seq WHERE n <= 10000;
CREATE TEMPORARY TABLE lu (n INT PRIMARY KEY, id CHAR(36), email VARCHAR(254)) AS SELECT CAST(SUBSTRING_INDEX(SUBSTRING(email,6),'@',1) AS UNSIGNED) n, id, email FROM users WHERE email LIKE 'load-%@example.com';
INSERT INTO conferences (slug,code,name,start_date,end_date,status,country,timezone,social_links,created_by)
  SELECT CONCAT('load-conf-',n), CONCAT('LC',n), CONCAT('Load Conference ',n), DATE_ADD(CURDATE(), INTERVAL (n MOD 300)-150 DAY), DATE_ADD(CURDATE(), INTERVAL (n MOD 300)-148 DAY), 'published','NP','Asia/Kathmandu',JSON_OBJECT(),@o FROM seq WHERE n <= 300;
INSERT INTO conference_members (conference_id,user_id,role_code) SELECT @c,id,IF(n<=3000,'author','attendee') FROM lu WHERE n <= 8000;
INSERT INTO conference_tracks (conference_id,name) VALUES (@c,'Load Track');
SET @t = (SELECT id FROM conference_tracks WHERE conference_id=@c AND name='Load Track');
INSERT INTO submissions (id,conference_id,track_id,submission_code,title,abstract,status,created_by,submitted_at)
  SELECT UUID(),@c,@t,CONCAT('LOAD-',n),CONCAT('Load paper ',n),REPEAT('Synthetic abstract text. ',40),ELT(1+(n MOD 4),'submitted','under_review','accepted','rejected'),id,NOW(3) FROM lu WHERE n <= 3000;
INSERT INTO submission_authors (submission_id,user_id,author_order,full_name,email,is_corresponding)
  SELECT s.id,lu.id,1,CONCAT('Load User ',lu.n),lu.email,TRUE FROM submissions s JOIN lu ON lu.id=s.created_by WHERE s.submission_code LIKE 'LOAD-%';
INSERT INTO registration_categories (conference_id,code,name) VALUES (@c,'load','Load');
SET @g = (SELECT id FROM registration_categories WHERE conference_id=@c AND code='load');
INSERT INTO registrations (conference_id,user_id,category_id,registration_number,status,amount_due,currency,qr_token,confirmed_at)
  SELECT @c,id,@g,CONCAT('LOAD-R',n),IF(n MOD 5=0,'pending','confirmed'),0,'NPR',SHA1(id),IF(n MOD 5=0,NULL,NOW(3)) FROM lu WHERE n <= 8000;
INSERT INTO conference_attendance (conference_id,registration_id,user_id,attendance_date,method) SELECT @c,id,user_id,CURDATE(),'manual' FROM registrations WHERE conference_id=@c AND registration_number LIKE 'LOAD-R%' AND status='confirmed' LIMIT 5000;
INSERT INTO notifications (user_id,conference_id,type,title) SELECT lu.id,@c,'system','Load notification' FROM seq JOIN lu ON lu.n = 1+(seq.n MOD 10000);
INSERT INTO notifications (user_id,conference_id,type,title) SELECT @o,@c,'system','Load notification' FROM seq WHERE n <= 2000;
INSERT INTO email_logs (conference_id,recipient_email,template_key,subject,status,sent_at) SELECT @c,CONCAT('load-',1+(n MOD 10000),'@example.com'),'load_test','Load','sent',NOW(3) FROM seq WHERE n <= 50000;
INSERT INTO audit_logs (conference_id,actor_user_id,action,entity_type,entity_id) SELECT @c,@o,'load.test','conference',@c FROM seq;
ANALYZE TABLE users,conferences,submissions,submission_authors,registrations,notifications,email_logs,audit_logs,conference_members,conference_attendance;
