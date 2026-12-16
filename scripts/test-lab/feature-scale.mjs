// Database scale measurements for the conference features (lab MySQL on 127.0.0.1:3399 only).
//   node scripts/test-lab/feature-scale.mjs build <participants> [extra.sql ...]   lab seed + fixture + changes (+ extra) + synthetic data
//   node scripts/test-lab/feature-scale.mjs measure <label>                         EXPLAIN ANALYZE, rows read, sizes, write cost
// Results: %LOCALAPPDATA%\ConferenceCMS\test-lab\feature-scale\<label>.json and .md. Synthetic data only.
import { spawnSync } from 'node:child_process'
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import path from 'node:path'

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..')
const LAB = (process.env.LOCALAPPDATA ?? '') + '/ConferenceCMS/test-lab'
const MYSQL = 'C:/Program Files/MySQL/MySQL Server 8.0/bin/mysql.exe'
const DB = 'conference_cms_php_scale'
const OUT = LAB + '/feature-scale'
mkdirSync(OUT, { recursive: true })

function mysql(input, db = DB, args = []) {
  const r = spawnSync(MYSQL, ['--no-defaults', '-uroot', '--skip-password', '-h127.0.0.1', '-P3399', '--default-character-set=utf8mb4', '-N', '-B', ...args, ...(db ? [db] : [])], { input, encoding: 'utf8', maxBuffer: 256 * 1024 * 1024 })
  if (r.status !== 0) throw new Error(r.stderr)
  return r.stdout.replace(/\r/g, '')
}
const one = (q) => mysql(q).trim()
const ms = (t0) => Number(process.hrtime.bigint() - t0) / 1e6

function build(n, extras) {
  const t0 = process.hrtime.bigint()
  mysql(`DROP DATABASE IF EXISTS ${DB}; CREATE DATABASE ${DB} CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci; GRANT ALL PRIVILEGES ON ${DB}.* TO 'cms_php_verify'@'localhost';`, '')
  mysql(readFileSync(LAB + '/verify.sql'))
  mysql(readFileSync(ROOT + '/scripts/test-lab/feature-fixture.sql'))
  for (const c of ['attendance', 'certificates', 'live_qa_polls', 'feature_indexes']) mysql(readFileSync(`${ROOT}/database-schema/changes/2026-12-15_${c}.sql`))
  for (const e of extras) mysql(readFileSync(path.resolve(e)))
  const t1 = process.hrtime.bigint()
  mysql(`SET @n = ${Number(n)};\n` + readFileSync(ROOT + '/scripts/test-lab/feature-scale-data.sql', 'utf8'))
  console.log(`built ${DB}: schema ${ms(t0).toFixed(0) - ms(t1).toFixed(0) || ''} data ${(ms(t1) / 1000).toFixed(1)} s`)
  console.log(one(`SELECT CONCAT((SELECT COUNT(*) FROM registrations WHERE id LIKE '5ca1e001-%'),' participants, ',(SELECT COUNT(*) FROM conference_attendance)+(SELECT COUNT(*) FROM session_attendance),' attendance events (',(SELECT COUNT(*) FROM conference_attendance),' day + ',(SELECT COUNT(*) FROM session_attendance),' session), ',(SELECT COUNT(*) FROM session_poll_votes),' poll responses, ',(SELECT COUNT(*) FROM certificates),' certificates, ',(SELECT COUNT(*) FROM session_questions),' questions, ',(SELECT COUNT(*) FROM session_question_votes),' question votes')`))
}

