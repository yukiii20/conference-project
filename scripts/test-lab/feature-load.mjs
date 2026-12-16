// Concurrency / load test for the conference features on the scale database (lab only).
// Never more than 250 simultaneous requests ("virtual users"). Start the API first, e.g.
//   FEATURE_DB=conference_cms_php_scale FEATURE_WORKERS=4 FEATURE_NODE_ENV=test bash scripts/test-lab/feature-env.sh api
// (test mode only switches off the per-address rate limits, which one test machine would otherwise hit).
//   node scripts/test-lab/feature-load.mjs [users=250]
import { spawnSync } from 'node:child_process'
import { mkdirSync, readFileSync, writeFileSync, readdirSync } from 'node:fs'

const USERS = Math.min(250, Number(process.argv[2] ?? 250))
const WORKERS = Number(process.env.FEATURE_WORKERS ?? 4)
const PORT = Number(process.env.FEATURE_PORT ?? 4310)
const BASES = Array.from({ length: WORKERS }, (_, i) => `http://127.0.0.1:${PORT + i}/api`)
const ORIGIN = 'http://localhost:5274', PASSWORD = 'Str0ng!Pass1'
const LAB = process.env.LOCALAPPDATA + '/ConferenceCMS/test-lab'
const DB = 'conference_cms_php_scale', CONF = 'f0000000-0000-4000-8000-000000000001'
const MYSQL = 'C:/Program Files/MySQL/MySQL Server 8.0/bin/mysql.exe'
const sql = (q) => { const r = spawnSync(MYSQL, ['--no-defaults', '-uroot', '--skip-password', '-h127.0.0.1', '-P3399', '-N', '-B', DB, '-e', q], { encoding: 'utf8', maxBuffer: 64 << 20 }); if (r.status) throw new Error(r.stderr); return r.stdout.replace(/\r/g, '').trim() }
let rr = 0
class Client {
  constructor() { this.cookies = new Map(); this.base = BASES[rr++ % BASES.length] }
  async req(method, path, body, stats) {
    const headers = { Origin: ORIGIN, Accept: 'application/json' }
    if (this.cookies.size) headers.Cookie = [...this.cookies].map(([k, v]) => `${k}=${v}`).join('; ')
    if (body !== undefined) headers['Content-Type'] = 'application/json'
    const t = performance.now(); let status = 0, json = null
    try {
      const res = await fetch(this.base + path, { method, headers, body: body === undefined ? undefined : JSON.stringify(body) })
      for (const c of res.headers.getSetCookie?.() ?? []) { const [pair] = c.split(';'); const i = pair.indexOf('='); this.cookies.set(pair.slice(0, i), pair.slice(i + 1)) }
      status = res.status; const text = await res.text(); try { json = JSON.parse(text) } catch { /* not json */ }
    } catch { status = 0 }
    if (stats) { (stats.ms ??= []).push(performance.now() - t); stats[status] = (stats[status] ?? 0) + 1 }
    return { status, json }
  }
}
async function pool(tasks, limit = USERS) {
  let i = 0, peak = 0, active = 0
  await Promise.all(Array.from({ length: Math.min(limit, tasks.length) }, async () => { while (i < tasks.length) { const t = tasks[i++]; active++; peak = Math.max(peak, active); await t(); active-- } }))
  return peak
}
const pct = (a, p) => { const s = [...a].sort((x, y) => x - y); return s.length ? s[Math.min(s.length - 1, Math.floor((p / 100) * s.length))] : 0 }
const summary = (st) => ({ requests: st.ms?.length ?? 0, p50: +pct(st.ms ?? [], 50).toFixed(1), p95: +pct(st.ms ?? [], 95).toFixed(1), p99: +pct(st.ms ?? [], 99).toFixed(1), max: +Math.max(0, ...(st.ms ?? [0])).toFixed(1), statuses: Object.fromEntries(Object.entries(st).filter(([k]) => k !== 'ms')) })
function counters() {
  const g = Object.fromEntries(sql(`SHOW GLOBAL STATUS WHERE Variable_name IN ('Innodb_row_lock_waits','Innodb_row_lock_time','Innodb_row_lock_time_max','Questions','Threads_connected','Max_used_connections','Innodb_buffer_pool_read_requests','Innodb_buffer_pool_reads')`).split('\n').map((l) => l.split('\t')))
  g.deadlocks = sql(`SELECT COUNT FROM information_schema.INNODB_METRICS WHERE NAME='lock_deadlocks'`)
  const ps = spawnSync('powershell', ['-NoProfile', '-Command', "$id=(Get-NetTCPConnection -LocalPort 3399 -State Listen | Select-Object -First 1).OwningProcess; $g=Get-Process -Id $id; '{0}|{1}' -f $g.TotalProcessorTime.TotalSeconds, $g.WorkingSet64"], { encoding: 'utf8' }).stdout.trim().split('|')
  g.mysqld_cpu_s = Number(ps[0]); g.mysqld_mb = Math.round(Number(ps[1]) / 1048576)
  return g
}
const retriesInLog = () => readdirSync(LAB + '/logs').filter((f) => f.startsWith('api-feat-')).reduce((n, f) => n + (readFileSync(`${LAB}/logs/${f}`, 'utf8').match(/Transaction retried/g) ?? []).length, 0)

