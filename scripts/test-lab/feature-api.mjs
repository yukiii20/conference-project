// API, security, permission, concurrency and integrity tests for the conference features, against the lab API
// (scripts/test-lab/feature-env.sh db && api). Synthetic data only (feature-fixture.sql). Never production.
//   node scripts/test-lab/feature-api.mjs [section ...]     sections: attendance certificates qa polls
import { spawnSync } from 'node:child_process'
import { writeFileSync, mkdirSync } from 'node:fs'
import { randomBytes, randomUUID } from 'node:crypto'

const API = process.env.FEATURE_API ?? 'http://127.0.0.1:4310/api'
const ORIGIN = 'http://localhost:5274'
const PASSWORD = 'Str0ng!Pass1'
const LAB = (process.env.LOCALAPPDATA ?? '') + '/ConferenceCMS/test-lab'
const MYSQL = process.env.MYSQL_EXE ?? 'C:/Program Files/MySQL/MySQL Server 8.0/bin/mysql.exe'
const DB = 'conference_cms_php_feat'
export const CONF = 'f0000000-0000-4000-8000-000000000001'
export const OTHER = 'f0000000-0000-4000-8000-000000000002'
export const S1 = 'f0000000-0000-4000-8000-000000000051' // live now
export const S2 = 'f0000000-0000-4000-8000-000000000052' // tomorrow
export const S3 = 'f0000000-0000-4000-8000-000000000053' // yesterday
export const S4 = 'f0000000-0000-4000-8000-000000000054' // other conference, live
export const REG = { a1: 'f0000000-0000-4000-8000-000000000031', a2: 'f0000000-0000-4000-8000-000000000032', a3: 'f0000000-0000-4000-8000-000000000033', a4: 'f0000000-0000-4000-8000-000000000034', a5: 'f0000000-0000-4000-8000-000000000035', o1: 'f0000000-0000-4000-8000-000000000036', x1: 'f0000000-0000-4000-8000-000000000037' }

const results = []
let section = ''
export function check(name, ok, detail = '') {
  results.push({ section, name, ok: !!ok, detail: ok ? '' : String(detail).slice(0, 400) })
  console.log(`${ok ? 'PASS' : 'FAIL'} [${section}] ${name}${ok ? '' : '  -> ' + String(detail).slice(0, 300)}`)
}

export function sql(query) {
  const r = spawnSync(MYSQL, ['--no-defaults', '-uroot', '--skip-password', '-h127.0.0.1', '-P3399', '-N', '-B', DB, '-e', query], { encoding: 'utf8' })
  if (r.status !== 0) throw new Error(r.stderr)
  return r.stdout.replace(/\r/g, '').trim()
}

export class Client {
  constructor(label) { this.label = label; this.cookies = new Map() }
  async req(method, path, body, extraHeaders = {}) {
    const headers = { Origin: ORIGIN, Accept: 'application/json', ...extraHeaders }
    if (this.cookies.size) headers.Cookie = [...this.cookies].map(([k, v]) => `${k}=${v}`).join('; ')
    if (body !== undefined) headers['Content-Type'] = 'application/json'
    let res
    try {
      res = await fetch(API + path, { method, headers, body: body === undefined ? undefined : JSON.stringify(body), redirect: 'manual' })
    } catch (e) { return { status: 0, json: null, text: String(e), headers: new Headers() } }
    for (const c of res.headers.getSetCookie?.() ?? []) {
      const [pair] = c.split(';'); const i = pair.indexOf('=')
      this.cookies.set(pair.slice(0, i), pair.slice(i + 1))
    }
    const buf = Buffer.from(await res.arrayBuffer())
    let json = null
    if ((res.headers.get('content-type') ?? '').includes('json')) { try { json = JSON.parse(buf.toString('utf8')) } catch { /* not json */ } }
    return { status: res.status, json, buf, text: json ? '' : buf.toString('utf8', 0, Math.min(buf.length, 2000)), headers: res.headers }
  }
  get(p, h) { return this.req('GET', p, undefined, h) }
  post(p, b = {}, h) { return this.req('POST', p, b, h) }
  put(p, b = {}, h) { return this.req('PUT', p, b, h) }
  patch(p, b = {}, h) { return this.req('PATCH', p, b, h) }
  del(p, h) { return this.req('DELETE', p, undefined, h) }
}