function params() {
  const p = {}
  p.conf = 'f0000000-0000-4000-8000-000000000001'
  p.reg = one(`SELECT id FROM registrations WHERE id LIKE '5ca1e001-%' AND status='confirmed' ORDER BY id LIMIT 1 OFFSET 500`)
  p.user = one(`SELECT user_id FROM registrations WHERE id='${p.reg}'`)
  p.token = one(`SELECT qr_token FROM registrations WHERE id='${p.reg}'`)
  p.session = '5ca1e003-0000-4000-8000-000000000003'
  p.poll = '5ca1e005-0000-4000-8000-000000000002'
  p.pollSession = '5ca1e003-0000-4000-8000-000000000002'
  p.cert = one(`SELECT verification_token FROM certificates WHERE status='issued' ORDER BY id LIMIT 1 OFFSET 5000`)
  p.certConf = one(`SELECT conference_id FROM certificates WHERE verification_token='${p.cert}'`)
  p.today = one(`SELECT DATE(UTC_TIMESTAMP() + INTERVAL 345 MINUTE)`)
  p.question = one(`SELECT id FROM session_questions WHERE session_id = '${p.session}' ORDER BY vote_count DESC LIMIT 1`)
  p.actor = one(`SELECT id FROM users WHERE email='e2e-staff@example.com'`)
  return p
}