const report = { users: USERS, workers: WORKERS, phases: {}, checks: [] }
const check = (name, ok, detail = '') => { report.checks.push({ name, ok: !!ok, detail }); console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${ok ? '' : ' -> ' + detail}`) }
sql(`SET GLOBAL innodb_monitor_enable = 'lock_deadlocks'`)

// Sign-ins (not measured as load).
const ids = sql(`SELECT u.email FROM users u JOIN registrations r ON r.user_id = u.id AND r.status='confirmed' WHERE u.email LIKE 'scale-%' ORDER BY u.id LIMIT ${USERS}`).split('\n')
const people = ids.map(() => new Client())
await pool(people.map((c, i) => () => c.req('POST', '/auth/login', { email: ids[i], password: PASSWORD, role: 'attendee', conference: 'feat-conf' })), 20)
const staff = [new Client(), new Client(), new Client(), new Client()]
for (const s of staff.slice(0, 2)) await s.req('POST', '/auth/login', { email: 'e2e-staff@example.com', password: PASSWORD, role: 'staff', conference: 'feat-conf' })
for (const s of staff.slice(2)) await s.req('POST', '/auth/login', { email: 'e2e-convenor@example.com', password: PASSWORD, role: 'convenor', conference: 'feat-conf' })
const convenor = staff[2]
const start = counters(), retries0 = retriesInLog(), t0 = performance.now()
console.log(`signed in ${people.length} participants and ${staff.length} staff sessions; ${WORKERS} PHP workers`)

// A. 500 tickets, each scanned at the same moment by two different staff devices, 250 requests in flight.
{
  const st = {}, tickets = sql(`SELECT qr_token FROM registrations WHERE id LIKE '5ca1e001-%' AND status='confirmed' ORDER BY id LIMIT 500`).split('\n')
  const tasks = tickets.flatMap((t, i) => [0, 1].map((k) => () => staff[(i + k) % 4].req('POST', `/conferences/${CONF}/checkin`, { qr_token: t, date: '2030-02-01', request_id: `load-${i}-${k}-${Date.now()}` }, st)))
  const peak = await pool(tasks)
  report.phases.checkin = { ...summary(st), peak_in_flight: peak }
  const rows = sql(`SELECT COUNT(*) FROM conference_attendance WHERE attendance_date='2030-02-01'`), dups = sql(`SELECT COUNT(*) FROM (SELECT registration_id FROM conference_attendance WHERE attendance_date='2030-02-01' GROUP BY registration_id HAVING COUNT(*)>1) d`)
  check('check-in storm: 1,000 scans of 500 tickets -> 500 rows, 0 duplicates, every other scan answered 409', rows === '500' && dups === '0' && st[200] === 500 && st[409] === 500, `${rows} rows, ${dups} dup, ${JSON.stringify(report.phases.checkin.statuses)}`)
}
// B. Voting: every user votes 3 times at once (2 duplicates) while everyone refreshes the live view.
{
  const session = '5ca1e003-0000-4000-8000-000000000011'
  let r = await convenor.req('POST', `/conferences/${CONF}/sessions/${session}/polls`, { question: 'Load test: single choice?', options: ['A', 'B', 'C'], results_visibility: 'live' })
  const poll = r.json.id; await convenor.req('POST', `/conferences/${CONF}/sessions/${session}/polls/${poll}/open`)
  const opts = sql(`SELECT id FROM session_poll_options WHERE poll_id='${poll}' ORDER BY position`).split('\n')
  const sv = {}, sl = {}
  const tasks = people.flatMap((c, i) => [0, 1, 2].map((k) => () => c.req('PUT', `/conferences/${CONF}/audience/polls/${poll}/vote`, { option_ids: [opts[(i + k) % 3]] }, sv)).concat([() => c.req('GET', `/conferences/${CONF}/audience/sessions/${session}/live`, undefined, sl)]))
  for (let i = tasks.length - 1; i > 0; i--) { const j = Math.floor(Math.random() * (i + 1)); [tasks[i], tasks[j]] = [tasks[j], tasks[i]] }
  const peak = await pool(tasks)
  report.phases.vote = { ...summary(sv), peak_in_flight: peak }; report.phases.live_view = summary(sl)
  const b = sql(`SELECT COUNT(*) FROM session_poll_ballots WHERE poll_id='${poll}'`), v = sql(`SELECT COUNT(*) FROM session_poll_votes WHERE poll_id='${poll}'`)
  check(`${USERS} people x 3 simultaneous votes: ${USERS} ballots, ${USERS} votes, the rest 409 already_voted`, b === String(USERS) && v === String(USERS) && sv[200] === USERS && sv[409] === 2 * USERS, `${b} ballots ${v} votes ${JSON.stringify(sv)}`.replace(/"ms":\[[^\]]*\],?/, ''))
  r = await convenor.req('GET', `/conferences/${CONF}/sessions/${session}/live/moderate`)
  const p = r.json.polls.find((x) => x.id === poll)
  check('aggregate totals equal the stored ballots', p && p.options.reduce((n, o) => n + o.votes, 0) === USERS && p.ballots === USERS, JSON.stringify(p?.options))
  await convenor.req('POST', `/conferences/${CONF}/sessions/${session}/polls/${poll}/close`)
}
// C. A poll closes while votes (with permitted changes) are being submitted.
{
  const session = '5ca1e003-0000-4000-8000-000000000012'
  let r = await convenor.req('POST', `/conferences/${CONF}/sessions/${session}/polls`, { question: 'Load test: close while voting?', options: ['Yes', 'No'], allow_vote_change: true, results_visibility: 'live' })
  const poll = r.json.id; await convenor.req('POST', `/conferences/${CONF}/sessions/${session}/polls/${poll}/open`)
  const opts = sql(`SELECT id FROM session_poll_options WHERE poll_id='${poll}' ORDER BY position`).split('\n')
  const sv = {}
  const tasks = people.flatMap((c, i) => [0, 1].map((k) => () => c.req('PUT', `/conferences/${CONF}/audience/polls/${poll}/vote`, { option_ids: [opts[(i + k) % 2]] }, sv)))
  const closing = new Promise((res) => setTimeout(async () => res(await convenor.req('POST', `/conferences/${CONF}/sessions/${session}/polls/${poll}/close`)), 400))
  await pool(tasks); const closed = await closing
  const late = sql(`SELECT COUNT(*) FROM session_poll_votes v JOIN session_polls p ON p.id = v.poll_id WHERE p.id='${poll}' AND v.created_at > p.closed_at`)
  const b = Number(sql(`SELECT COUNT(*) FROM session_poll_ballots WHERE poll_id='${poll}'`)), v = Number(sql(`SELECT COUNT(*) FROM session_poll_votes WHERE poll_id='${poll}'`))
  report.phases.close_while_voting = { ...summary(sv), ballots: b, votes: v, refused_after_close: sv[409] ?? 0 }
  check('poll closed during voting: no vote stored after the close; one vote per ballot; every request 200 or 409', closed.status === 200 && late === '0' && b === v && (sv[200] ?? 0) + (sv[409] ?? 0) === 2 * USERS, `close ${closed.status} late ${late} ${b}/${v} ${JSON.stringify(report.phases.close_while_voting.statuses)}`)
}
// D. Everyone upvotes the same question twice at once.
{
  // A question asked by someone outside the test group (participants above number 1000).
  const q = sql(`SELECT id FROM session_questions WHERE session_id='5ca1e003-0000-4000-8000-000000000001' AND status='visible' AND CAST(RIGHT(user_id, 12) AS UNSIGNED) > 1000 ORDER BY vote_count LIMIT 1`)
  const before = Number(sql(`SELECT vote_count FROM session_questions WHERE id='${q}'`)), already = Number(sql(`SELECT COUNT(*) FROM session_question_votes WHERE question_id='${q}' AND user_id IN (SELECT id FROM users WHERE email IN (${ids.map((e) => `'${e}'`).join(',')}))`))
  sql(`UPDATE conference_sessions SET starts_at = UTC_TIMESTAMP(3) - INTERVAL 10 MINUTE, ends_at = UTC_TIMESTAMP(3) + INTERVAL 1 HOUR WHERE id='5ca1e003-0000-4000-8000-000000000001'`)
  const su = {}
  const peak = await pool(people.flatMap((c) => [0, 1].map(() => () => c.req('PUT', `/conferences/${CONF}/audience/questions/${q}/vote`, undefined, su))))
  const count = Number(sql(`SELECT vote_count FROM session_questions WHERE id='${q}'`)), rows = Number(sql(`SELECT COUNT(*) FROM session_question_votes WHERE question_id='${q}'`))
  report.phases.upvote = { ...summary(su), peak_in_flight: peak }
  check(`${USERS} people x 2 simultaneous upvotes: count == rows == previous + new voters (no lost update)`, count === rows && count === before + USERS - already && su[200] === 2 * USERS, `count ${count} rows ${rows} before ${before} ${JSON.stringify(report.phases.upvote.statuses)}`)
}
// E. Certificates revoked while being verified.
{
  const certs = sql(`SELECT CONCAT(id,' ',verification_token) FROM certificates WHERE conference_id='${CONF}' AND status='issued' LIMIT 50`).split('\n').filter(Boolean)
  let ids2 = certs.map((l) => l.split(' '))
  if (ids2.length < 50) {
    sql(`INSERT INTO certificates (id, conference_id, recipient_user_id, recipient_name, certificate_type, certificate_number, verification_token, status)
         SELECT UUID(), '${CONF}', u.id, u.full_name, 'staff', CONCAT('LOAD-', RIGHT(u.id, 6)), REPLACE(REPLACE(LEFT(TO_BASE64(RANDOM_BYTES(24)),32),'+','-'),'/','_'), 'issued' FROM users u WHERE u.id LIKE '5ca1e000-%' LIMIT 50`)
    ids2 = sql(`SELECT CONCAT(id,' ',verification_token) FROM certificates WHERE certificate_number LIKE 'LOAD-%'`).split('\n').map((l) => l.split(' '))
  }
  const anon = Array.from({ length: 20 }, () => new Client()), sv = {}, srev = {}, seen = new Set()
  const tasks = ids2.flatMap(([id, token], i) => [() => convenor.req('PATCH', `/conferences/${CONF}/certificates/${id}/revoke`, { reason: 'Load test revocation' }, srev),
    ...[0, 1, 2, 3, 4].map((k) => async () => { const r = await anon[(i + k) % 20].req('GET', `/certificates/verify/${token}`, undefined, sv); seen.add(r.json?.status ?? `http ${r.status}`) })])
  await pool(tasks)
  const left = sql(`SELECT COUNT(*) FROM certificates WHERE id IN (${ids2.map(([id]) => `'${id}'`).join(',')}) AND status <> 'revoked'`)
  report.phases.verify_during_revoke = { verify: summary(sv), revoke: summary(srev), answers: [...seen] }
  check('verification during revocation: every answer is "valid" or "revoked", never an error; all end revoked', [...seen].every((s) => s === 'valid' || s === 'revoked') && left === '0' && srev[200] === ids2.length, `${[...seen]} left ${left}`)
}
const end = counters()
report.duration_s = +((performance.now() - t0) / 1000).toFixed(1)
report.database = {
  row_lock_waits: end.Innodb_row_lock_waits - start.Innodb_row_lock_waits, row_lock_time_ms: end.Innodb_row_lock_time - start.Innodb_row_lock_time,
  row_lock_time_max_ms: Number(end.Innodb_row_lock_time_max), deadlocks: end.deadlocks - start.deadlocks, transaction_retries_logged: retriesInLog() - retries0,
  statements: end.Questions - start.Questions, max_used_connections: Number(end.Max_used_connections), mysqld_cpu_s: +(end.mysqld_cpu_s - start.mysqld_cpu_s).toFixed(1),
  mysqld_working_set_mb: { before: start.mysqld_mb, after: end.mysqld_mb },
  buffer_pool_hit_ratio: +(1 - (end.Innodb_buffer_pool_reads - start.Innodb_buffer_pool_reads) / Math.max(1, end.Innodb_buffer_pool_read_requests - start.Innodb_buffer_pool_read_requests)).toFixed(4),
}
check('no request failed with a server error or a lost connection', Object.values(report.phases).every((p) => !JSON.stringify(p).match(/"(0|500|502|503)":/)), JSON.stringify(report.phases))
console.log(JSON.stringify({ phases: Object.fromEntries(Object.entries(report.phases).map(([k, v]) => [k, { ...v, ms: undefined }])), database: report.database, duration_s: report.duration_s }, null, 1))
mkdirSync(LAB + '/feature-scale', { recursive: true }); writeFileSync(`${LAB}/feature-scale/load-${USERS}.json`, JSON.stringify(report, null, 1))
process.exit(report.checks.every((c) => c.ok) ? 0 : 1)