export async function login(email, role, conference = 'feat-conf') {
  const c = new Client(email)
  const r = await c.post('/auth/login', { email, password: PASSWORD, role, conference })
  if (r.status !== 200) throw new Error(`login ${email} as ${role}: ${r.status} ${JSON.stringify(r.json)}`)
  return c
}

const msg = (r) => `${r.status} ${JSON.stringify(r.json ?? r.text).slice(0, 250)}`
export const token = (reg) => sql(`SELECT qr_token FROM registrations WHERE id='${reg}'`)

// ------------------------------------------------------------------------------------------------------------
async function attendance() {
  section = 'attendance'
  const staff = await login('e2e-staff@example.com', 'staff')
  const convenor = await login('e2e-convenor@example.com', 'convenor')
  const chair = await login('e2e-chair@example.com', 'session_chair')
  const a2 = await login('feat-a2@example.com', 'attendee')
  const a4 = await login('feat-a4@example.com', 'attendee')
  const otherConvenor = await login('e2e-manager@example.com', 'convenor', 'feat-other')
  const base = `/conferences/${CONF}`

  // Authorisation of the scanner
  let r = await a2.post(`${base}/checkin`, { qr_token: token(REG.a2) })
  check('attendee cannot use the scanner (403)', r.status === 403, msg(r))
  r = await new Client('anon').post(`${base}/checkin`, { qr_token: token(REG.a2) })
  check('anonymous scan refused (401)', r.status === 401, msg(r))
  r = await staff.post(`/conferences/${OTHER}/checkin`, { qr_token: token(REG.o1) })
  check('staff cannot scan for a conference they are not signed in to (403)', r.status === 403, msg(r))

  // Valid, duplicate, URL form
  r = await staff.post(`${base}/checkin`, { qr_token: `${ORIGIN}/checkin/${token(REG.a2)}` })
  check('valid ticket (scanned URL form) checks in', r.status === 200 && r.json?.full_name === 'Bikash Attendee', msg(r))
  r = await staff.post(`${base}/checkin`, { qr_token: token(REG.a2) })
  check('second scan of the same ticket: 409 Already checked in today', r.status === 409 && /Already checked in today/.test(r.json?.error?.message), msg(r))

  // Forged / unknown / wrong conference / pending
  r = await staff.post(`${base}/checkin`, { qr_token: randomBytes(36).toString('base64url') })
  check('forged random token: 404', r.status === 404, msg(r))
  r = await staff.post(`${base}/checkin`, { qr_token: "' OR 1=1 -- " })
  check('SQL-injection-shaped token: 404, no error', r.status === 404, msg(r))
  r = await staff.post(`${base}/checkin`, { qr_token: token(REG.o1) })
  check('ticket of another conference: 400 different conference', r.status === 400 && /different conference/.test(r.json?.error?.message), msg(r))
  r = await staff.post(`${base}/checkin`, { qr_token: token(REG.a5) })
  check('pending registration: 400 not confirmed', r.status === 400 && /not confirmed/.test(r.json?.error?.message), msg(r))

  // Simultaneous scans from several devices
  const t3 = token(REG.a3)
  const burst = await Promise.all(Array.from({ length: 12 }, (_, i) => (i % 2 ? convenor : staff).post(`${base}/checkin`, { qr_token: t3 })))
  const ok = burst.filter((x) => x.status === 200).length, dup = burst.filter((x) => x.status === 409).length
  check('12 simultaneous scans of one ticket: exactly 1 success, 11 duplicates', ok === 1 && dup === 11, burst.map((x) => x.status).join(','))
  check('...and exactly one attendance row in the database', sql(`SELECT COUNT(*) FROM conference_attendance WHERE registration_id='${REG.a3}'`) === '1')

  // Idempotent retry
  const rid = randomUUID()
  r = await staff.post(`${base}/checkin`, { qr_token: token(REG.x1), request_id: rid })
  const r2 = await staff.post(`${base}/checkin`, { qr_token: token(REG.x1), request_id: rid })
  const r3 = await staff.post(`${base}/checkin`, { qr_token: token(REG.x1), request_id: randomUUID() })
  check('retried request (same request_id) succeeds again; a new scan is a duplicate', r.status === 200 && r2.status === 200 && r3.status === 409, [r.status, r2.status, r3.status].join(','))
  const r4 = await convenor.post(`${base}/checkin`, { qr_token: token(REG.x1), request_id: rid })
  check("another staff member cannot replay someone else's request id", r4.status === 409, msg(r4))
  check('retry did not create a second row', sql(`SELECT COUNT(*) FROM conference_attendance WHERE registration_id='${REG.x1}'`) === '1')

  // Revocation and reissue
  r = await staff.post(`${base}/registrations/${REG.a4}/ticket/revoke`, { reason: 'Lost phone' })
  check('staff cannot revoke tickets (403)', r.status === 403, msg(r))
  r = await convenor.post(`${base}/registrations/${REG.a4}/ticket/revoke`, { reason: 'x' })
  check('revocation needs a reason of 3+ characters (400)', r.status === 400, msg(r))
  const oldToken = token(REG.a4)
  r = await convenor.post(`${base}/registrations/${REG.a4}/ticket/revoke`, { reason: 'Reported lost' })
  check('convenor revokes a ticket', r.status === 200, msg(r))
  r = await staff.post(`${base}/checkin`, { qr_token: oldToken })
  check('revoked ticket: 410 ticket_revoked with the reason', r.status === 410 && r.json?.error?.code === 'ticket_revoked' && /Reported lost/.test(r.json.error.message), msg(r))
  r = await staff.get(`${base}/registrations/lookup?qr_token=${oldToken}`)
  check('lookup of a revoked ticket: 410', r.status === 410, msg(r))
  r = await a4.get(`/conferences/feat-conf/my-ticket`)
  check('participant sees "revoked" and no QR', r.status === 200 && r.json?.registration?.ticket?.status === 'revoked' && r.json?.qr_data_url === null, msg(r))
  r = await convenor.post(`${base}/registrations/${REG.a4}/ticket/reissue`, { reason: 'New phone, identity checked' })
  check('convenor reissues the ticket', r.status === 200, msg(r))
  r = await staff.post(`${base}/checkin`, { qr_token: oldToken })
  check('old token after reissue: 410 ticket_replaced', r.status === 410 && r.json?.error?.code === 'ticket_replaced', msg(r))
  check('retired token stored only as SHA-256', sql(`SELECT COUNT(*) FROM attendance_ticket_events WHERE old_token_sha256=SHA2('${oldToken}',256)`) === '1' && sql(`SELECT COUNT(*) FROM attendance_ticket_events WHERE reason LIKE '%${oldToken}%' OR old_token_sha256='${oldToken}'`) === '0')
  r = await a4.get(`/conferences/feat-conf/my-ticket`)
  check('participant sees a new QR after reissue', r.status === 200 && r.json?.registration?.ticket?.status === 'active' && String(r.json?.qr_data_url).startsWith('data:image/png;base64,'), msg(r))
  r = await staff.post(`${base}/checkin`, { qr_token: token(REG.a4) })
  check('new token checks in', r.status === 200, msg(r))
  r = await convenor.get(`${base}/registrations/${REG.a4}/ticket`)
  check('ticket history lists revoke and reissue, never tokens', r.status === 200 && r.json.events.length === 2 && !JSON.stringify(r.json).includes(oldToken), msg(r))
  // Revocation racing a scan: the outcome is one or the other, never a check-in of a revoked ticket.
  await convenor.post(`${base}/attendance/corrections`, { registration_id: REG.a4, scope: 'conference', action: 'remove', reason: 'Race test reset' })
  const tRace = token(REG.a4)
  const [scan, rev] = await Promise.all([staff.post(`${base}/checkin`, { qr_token: tRace }), convenor.post(`${base}/registrations/${REG.a4}/ticket/revoke`, { reason: 'Race revoke' })])
  const attended = sql(`SELECT COUNT(*) FROM conference_attendance WHERE registration_id='${REG.a4}' AND voided_at IS NULL`)
  const scanAt = sql(`SELECT IFNULL(MAX(checked_in_at),'') FROM conference_attendance WHERE registration_id='${REG.a4}' AND voided_at IS NULL`)
  const revAt = sql(`SELECT ticket_revoked_at FROM registrations WHERE id='${REG.a4}'`)
  check('scan racing a revocation: consistent (scan before revoke, or refused)', rev.status === 200 && ((scan.status === 200 && attended === '1' && scanAt <= revAt) || (scan.status === 410 && attended === '0')), `scan ${scan.status} revoke ${rev.status} attended ${attended} ${scanAt} ${revAt}`)
  await convenor.post(`${base}/registrations/${REG.a4}/ticket/reissue`, { reason: 'After race test' })

  // Corrections
  r = await staff.post(`${base}/attendance/corrections`, { registration_id: REG.a2, scope: 'conference', action: 'remove', reason: 'Scanned by mistake' })
  check('staff cannot correct attendance (403)', r.status === 403, msg(r))
  r = await convenor.post(`${base}/attendance/corrections`, { registration_id: REG.a2, scope: 'conference', action: 'remove' })
  check('correction without reason: 400', r.status === 400, msg(r))
  const before = (await convenor.get(`${base}/attendance/summary`)).json
  r = await convenor.post(`${base}/attendance/corrections`, { registration_id: REG.a2, scope: 'conference', action: 'remove', reason: 'Scanned by mistake' })
  check('convenor voids a wrong check-in', r.status === 200, msg(r))
  const after = (await convenor.get(`${base}/attendance/summary`)).json
  check('summary no longer counts the voided check-in', after.checked_in_on_date === before.checked_in_on_date - 1, `${before.checked_in_on_date} -> ${after.checked_in_on_date}`)
  check('voided row kept (not deleted)', sql(`SELECT COUNT(*) FROM conference_attendance WHERE registration_id='${REG.a2}' AND voided_at IS NOT NULL`) === '1')
  r = await staff.post(`${base}/checkin`, { qr_token: token(REG.a2) })
  check('genuine re-scan after a void revives the row', r.status === 200 && sql(`SELECT COUNT(*) FROM conference_attendance WHERE registration_id='${REG.a2}' AND voided_at IS NULL`) === '1', msg(r))
  const yesterday = sql(`SELECT DATE(UTC_TIMESTAMP() + INTERVAL 345 MINUTE) - INTERVAL 1 DAY`)
  r = await convenor.post(`${base}/attendance/corrections`, { registration_id: REG.a3, scope: 'conference', action: 'add', date: yesterday, reason: 'Checked in on paper' })
  check('convenor adds missed attendance for yesterday', r.status === 200, msg(r))
  r = await convenor.post(`${base}/attendance/corrections`, { registration_id: REG.a5, scope: 'conference', action: 'add', reason: 'Pending person' })
  check('cannot add attendance for a pending registration', r.status === 400, msg(r))
  r = await otherConvenor.post(`/conferences/${OTHER}/attendance/corrections`, { registration_id: REG.a2, scope: 'conference', action: 'remove', reason: 'Cross conference' })
  check("other conference's convenor cannot correct this conference's registration (404)", r.status === 404, msg(r))
  r = await convenor.get(`${base}/attendance/corrections`)
  check('corrections list shows reason and who', r.status === 200 && r.json.corrections.some((c) => c.reason === 'Scanned by mistake' && c.corrected_by), msg(r))
  const audited = sql(`SELECT COUNT(*) FROM audit_logs WHERE action='attendance.correction' AND conference_id='${CONF}'`), recorded = sql(`SELECT COUNT(*) FROM attendance_corrections WHERE conference_id='${CONF}'`)
  check('every correction recorded and audited (same count)', audited === recorded && Number(recorded) >= 3, `${audited} audited, ${recorded} recorded`)

  // Session attendance: per-session switch, window, chair scope, cross-conference
  r = await staff.post(`${base}/sessions/${S1}/checkin`, { qr_token: token(REG.a2) })
  check('session check-in in the live session', r.status === 200, msg(r))
  r = await staff.post(`${base}/sessions/${S1}/checkin`, { qr_token: token(REG.a2) })
  check('duplicate session check-in: 409', r.status === 409, msg(r))
  r = await staff.put(`${base}/sessions/${S2}/attendance-settings`, { attendance_enabled: false })
  check('staff cannot change session settings (403)', r.status === 403, msg(r))
  r = await convenor.put(`${base}/sessions/${S2}/attendance-settings`, { attendance_enabled: false })
  check('convenor disables attendance for one session', r.status === 200 && r.json.settings.attendance_enabled === false, msg(r))
  r = await staff.post(`${base}/sessions/${S2}/checkin`, { qr_token: token(REG.a2) })
  check('scan in a disabled session: 409', r.status === 409 && /not enabled for this session/.test(r.json?.error?.message), msg(r))
  r = await convenor.put(`${base}/sessions/${S2}/attendance-settings`, { attendance_enabled: true, checkin_window_enforced: true, checkin_opens_minutes_before: 15 })
  check('convenor enables it with a 15-minute window', r.status === 200 && r.json.settings.checkin_window_enforced === true, msg(r))
  r = await staff.post(`${base}/sessions/${S2}/checkin`, { qr_token: token(REG.a2) }, { Date: 'Tue, 16 Dec 2026 10:00:00 GMT' })
  check("outside the window (tomorrow's session): 409 outside_window, client clock ignored", r.status === 409 && r.json?.error?.code === 'outside_window', msg(r))
  r = await convenor.put(`${base}/sessions/${S1}/attendance-settings`, { checkin_window_enforced: true })
  r = await staff.post(`${base}/sessions/${S1}/checkin`, { qr_token: token(REG.a3) })
  check('inside the window: accepted', r.status === 200, msg(r))
  r = await chair.post(`${base}/sessions/${S1}/checkin`, { qr_token: token(REG.x1) })
  check("the session's chair can record attendance in their session", r.status === 200, msg(r))
  r = await chair.post(`${base}/sessions/${S3}/checkin`, { qr_token: token(REG.x1) })
  check('the chair cannot record attendance in another session (403)', r.status === 403, msg(r))
  r = await staff.post(`${base}/sessions/${S4}/checkin`, { qr_token: token(REG.a2) })
  check("a session of another conference via this conference's URL: 404", r.status === 404, msg(r))
  r = await staff.post(`${base}/sessions/${S1}/checkin`, { qr_token: token(REG.o1) })
  check('another conference\'s ticket at a session: 400', r.status === 400, msg(r))
  const sburst = await Promise.all(Array.from({ length: 8 }, () => staff.post(`${base}/sessions/${S1}/checkin`, { qr_token: token(REG.a4) })))
  check('8 simultaneous session scans: 1 success', sburst.filter((x) => x.status === 200).length === 1 && sql(`SELECT COUNT(*) FROM session_attendance WHERE session_id='${S1}' AND registration_id='${REG.a4}'`) === '1', sburst.map((x) => x.status).join(','))
  r = await convenor.post(`${base}/attendance/corrections`, { registration_id: REG.a3, scope: 'session', session_id: S1, action: 'remove', reason: 'Left immediately' })
  check('session attendance correction (remove)', r.status === 200, msg(r))
  r = await staff.get(`${base}/sessions/${S1}/attendance`)
  check('session attendance list excludes the voided row', r.status === 200 && r.json.total === 3 && !r.json.attendance.some((x) => x.registration_id === REG.a3), msg(r))

  // Dashboard, list, filters, export
  r = await staff.get(`${base}/attendance/summary`)
  const s = r.json
  check('summary: eligible, checked in, not checked in, percentage, categories, sessions', r.status === 200 && s.eligible === 5 && s.checked_in + s.not_checked_in === 5 && s.by_category.length === 2 && s.sessions.length === 3 && typeof s.percentage === 'number', msg(r))
  r = await staff.get(`${base}/attendance/attendees?status=not_checked_in`)
  check('filter: not checked in', r.status === 200 && r.json.attendees.every((x) => x.first_checked_in_at === null), msg(r))
  r = await staff.get(`${base}/attendance/attendees?q=Bikash`)
  check('search by name', r.status === 200 && r.json.total === 1 && r.json.attendees[0].registration_id === REG.a2, msg(r))
  r = await staff.get(`${base}/attendance/attendees?q=%25`)
  check('a "%" search is literal, not a wildcard', r.status === 200 && r.json.total === 0, msg(r))
  r = await staff.get(`${base}/attendance/attendees?page_size=2&page=2`)
  check('pagination', r.status === 200 && r.json.attendees.length === 2 && r.json.total === 5 && r.json.page === 2, msg(r))
  r = await staff.get(`${base}/attendance/attendees?session_id=${S1}`)
  check('filter by session', r.status === 200 && r.json.total === 3, msg(r))
  r = await staff.get(`${base}/attendance/attendees?page_size=100000`)
  check('page size capped at 100', r.status === 200 && r.json.page_size === 100, msg(r))
  r = await staff.get(`${base}/attendance/export.csv`)
  check('staff cannot export personal data (403)', r.status === 403, msg(r))
  r = await convenor.get(`${base}/attendance/export.csv`)
  const csv = r.buf?.toString('utf8') ?? ''
  check('CSV export: neutralised formula, no-store', r.status === 200 && csv.includes(`"'=HYPERLINK(`) && r.headers.get('cache-control') === 'no-store', csv.slice(0, 300))
  r = await convenor.get(`${base}/attendance/export.xlsx`)
  check('Excel export is a workbook', r.status === 200 && r.buf?.subarray(0, 2).toString() === 'PK', msg(r))
  if (r.status === 200) {
    mkdirSync(LAB + '/feature-out', { recursive: true }); writeFileSync(LAB + '/feature-out/attendance.xlsx', r.buf)
    const unzip = spawnSync('python', ['-I', '-c', 'import sys,zipfile;print(zipfile.ZipFile(sys.argv[1]).read("xl/worksheets/sheet1.xml").decode())', LAB + '/feature-out/attendance.xlsx'], { encoding: 'utf8' })
    check('Excel export has no formula cells', unzip.status === 0 && !/<f>|<f /.test(unzip.stdout) && unzip.stdout.length > 100, unzip.stderr)
  }
  r = await otherConvenor.get(`${base}/attendance/summary`)
  check("another conference's convenor cannot read this dashboard (403)", r.status === 403, msg(r))
}

const sections = { attendance }
const wanted = process.argv.slice(2).length ? process.argv.slice(2) : Object.keys(sections)
for (const name of wanted) {
  try { await sections[name]() } catch (e) { section = name; check('section ran to the end', false, e.stack) }
}
const failed = results.filter((r) => !r.ok)
mkdirSync(LAB + '/feature-out', { recursive: true })
writeFileSync(LAB + `/feature-out/api-${wanted.join('-')}.json`, JSON.stringify({ at: new Date().toISOString(), results }, null, 1))
console.log(`\n${results.length - failed.length}/${results.length} passed`)
process.exit(failed.length ? 1 : 0)