// The application's own SQL (same predicates and joins), with values filled in.
const PART = readFileSync(ROOT + '/backend-php/app/Modules/Certificates/CertificateEligibility.php', 'utf8').match(/PARTICIPATION_SQL = "([\s\S]*?)";/)[1]
const queries = (p) => ({
  'QR token verification': `SELECT r.id, r.conference_id, r.status, r.user_id, r.registration_number, r.ticket_revoked_at, r.ticket_revoked_reason, u.full_name FROM registrations r JOIN users u ON u.id = r.user_id WHERE r.qr_token = '${p.token}' LIMIT 1`,
  'Retired token lookup': `SELECT conference_id FROM attendance_ticket_events WHERE old_token_sha256 = SHA2('${p.token}x',256) LIMIT 1`,
  'Participant ticket retrieval': `SELECT r.id, r.registration_number, r.status, r.qr_token, r.ticket_revoked_at, rc.name, EXISTS (SELECT 1 FROM conference_attendance ca WHERE ca.registration_id = r.id AND ca.voided_at IS NULL) AS checked_in, u.full_name, c.name FROM registrations r JOIN registration_categories rc ON rc.id = r.category_id JOIN users u ON u.id = r.user_id JOIN conferences c ON c.id = r.conference_id AND c.deleted_at IS NULL WHERE (c.id = '${p.conf}' OR c.slug = 'feat-conf') AND r.user_id = '${p.user}' AND r.status <> 'cancelled' ORDER BY r.registered_at DESC LIMIT 1`,
  'Check-in duplicate / revive row': `SELECT id, voided_at FROM conference_attendance WHERE registration_id = '${p.reg}' AND attendance_date = '${p.today}' LIMIT 1`,
  'Session check-in duplicate row': `SELECT id, voided_at FROM session_attendance WHERE session_id = '${p.session}' AND user_id = '${p.user}' LIMIT 1`,
  'Dashboard: checked in (distinct)': `SELECT COUNT(DISTINCT ca.registration_id) n FROM conference_attendance ca JOIN registrations r ON r.id = ca.registration_id WHERE ca.conference_id = '${p.conf}' AND ca.voided_at IS NULL AND r.status = 'confirmed'`,
  'Dashboard: checked in today': `SELECT COUNT(*) n FROM conference_attendance WHERE conference_id = '${p.conf}' AND attendance_date = '${p.today}' AND voided_at IS NULL`,
  'Dashboard: by category': `SELECT rc.id, rc.name, COUNT(r.id), SUM(EXISTS (SELECT 1 FROM conference_attendance ca WHERE ca.registration_id = r.id AND ca.voided_at IS NULL)) FROM registrations r JOIN registration_categories rc ON rc.id = r.category_id WHERE r.conference_id = '${p.conf}' AND r.status = 'confirmed' GROUP BY rc.id, rc.name ORDER BY rc.name`,
  'Dashboard: by day': `SELECT attendance_date, COUNT(*) FROM conference_attendance WHERE conference_id = '${p.conf}' AND voided_at IS NULL GROUP BY attendance_date ORDER BY attendance_date`,
  'Session attendance counts (all sessions)': `SELECT s.id, s.title, (SELECT COUNT(*) FROM session_attendance sa WHERE sa.session_id = s.id AND sa.voided_at IS NULL) AS attended FROM conference_sessions s LEFT JOIN session_live_settings l ON l.session_id = s.id WHERE s.conference_id = '${p.conf}' AND s.status <> 'draft' ORDER BY s.starts_at`,
  'Attendee list: count (not checked in)': `SELECT COUNT(*) FROM registrations r JOIN users u ON u.id = r.user_id JOIN registration_categories rc ON rc.id = r.category_id WHERE r.conference_id = '${p.conf}' AND r.status = 'confirmed' AND NOT EXISTS (SELECT 1 FROM conference_attendance ca WHERE ca.registration_id = r.id AND ca.voided_at IS NULL)`,
  'Attendee list: search "Scale 77"': `SELECT COUNT(*) FROM registrations r JOIN users u ON u.id = r.user_id JOIN registration_categories rc ON rc.id = r.category_id WHERE r.conference_id = '${p.conf}' AND r.status = 'confirmed' AND (u.full_name LIKE '%Scale 77%' OR u.email LIKE '%Scale 77%' OR r.registration_number LIKE '%Scale 77%')`,
  'Attendance export (all confirmed)': `SELECT r.id, r.registration_number, u.full_name, u.email, rc.name, (SELECT MIN(ca.checked_in_at) FROM conference_attendance ca WHERE ca.registration_id = r.id AND ca.voided_at IS NULL), (SELECT COUNT(*) FROM conference_attendance ca WHERE ca.registration_id = r.id AND ca.voided_at IS NULL), (SELECT COUNT(*) FROM session_attendance sa WHERE sa.registration_id = r.id AND sa.voided_at IS NULL) FROM registrations r JOIN users u ON u.id = r.user_id JOIN registration_categories rc ON rc.id = r.category_id WHERE r.conference_id = '${p.conf}' AND r.status = 'confirmed' ORDER BY u.full_name, r.registration_number LIMIT 20000`,
  'Attendee list: page 20 by name (deferred join)': `SELECT r.id, r.user_id, r.registration_number, u.full_name, u.email, rc.name, (SELECT MIN(ca.checked_in_at) FROM conference_attendance ca WHERE ca.registration_id = r.id AND ca.voided_at IS NULL), (SELECT COUNT(*) FROM conference_attendance ca WHERE ca.registration_id = r.id AND ca.voided_at IS NULL), (SELECT COUNT(*) FROM session_attendance sa WHERE sa.registration_id = r.id AND sa.voided_at IS NULL) FROM (SELECT r.id FROM registrations r JOIN users u ON u.id = r.user_id WHERE r.conference_id = '${p.conf}' AND r.status = 'confirmed' ORDER BY u.full_name, r.registration_number LIMIT 25 OFFSET 475) page JOIN registrations r ON r.id = page.id JOIN users u ON u.id = r.user_id JOIN registration_categories rc ON rc.id = r.category_id ORDER BY u.full_name, r.registration_number`,
  'Session attendance list page': `SELECT sa.registration_id, r.registration_number, u.full_name, sa.method, sa.checked_in_at, staff.full_name FROM session_attendance sa JOIN registrations r ON r.id = sa.registration_id JOIN users u ON u.id = sa.user_id LEFT JOIN users staff ON staff.id = sa.recorded_by WHERE sa.session_id = '${p.session}' AND sa.conference_id = '${p.conf}' AND sa.voided_at IS NULL ORDER BY sa.checked_in_at DESC LIMIT 50`,
  'Certificate verification (public)': `SELECT c.status, c.conference_id, c.recipient_name, c.certificate_type, c.certificate_number, c.issued_at, c.revoked_at, c.version, c.content_sha256 IS NOT NULL, co.name, co.short_name, co.start_date, co.end_date, EXISTS (SELECT 1 FROM certificates n WHERE n.replaces_certificate_id = c.id) FROM certificates c JOIN conferences co ON co.id = c.conference_id WHERE c.verification_token = '${p.cert}' LIMIT 1`,
  'Certificate eligibility (whole conference)': `SELECT DISTINCT r.user_id, u.full_name FROM registrations r JOIN users u ON u.id = r.user_id JOIN conference_settings cs ON cs.conference_id = r.conference_id WHERE r.conference_id = '${p.conf}' AND ${PART}`,
  'Certificate key lookup (skip revoked / history)': `SELECT 1 FROM certificates WHERE conference_id = '${p.certConf}' AND recipient_user_id = '${p.user}' AND certificate_type = 'participation' AND dedupe_key = CONCAT(IFNULL(NULL,'-'),'|',IFNULL(NULL,'-')) LIMIT 1`,
  'My certificates (recipient)': `SELECT c.id, c.certificate_number, c.status FROM certificates c JOIN conferences co ON co.id = c.conference_id WHERE c.conference_id = '${p.certConf}' AND c.recipient_user_id = '${p.user}' ORDER BY c.issued_at DESC`,
  'Active poll retrieval': `SELECT p.id, p.question, p.status, p.closed_at FROM session_polls p WHERE p.conference_id = '${p.conf}' AND p.session_id = '${p.pollSession}' AND (p.status = 'open' OR (p.status = 'closed' AND p.closed_at > NOW(3) - INTERVAL 3 HOUR)) ORDER BY p.status = 'open' DESC, p.closed_at DESC LIMIT 1`,
  'Poll result aggregation (one poll, all ballots)': `SELECT o.id, o.label, o.position, COUNT(v.user_id) AS votes FROM session_poll_options o LEFT JOIN session_poll_votes v ON v.poll_id = o.poll_id AND v.option_id = o.id WHERE o.poll_id = '${p.poll}' GROUP BY o.id, o.label, o.position ORDER BY o.position`,
  'Poll ballot count': `SELECT COUNT(*) FROM session_poll_ballots WHERE poll_id = '${p.poll}'`,
  'Duplicate vote check (ballot row)': `SELECT poll_id FROM session_poll_ballots WHERE poll_id = '${p.poll}' AND user_id = '${p.user}' LIMIT 1`,
  'Question retrieval (audience, popular first)': `SELECT q.id, q.body, q.is_anonymous, q.user_id, q.status, q.vote_count, q.is_highlighted, q.created_at, q.answered_at, u.full_name, EXISTS (SELECT 1 FROM session_question_votes v WHERE v.question_id = q.id AND v.user_id = '${p.user}') FROM session_questions q JOIN users u ON u.id = q.user_id WHERE q.conference_id = '${p.conf}' AND q.session_id = '${p.session}' AND (q.status IN ('visible', 'answered') OR (q.status IN ('hidden', 'pending') AND q.user_id = '${p.user}')) ORDER BY q.is_highlighted DESC, q.vote_count DESC, q.created_at ASC LIMIT 300`,
  'Question moderation list (popularity)': `SELECT q.id, q.body, q.status, q.vote_count FROM session_questions q JOIN users u ON u.id = q.user_id WHERE q.conference_id = '${p.conf}' AND q.session_id = '${p.session}' AND q.status <> 'deleted' ORDER BY q.vote_count DESC, q.created_at ASC`,
  'Duplicate upvote check': `SELECT 1 FROM session_question_votes WHERE question_id = '${p.question}' AND user_id = '${p.user}'`,
  'Scan replay check (audit log)': `SELECT 1 FROM audit_logs WHERE actor_user_id = '${p.actor}' AND action = 'attendance.check_in' AND occurred_at > NOW(3) - INTERVAL 10 MINUTE AND JSON_UNQUOTE(JSON_EXTRACT(new_values, '$.request_id')) = 'x' LIMIT 1`,
})

function measure(label) {
  const p = params()
  const out = { label, at: new Date().toISOString(), queries: [], sizes: [], writes: {} }
  for (const [name, sql] of Object.entries(queries(p))) {
    mysql(sql) // warm
    const plan = mysql(`EXPLAIN ANALYZE ${sql}`)
    // Server-side statement time (includes select-list subqueries, which EXPLAIN ANALYZE's top line omits).
    const prof = mysql(`SET profiling = 1; ${sql}; ${sql}; ${sql}; ${sql}; ${sql}; SHOW PROFILES;`).trim().split('\n').filter((l) => /^\d+\t[\d.]+\t/.test(l))
    const times = prof.slice(-5).map((l) => Number(l.split('\t')[1]) * 1000)
    const handler = mysql(`FLUSH STATUS; ${sql}; SHOW SESSION STATUS WHERE Variable_name LIKE 'Handler_read%' OR Variable_name = 'Sort_rows' OR Variable_name = 'Created_tmp_disk_tables';`).trim().split('\n').filter((l) => /^(Handler|Sort|Created)/.test(l))
    const counters = Object.fromEntries(handler.map((l) => l.split('\t')).map(([k, v]) => [k, Number(v)]))
    const rowsRead = Object.entries(counters).filter(([k]) => k.startsWith('Handler_read') && k !== 'Handler_read_key').reduce((n, [, v]) => n + v, 0) + (counters.Handler_read_key ?? 0)
    times.sort((a, b) => a - b)
    const indexes = [...new Set([...plan.matchAll(/using (\w+)/g)].map((m) => m[1]).filter((x) => !['index', 'temporary', 'filesort', 'where', 'join', 'buffer'].includes(x)))]
    out.queries.push({ name, ms: times[2], rows_read: rowsRead, sort_rows: counters.Sort_rows ?? 0, full_scan: /Table scan/.test(plan), filesort: /Sort/.test(plan), indexes, plan: plan.slice(0, 1500) })
    console.log(`${times[2].toFixed(3).padStart(9)} ms  ${String(rowsRead).padStart(8)} rows  ${name}  [${indexes.join(', ')}]`)
  }
  out.sizes = mysql(`SELECT table_name, table_rows, ROUND(data_length/1024), ROUND(index_length/1024) FROM information_schema.tables WHERE table_schema='${DB}' AND table_name IN ('registrations','conference_attendance','session_attendance','certificates','session_questions','session_question_votes','session_polls','session_poll_options','session_poll_ballots','session_poll_votes','attendance_ticket_events','attendance_corrections','session_live_settings') ORDER BY 1`).trim().split('\n').map((l) => { const [t, rows, data, idx] = l.split('\t'); return { table: t, rows: Number(rows), data_kb: Number(data), index_kb: Number(idx) } })
  out.index_sizes = mysql(`SELECT table_name, index_name, stat_value * @@innodb_page_size / 1024 FROM mysql.innodb_index_stats WHERE database_name='${DB}' AND stat_name='size' AND table_name IN ('conference_attendance','session_attendance','certificates','session_poll_votes','session_poll_ballots','session_polls','session_questions','attendance_ticket_events','session_live_settings') ORDER BY 1,2`, '').trim().split('\n').map((l) => { const [t, i, kb] = l.split('\t'); return { table: t, index: i, kb: Number(kb) } })
  // Write cost: 2,000 single-row transactions each (check-ins on a new day; ballots + votes on a new open poll).
  mysql(`DROP PROCEDURE IF EXISTS bench_writes;
DELIMITER $$
CREATE PROCEDURE bench_writes(IN k INT, IN d DATE, IN pid CHAR(36), IN oid CHAR(36))
    BEGIN DECLARE i INT DEFAULT 0; DECLARE rid CHAR(36); DECLARE uid CHAR(36);
      WHILE i < k DO SET rid = CONCAT('5ca1e001-0000-4000-8000-', LPAD(i + 1, 12, '0')); SET uid = CONCAT('5ca1e000-0000-4000-8000-', LPAD(i + 1, 12, '0'));
        INSERT INTO conference_attendance (conference_id, registration_id, user_id, attendance_date, method) VALUES ('${p.conf}', rid, uid, d, 'qr');
        SET i = i + 1; END WHILE; END $$
DELIMITER ;`)
  mysql(`DROP PROCEDURE IF EXISTS bench_votes;
DELIMITER $$
CREATE PROCEDURE bench_votes(IN k INT, IN pid CHAR(36), IN oid CHAR(36))
    BEGIN DECLARE i INT DEFAULT 0; DECLARE uid CHAR(36);
      WHILE i < k DO SET uid = CONCAT('5ca1e000-0000-4000-8000-', LPAD(i + 1, 12, '0'));
        START TRANSACTION; INSERT INTO session_poll_ballots (poll_id, user_id) VALUES (pid, uid); INSERT INTO session_poll_votes (poll_id, user_id, option_id) VALUES (pid, uid, oid); COMMIT;
        SET i = i + 1; END WHILE; END $$
DELIMITER ;`)
  const k = Math.min(2000, Number(one(`SELECT COUNT(*) FROM users WHERE id LIKE '5ca1e000-%'`)))
  mysql(`INSERT INTO session_polls (id, conference_id, session_id, question, status) VALUES ('5ca1e005-0000-4000-8000-000000000099', '${p.conf}', '5ca1e003-0000-4000-8000-000000000019', 'Write bench?', 'draft');
         INSERT INTO session_poll_options (id, poll_id, label, position) VALUES ('5ca1e006-0000-4000-0099-000000000001', '5ca1e005-0000-4000-8000-000000000099', 'A', 1), ('5ca1e006-0000-4000-0099-000000000002', '5ca1e005-0000-4000-8000-000000000099', 'B', 2);
         UPDATE session_polls SET status='open', opened_at=NOW(3) WHERE id='5ca1e005-0000-4000-8000-000000000099';`)
  let t = process.hrtime.bigint(); mysql(`CALL bench_writes(${k}, '2030-01-01', NULL, NULL)`); out.writes.checkin_us_per_row = Math.round((ms(t) * 1000) / k)
  t = process.hrtime.bigint(); mysql(`CALL bench_votes(${k}, '5ca1e005-0000-4000-8000-000000000099', '5ca1e006-0000-4000-0099-000000000001')`); out.writes.vote_us_per_ballot = Math.round((ms(t) * 1000) / k)
  mysql(`DELETE FROM conference_attendance WHERE attendance_date='2030-01-01'; DELETE FROM session_polls WHERE id='5ca1e005-0000-4000-8000-000000000099'; DROP PROCEDURE bench_writes; DROP PROCEDURE bench_votes;`)
  console.log(`writes: ${out.writes.checkin_us_per_row} µs per check-in, ${out.writes.vote_us_per_ballot} µs per ballot+vote (${k} single-row transactions each)`)
  writeFileSync(`${OUT}/${label}.json`, JSON.stringify(out, null, 1))
  const md = ['| Query | ms | rows read | plan notes | indexes |', '|---|---:|---:|---|---|', ...out.queries.map((q) => `| ${q.name} | ${q.ms.toFixed(3)} | ${q.rows_read} | ${[q.full_scan ? 'table scan' : '', q.filesort ? 'sort' : ''].filter(Boolean).join(', ') || '-'} | ${q.indexes.join(', ')} |`)]
  writeFileSync(`${OUT}/${label}.md`, md.join('\n') + '\n')
}

const [cmd, arg, ...rest] = process.argv.slice(2)
if (cmd === 'build') build(arg, rest)
else if (cmd === 'measure') measure(arg)
else console.log('usage: build <participants> [extra.sql ...] | measure <label>')
