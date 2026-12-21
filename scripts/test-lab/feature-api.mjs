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

const sessions = new Map()
// One session per account, role and conference for the whole run (sign-in is rate limited: 20 per 15 minutes).
export async function login(email, role, conference = 'feat-conf') {
  const key = `${email}|${role}|${conference}`
  if (sessions.has(key)) return sessions.get(key)
  const c = new Client(email)
  sessions.set(key, c)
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
  r = await a4.get(`${base}/my-registration/qr.png`)
  check('no QR image is served for a revoked ticket (410)', r.status === 410, msg(r))
  r = await a4.get(`${base}/my-registration`)
  check('my-registration says the ticket is revoked', r.status === 200 && r.json?.registration?.ticket_revoked === true, msg(r))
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
  // 2026-12-19: a huge page number made OFFSET a float (2.3E+20) → SQL error → 500. Now capped: an empty page.
  r = await staff.get(`${base}/attendance/attendees?page=99999999999999999999`)
  check('huge page number: empty page, not a server error', r.status === 200 && r.json.attendees.length === 0 && r.json.page === 100000, msg(r))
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


// ------------------------------------------------------------------------------------------------------------
async function certificates() {
  section = 'certificates'
  const { qrTextsInPdf } = await import('./pdf-qr.mjs')
  const { createHash } = await import('node:crypto')
  const convenor = await login('e2e-convenor@example.com', 'convenor')
  const staff = await login('e2e-staff@example.com', 'staff')
  const a1 = await login('feat-a1@example.com', 'attendee')
  const a2 = await login('feat-a2@example.com', 'attendee')
  const o1 = await login('feat-o1@example.com', 'attendee', 'feat-other')
  const base = `/conferences/${CONF}`
  const anon = new Client('anon')
  const U = { a1: 'f0000000-0000-4000-8000-000000000011', a2: 'f0000000-0000-4000-8000-000000000012', o1: 'f0000000-0000-4000-8000-000000000016' }
  // a2 is checked in today but has not attended the (now required) workshop S3; a1 attended it yesterday (fixture).
  await staff.post(`${base}/checkin`, { qr_token: token(REG.a2) })
  let r = await convenor.put(`${base}/sessions/${S3}/attendance-settings`, { required_for_certificate: true })
  check('convenor marks a session as required for the certificate', r.status === 200 && r.json.settings.required_for_certificate === true, msg(r))
  r = await convenor.get(`${base}/certificates/eligibility?user_id=${U.a2}`)
  check('eligibility explanation names the missing required session', r.status === 200 && r.json.eligible === false && r.json.checks.some((c) => c.key === `session:${S3}` && !c.met), msg(r))
  r = await a2.get(`${base}/my-certificate-eligibility`)
  check('participant sees their own explanation (without stored evidence)', r.status === 200 && r.json.eligible === false && r.json.evidence === undefined, msg(r))
  r = await a2.get(`${base}/audience/certificate-progress`)
  check('certificate progress tells the participant which session is missing', r.status === 200 && r.json.eligible === false && /Yesterday Workshop/.test(r.json.message), msg(r))
  r = await staff.post(`${base}/certificates/generate`, { certificate_type: 'participation' })
  check('staff cannot issue certificates (403)', r.status === 403, msg(r))

  // Simultaneous bulk generation
  const gens = await Promise.all(Array.from({ length: 4 }, () => convenor.post(`${base}/certificates/generate`, { certificate_type: 'participation' })))
  const issuedTotal = gens.reduce((n, g) => n + (g.json?.issued ?? 0), 0)
  const rows = sql(`SELECT recipient_user_id, COUNT(*) FROM certificates WHERE conference_id='${CONF}' AND certificate_type='participation' GROUP BY recipient_user_id HAVING COUNT(*)>1`)
  check('4 simultaneous generate requests: no duplicates, a1 issued once, a2 not', gens.every((g) => g.status === 200) && issuedTotal === 1 && rows === '' && sql(`SELECT COUNT(*) FROM certificates WHERE certificate_type='participation' AND recipient_user_id='${U.a2}'`) === '0', `${gens.map((g) => g.status + ':' + JSON.stringify(g.json)).join(' ')} dup=${rows}`)
  const c1 = sql(`SELECT CONCAT(id,' ',verification_token,' ',issuance_basis,' ',version,' ',IFNULL(content_sha256,'-'),' ',file_path) FROM certificates WHERE recipient_user_id='${U.a1}' AND certificate_type='participation'`).split(' ')
  const [c1id, c1token, c1basis, c1version, c1hash, c1path] = c1
  check('evidence and file fingerprint stored with the certificate', c1basis === 'eligibility' && c1version === '1' && /^[0-9a-f]{64}$/.test(c1hash) && sql(`SELECT JSON_EXTRACT(eligibility_evidence,'$.checked_in_days') FROM certificates WHERE id='${c1id}'`) >= '1', c1.join(' '))
  check('verification ID is 32 random URL-safe characters', /^[A-Za-z0-9_-]{32}$/.test(c1token), c1token)

  // The PDF: hash, verification ID text, QR content
  r = await convenor.get(`${base}/certificates/${c1id}/download`)
  const pdf = r.buf
  check('convenor downloads the PDF; its SHA-256 equals the recorded fingerprint', r.status === 200 && pdf.subarray(0, 4).toString() === '%PDF' && createHash('sha256').update(pdf).digest('hex') === c1hash, msg(r))
  mkdirSync(LAB + '/feature-out', { recursive: true }); writeFileSync(LAB + '/feature-out/certificate.pdf', pdf)
  const qrs = await qrTextsInPdf(pdf)
  check('QR code in the generated PDF decodes to <APP_URL>/verify/<verification ID>', qrs.includes(`${ORIGIN}/verify/${c1token}`), JSON.stringify(qrs))
  check('PDF metadata carries the verification ID', pdf.toString('latin1').includes(c1token) || /Verification ID/.test(pdf.toString('latin1')), 'not found')

  // Public verification
  r = await anon.get(`/certificates/verify/${c1token}`)
  const body = JSON.stringify(r.json ?? {})
  check('public verification: valid, minimal fields', r.status === 200 && r.json.status === 'valid' && r.json.certificate.recipient_name === 'Asha Attendee' && r.json.certificate.conference_name, msg(r))
  check('no e-mail, ids, evidence or notes in the public answer', !body.includes('@') && !body.includes(c1id) && !body.includes(U.a1) && !/evidence|reason|email|phone/.test(body), body)
  check('public verification is not cached and not indexed', r.headers.get('cache-control') === 'no-store' && /noindex/.test(r.headers.get('x-robots-tag') ?? ''), `${r.headers.get('cache-control')} ${r.headers.get('x-robots-tag')}`)
  check('a local lab certificate is flagged as a local demonstration', r.json.local_demo === true, msg(r))
  r = await anon.get(`/certificates/verify/${randomBytes(24).toString('base64url')}`)
  check('forged verification ID: unrecognized', r.status === 200 && r.json.status === 'unrecognized' && !r.json.certificate, msg(r))
  r = await anon.get(`/certificates/verify/${encodeURIComponent("x' OR '1'='1")}`)
  check('malformed ID: unrecognized without a lookup', r.status === 200 && r.json.status === 'unrecognized', msg(r))
  r = await anon.get(`/certificates/verify/${c1id}`)
  check('the internal database id does not verify anything', r.status === 200 && r.json.status === 'unrecognized', msg(r))
  r = await anon.get(`/verify/${c1token}`)
  check('the existing /api/verify answer keeps its shape', r.status === 200 && JSON.stringify(Object.keys(r.json.result).sort()) === JSON.stringify(['certificate_number', 'certificate_type', 'conference_name', 'downloadable', 'issued_at', 'recipient_name', 'status', 'valid']), msg(r))

  // Manual override
  r = await convenor.post(`${base}/certificates/manual`, { user_id: U.a2, certificate_type: 'participation' })
  check('manual issue without a reason: 400', r.status === 400, msg(r))
  r = await staff.post(`${base}/certificates/manual`, { user_id: U.a2, certificate_type: 'participation', reason: 'Attended the workshop remotely' })
  check('staff cannot issue manually (403)', r.status === 403, msg(r))
  r = await convenor.post(`${base}/certificates/manual`, { user_id: U.o1, certificate_type: 'participation', reason: 'Not ours' })
  check('manual issue to someone outside this conference: 404', r.status === 404, msg(r))
  const man = await Promise.all(Array.from({ length: 5 }, () => convenor.post(`${base}/certificates/manual`, { user_id: U.a2, certificate_type: 'participation', reason: 'Attended the workshop remotely' })))
  check('5 simultaneous manual issues for one person: 1 created, 4 refused (409)', man.filter((x) => x.status === 201).length === 1 && man.filter((x) => x.status === 409).length === 4, man.map((x) => x.status).join(','))
  check('override stored with its reason and basis', sql(`SELECT CONCAT(issuance_basis,'|',JSON_UNQUOTE(JSON_EXTRACT(eligibility_evidence,'$.override_reason')),'|',JSON_EXTRACT(eligibility_evidence,'$.automatic_rule_met')) FROM certificates WHERE recipient_user_id='${U.a2}' AND certificate_type='participation'`) === 'manual_override|Attended the workshop remotely|false')

  // Reissue (correction) and revocation
  r = await staff.post(`${base}/certificates/${c1id}/reissue`, { reason: 'Name misspelt' })
  check('staff cannot reissue (403)', r.status === 403, msg(r))
  const re = await Promise.all([1, 2, 3].map(() => convenor.post(`${base}/certificates/${c1id}/reissue`, { reason: 'Name misspelt', recipient_name: 'Asha K. Attendee' })))
  check('3 simultaneous reissues of one certificate: 1 replacement, the rest refused', re.filter((x) => x.status === 201).length === 1 && re.filter((x) => x.status === 400).length === 2, re.map((x) => x.status).join(','))
  const newId = re.find((x) => x.status === 201)?.json?.id
  check('exactly one valid certificate for the key; the old row kept as revoked', sql(`SELECT COUNT(*) FROM certificates WHERE recipient_user_id='${U.a1}' AND certificate_type='participation' AND status='issued'`) === '1' && sql(`SELECT status FROM certificates WHERE id='${c1id}'`) === 'revoked')
  r = await anon.get(`/certificates/verify/${c1token}`)
  check('the replaced certificate verifies as revoked and superseded (not as the replacement)', r.json?.status === 'revoked' && r.json.certificate.superseded === true && r.json.certificate.recipient_name === 'Asha Attendee', msg(r))
  const newToken = sql(`SELECT verification_token FROM certificates WHERE id='${newId}'`)
  r = await anon.get(`/certificates/verify/${newToken}`)
  check('the replacement has a new ID, version 2 and the corrected name', newToken !== c1token && r.json?.status === 'valid' && r.json.certificate.version === 2 && r.json.certificate.recipient_name === 'Asha K. Attendee', msg(r))
  r = await convenor.get(`${base}/certificates/${newId}/history`)
  check('history shows both versions and the events', r.status === 200 && r.json.versions.length === 2 && r.json.events.some((e) => e.action === 'certificate.revoke'), msg(r))
  r = await convenor.post(`${base}/certificates/generate`, { certificate_type: 'participation' })
  check('bulk generate does not re-create revoked certificates', r.status === 200 && r.json.issued === 0, msg(r))
  r = await convenor.patch(`${base}/certificates/${newId}/revoke`, { reason: 'Issued in error' })
  check('convenor revokes the replacement', r.status === 200, msg(r))
  r = await anon.get(`/certificates/verify/${newToken}`)
  check('revoked certificate no longer verifies as valid; reason not disclosed', r.json?.status === 'revoked' && !JSON.stringify(r.json).includes('Issued in error'), msg(r))
  check('revocation records who', sql(`SELECT revoked_by IS NOT NULL FROM certificates WHERE id='${newId}'`) === '1')
  check('recipient notified in the app', Number(sql(`SELECT COUNT(*) FROM notifications WHERE user_id='${U.a1}' AND type='certificate'`)) >= 2)

  // Downloads by people
  await convenor.post(`${base}/certificates/release-now`)
  const a2cert = sql(`SELECT id FROM certificates WHERE recipient_user_id='${U.a2}' AND certificate_type='participation'`)
  r = await a2.get(`${base}/certificates/${a2cert}/download`)
  check('recipient downloads their released certificate', r.status === 200 && r.buf.subarray(0, 4).toString() === '%PDF', msg(r))
  r = await a1.get(`${base}/certificates/${a2cert}/download`)
  check("another participant cannot download it (403)", r.status === 403, msg(r))
  r = await o1.get(`${base}/certificates/${a2cert}/download`)
  check('a user of another conference cannot download it', r.status === 403, msg(r))
  r = await o1.get(`${base}/certificates`)
  check("another conference's user cannot list these certificates", r.status === 403, msg(r))

  // A name the certificate fonts cannot print (Bengali here) is refused, never issued with "?" (2026-12-21).
  // The name is written as hex so no command-line encoding can alter it.
  const A4 = 'f0000000-0000-4000-8000-000000000014'
  const a4name = sql(`SELECT full_name FROM users WHERE id='${A4}'`)
  sql(`UPDATE users SET full_name=CONVERT(UNHEX('${Buffer.from('আনন্দ সেন', 'utf8').toString('hex')}') USING utf8mb4) WHERE id='${A4}'`)
  const counter = () => sql(`SELECT current_value FROM conference_counters WHERE conference_id='${CONF}' AND counter_key='certificate'`)
  const before = counter()
  r = await convenor.post(`${base}/certificates/manual`, { user_id: A4, certificate_type: 'speaker', reason: 'Unprintable name check' })
  check('manual issue with a name the fonts cannot print: 400 naming the characters, nothing stored, no number used',
    r.status === 400 && /cannot print/.test(r.json?.error?.message ?? '') && sql(`SELECT COUNT(*) FROM certificates WHERE recipient_user_id='${A4}'`) === '0' && counter() === before, msg(r))
  await convenor.put(`${base}/sessions/${S3}/attendance-settings`, { required_for_certificate: false })
  r = await convenor.post(`${base}/certificates/generate`, { certificate_type: 'participation' })
  check('bulk generation leaves that person out, reports them, and still issues the others',
    r.status === 200 && (r.json.unprintable ?? []).some((u) => u.user_id === A4 && u.characters.includes('আ')) && sql(`SELECT COUNT(*) FROM certificates WHERE recipient_user_id='${A4}'`) === '0' && r.json.issued >= 1, msg(r))
  await convenor.put(`${base}/sessions/${S3}/attendance-settings`, { required_for_certificate: true })
  sql(`UPDATE users SET full_name=CONVERT(UNHEX('${Buffer.from(a4name, 'utf8').toString('hex')}') USING utf8mb4) WHERE id='${A4}'`)

}


// ------------------------------------------------------------------------------------------------------------
async function qa() {
  section = 'qa'
  const chair = await login('e2e-chair@example.com', 'session_chair')
  const staff = await login('e2e-staff@example.com', 'staff')
  const a2 = await login('feat-a2@example.com', 'attendee')
  const a3 = await login('feat-a3@example.com', 'attendee')
  const a4 = await login('feat-a4@example.com', 'attendee')
  const a5 = await login('feat-a5@example.com', 'attendee')
  const x1 = await login('feat-x1@example.com', 'attendee')
  const otherConvenor = await login('e2e-manager@example.com', 'convenor', 'feat-other')
  const base = `/conferences/${CONF}`
  const ask = (c, body, extra = {}) => c.post(`${base}/audience/sessions/${S1}/questions`, { body, ...extra })
  const live = (c) => c.get(`${base}/audience/sessions/${S1}/live`)
  const modLive = () => chair.get(`${base}/sessions/${S1}/live/moderate`)

  let r = await ask(a2, 'How was the sample size chosen?')
  check('registered attendee asks in the live session', r.status === 201 && r.json.message === 'Your question has been posted.', msg(r))
  const q1 = r.json?.id
  r = await ask(a2, 'How was the sample size chosen?')
  check('the same question twice is refused (409)', r.status === 409 || r.status === 429, msg(r))
  r = await ask(a5, 'Pending person question')
  check('a pending registration cannot ask (403)', r.status === 403, msg(r))
  r = await ask(a3, '<img src=x onerror=alert(1)><b>Bold</b> & "quoted" question?', { is_anonymous: true })
  check('HTML in a question is stored as plain text', r.status === 201 && !sql(`SELECT body FROM session_questions WHERE id='${r.json.id}'`).includes('<'), msg(r))
  const qAnon = r.json?.id
  r = await live(a2)
  const anon = r.json?.questions?.find((q) => q.id === qAnon)
  check('audience sees an anonymous question without a name', r.status === 200 && anon && anon.author_name === null && !('asked_by' in anon), msg(r))
  r = await modLive()
  const anonMod = r.json?.questions?.find((q) => q.id === qAnon)
  check('moderators see who asked an "anonymous" question (as the UI states)', r.status === 200 && anonMod?.is_anonymous === true && anonMod.asked_by === 'Chandra Attendee', msg(r))

  // Unauthorised moderation
  r = await a2.patch(`${base}/sessions/${S1}/questions/${q1}`, { status: 'hidden' })
  check('an attendee cannot moderate (403)', r.status === 403, msg(r))
  r = await staff.patch(`${base}/sessions/${S1}/questions/${q1}/highlight`, { highlighted: true })
  check('staff without the moderation right cannot moderate (403)', r.status === 403, msg(r))
  r = await chair.put(`${base}/sessions/${S3}/qa-settings`, { qa_state: 'open' })
  check("a chair cannot moderate another session (403)", r.status === 403, msg(r))
  r = await otherConvenor.patch(`/conferences/${OTHER}/sessions/${S1}/questions/${q1}`, { status: 'hidden' })
  check("another conference's convenor cannot moderate (404/403)", r.status === 404 || r.status === 403, msg(r))
  r = await otherConvenor.patch(`${base}/sessions/${S1}/questions/${q1}`, { status: 'hidden' })
  check("...not even through this conference's URL (403)", r.status === 403, msg(r))

  // Pre-moderation
  r = await chair.put(`${base}/sessions/${S1}/qa-settings`, { qa_premoderation: true })
  check('chair turns on approval before display', r.status === 200 && r.json.settings.qa_premoderation === true, msg(r))
  r = await ask(a4, 'Will the dataset be published?')
  check('new question waits for approval', r.status === 201 && /approves/.test(r.json.message), msg(r))
  const q4 = r.json?.id
  r = await live(a2)
  check('others do not see a pending question', !r.json.questions.some((q) => q.id === q4), msg(r))
  r = await live(a4)
  check('the asker sees their own pending question', r.json.questions.some((q) => q.id === q4 && q.status === 'pending'), msg(r))
  r = await a2.put(`${base}/audience/questions/${q4}/vote`)
  check('a pending question cannot be voted on (404)', r.status === 404, msg(r))
  r = await chair.patch(`${base}/sessions/${S1}/questions/${q4}/highlight`, { highlighted: true })
  check('a pending question cannot be highlighted (400)', r.status === 400, msg(r))
  r = await modLive()
  check('moderator sees the pending count', r.json.counts.pending === 1, msg(r))
  r = await chair.patch(`${base}/sessions/${S1}/questions/${q4}`, { status: 'visible' })
  check('chair approves it', r.status === 200, msg(r))
  r = await live(a2)
  check('approved question now visible to everyone', r.json.questions.some((q) => q.id === q4 && q.status === 'visible'), msg(r))
  await chair.put(`${base}/sessions/${S1}/qa-settings`, { qa_premoderation: false })

  // Upvotes: concurrency and duplicates
  const voters = [a2, a3, x1]
  const burst = await Promise.all(voters.flatMap((c) => [1, 2, 3].map(() => c.put(`${base}/audience/questions/${q4}/vote`))))
  const count = sql(`SELECT vote_count FROM session_questions WHERE id='${q4}'`), rows = sql(`SELECT COUNT(*) FROM session_question_votes WHERE question_id='${q4}'`)
  check('9 simultaneous upvotes from 3 people: count 3, 3 rows, no lost update', burst.every((x) => x.status === 200) && count === '3' && rows === '3', `${burst.map((x) => x.status)} count=${count} rows=${rows}`)
  r = await a4.put(`${base}/audience/questions/${q4}/vote`)
  check('cannot upvote your own question (400)', r.status === 400, msg(r))
  r = await a2.del(`${base}/audience/questions/${q4}/vote`)
  check('remove your own vote', r.status === 200 && r.json.vote_count === 2, msg(r))
  r = await chair.patch(`${base}/sessions/${S1}/questions/${q4}/highlight`, { highlighted: true })
  check('chair highlights the question', r.status === 200, msg(r))
  r = await live(a2)
  check('highlighted question is listed first', r.json.questions[0]?.id === q4 && r.json.questions[0].is_highlighted === true, msg(r))
  r = await chair.patch(`${base}/sessions/${S1}/questions/${q4}`, { status: 'answered' })
  check('mark as answered sets the answered time', r.status === 200 && sql(`SELECT answered_at IS NOT NULL FROM session_questions WHERE id='${q4}'`) === '1', msg(r))

  // Room open / close
  r = await chair.put(`${base}/sessions/${S1}/qa-settings`, { qa_state: 'closed' })
  check('chair closes the Q&A', r.status === 200 && r.json.settings.qa_state === 'closed', msg(r))
  r = await ask(x1, 'Too late question?')
  check('asking in a closed room: 403', r.status === 403 && /closed/.test(r.json?.error?.message), msg(r))
  r = await x1.put(`${base}/audience/questions/${q1}/vote`)
  check('voting in a closed room: 403', r.status === 403, msg(r))
  r = await chair.put(`${base}/sessions/${S1}/qa-settings`, { qa_state: 'scheduled' })
  r = await ask(x1, '=1+1 formula question?')
  check('back to the schedule: open again', r.status === 201, msg(r))

  // History, export, display
  r = await chair.get(`${base}/sessions/${S1}/questions/history`)
  check('moderation history lists approvals, highlights and answers', r.status === 200 && ['qa.question_moderated', 'qa.question_highlighted'].every((a) => r.json.history.some((h) => h.action === a)), msg(r))
  r = await chair.get(`${base}/sessions/${S1}/questions/export.csv`)
  const csv = r.buf?.toString('utf8') ?? ''
  check('Q&A export: anonymous stays anonymous, formulas neutralised', r.status === 200 && csv.includes('Anonymous') && !csv.includes('Chandra') && csv.includes(`"'=1+1`), csv.slice(0, 400))
  r = await a2.get(`${base}/sessions/${S1}/questions/export.csv`)
  check('attendee cannot export (403)', r.status === 403, msg(r))
  r = await chair.get(`${base}/sessions/${S1}/live/display`)
  const disp = JSON.stringify(r.json ?? {})
  check('projector view: approved questions only, no names at all', r.status === 200 && !/author_name|asked_by|Bikash|Chandra|Deepa/.test(disp) && r.json.questions.every((q) => q.status === 'visible'), disp.slice(0, 300))
  r = await a2.get(`${base}/sessions/${S1}/live/display`)
  check('attendees cannot open the projector view (403)', r.status === 403, msg(r))
  r = await a2.get(`${base}/audience/sessions/${S4}/live`)
  check('a session of another conference is not reachable (404)', r.status === 404, msg(r))
}

// ------------------------------------------------------------------------------------------------------------
async function polls() {
  section = 'polls'
  const chair = await login('e2e-chair@example.com', 'session_chair')
  const convenor = await login('e2e-convenor@example.com', 'convenor')
  const people = await Promise.all(['a1', 'a2', 'a3', 'a4', 'x1'].map((k) => login(`feat-${k}@example.com`, 'attendee')))
  const [a1, a2, a3, a4, x1] = people
  const a5 = await login('feat-a5@example.com', 'attendee')
  const o1 = await login('feat-o1@example.com', 'attendee', 'feat-other')
  const base = `/conferences/${CONF}`, pbase = `${base}/sessions/${S1}/polls`
  const body = { question: 'Which method do you use?', options: ['Survey', 'Interview', 'Experiment'], results_visibility: 'after_close' }

  let r = await a2.post(pbase, body)
  check('an attendee cannot create a poll (403)', r.status === 403, msg(r))
  r = await chair.post(pbase, { ...body, options: ['Only one'] })
  check('a poll needs two options (400)', r.status === 400, msg(r))
  r = await chair.post(pbase, { ...body, options: ['Same', 'same'] })
  check('duplicate options refused (400)', r.status === 400, msg(r))
  r = await chair.post(pbase, { ...body, question: '<script>alert(1)</script>Which method?' })
  check('chair creates a draft poll; HTML stripped', r.status === 201 && !sql(`SELECT question FROM session_polls WHERE id='${r.json.id}'`).includes('<'), msg(r))
  const p1 = r.json?.id
  r = await chair.put(`${pbase}/${p1}`, body)
  check('a draft can be edited', r.status === 200, msg(r))
  r = await a2.get(`${base}/audience/sessions/${S1}/live`)
  check('audience does not see a draft', r.status === 200 && (r.json.poll === null || r.json.poll.id !== p1), msg(r))
  r = await chair.post(`${pbase}/${p1}/open`)
  check('chair opens voting', r.status === 200, msg(r))
  r = await chair.put(`${pbase}/${p1}`, { ...body, options: ['Survey', 'Interview', 'Changed'] })
  check('an opened poll cannot be edited (409)', r.status === 409, msg(r))
  let trig = ''
  try { sql(`UPDATE session_poll_options SET label='Tampered' WHERE poll_id='${p1}' AND position=1`) } catch (e) { trig = String(e) }
  check('database trigger refuses to change options of an opened poll', /cannot change after the poll has been opened/.test(trig), trig)
  r = await chair.post(pbase, { question: 'Second poll?', options: ['Yes', 'No'] })
  const p2 = r.json?.id
  r = await chair.post(`${pbase}/${p2}/open`)
  check('only one open poll per session (409)', r.status === 409, msg(r))

  const opts = JSON.parse(`[${sql(`SELECT GROUP_CONCAT(JSON_QUOTE(id) ORDER BY position) FROM session_poll_options WHERE poll_id='${p1}'`)}]`)
  r = await a2.get(`${base}/audience/sessions/${S1}/live`)
  check('audience sees the open poll without totals (results after close)', r.json.poll?.id === p1 && r.json.poll.results_visible === false && r.json.poll.options.every((o) => !('votes' in o)), msg(r))
  r = await a2.put(`${base}/audience/polls/${p1}/vote`, { option_ids: [opts[0]] })
  check('vote recorded with confirmation', r.status === 200 && /recorded/.test(r.json.message), msg(r))
  r = await a2.put(`${base}/audience/polls/${p1}/vote`, { option_ids: [opts[1]] })
  check('second vote refused when changes are not allowed (409 already_voted)', r.status === 409 && r.json?.error?.code === 'already_voted', msg(r))
  r = await a3.put(`${base}/audience/polls/${p1}/vote`, { option_ids: [opts[0], opts[1]] })
  check('two answers on a single-choice poll: 400', r.status === 400, msg(r))
  const p2opt = sql(`SELECT id FROM session_poll_options WHERE poll_id='${p2}' LIMIT 1`)
  r = await a3.put(`${base}/audience/polls/${p1}/vote`, { option_ids: [p2opt] })
  check("an option of another poll: 400", r.status === 400, msg(r))
  r = await a5.put(`${base}/audience/polls/${p1}/vote`, { option_ids: [opts[0]] })
  check('pending registration cannot vote (403)', r.status === 403, msg(r))
  r = await o1.put(`${base}/audience/polls/${p1}/vote`, { option_ids: [opts[0]] })
  check("another conference's attendee cannot vote (403)", r.status === 403, msg(r))
  const dup = await Promise.all(opts.flatMap((o) => [a3, a3].map((c) => c.put(`${base}/audience/polls/${p1}/vote`, { option_ids: [o] }))))
  check('6 simultaneous votes by one person: exactly 1 ballot, 1 vote', dup.filter((x) => x.status === 200).length === 1 && sql(`SELECT COUNT(*) FROM session_poll_votes WHERE poll_id='${p1}' AND user_id='f0000000-0000-4000-8000-000000000013'`) === '1', dup.map((x) => x.status).join(','))
  const all = await Promise.all([a1, a4, x1].map((c, i) => c.put(`${base}/audience/polls/${p1}/vote`, { option_ids: [opts[i % 3]] })))
  check('several participants voting at once: all recorded', all.every((x) => x.status === 200), all.map((x) => x.status).join(','))
  r = await chair.get(`${base}/sessions/${S1}/live/moderate`)
  const modPoll = r.json?.polls?.find((p) => p.id === p1)
  check('moderator sees live totals; totals match the ballots', modPoll && modPoll.ballots === 5 && modPoll.options.reduce((n, o) => n + o.votes, 0) === 5, JSON.stringify(modPoll))
  check('no voter identities in any poll answer', !JSON.stringify(r.json.polls).includes('f0000000-0000-4000-8000-0000000000'), 'user ids present')
  r = await chair.post(`${pbase}/${p1}/close`)
  check('chair closes voting', r.status === 200, msg(r))
  r = await a2.get(`${base}/audience/sessions/${S1}/live`)
  check('after closing, the audience sees the totals and their own choice', r.json.poll?.id === p1 && r.json.poll.results_visible === true && r.json.poll.options.reduce((n, o) => n + o.votes, 0) === 5 && r.json.poll.my_choices[0] === opts[0], msg(r))
  r = await a4.put(`${base}/audience/polls/${p1}/vote`, { option_ids: [opts[2]] })
  check('vote after closing: 409 poll_closed', r.status === 409 && r.json?.error?.code === 'poll_closed', msg(r))
  r = await chair.post(`${pbase}/${p1}/open`)
  check('a closed poll cannot be reopened (409)', r.status === 409, msg(r))
  try { trig = ''; sql(`UPDATE session_polls SET status='open' WHERE id='${p1}'`) } catch (e) { trig = String(e) }
  check('database trigger refuses to reopen a closed poll', /earlier state/.test(trig), trig)

  // Closing while votes are being submitted
  await chair.del(`${pbase}/${p2}`)
  r = await chair.post(pbase, { question: 'Race poll?', options: ['A', 'B'], allow_vote_change: true, results_visibility: 'live' })
  const p3 = r.json?.id
  await chair.post(`${pbase}/${p3}/open`)
  const p3opts = sql(`SELECT id FROM session_poll_options WHERE poll_id='${p3}' ORDER BY position`).split('\n')
  const racing = [...people.map((c, i) => c.put(`${base}/audience/polls/${p3}/vote`, { option_ids: [p3opts[i % 2]] })), chair.post(`${pbase}/${p3}/close`), ...people.map((c) => c.put(`${base}/audience/polls/${p3}/vote`, { option_ids: [p3opts[1]] }))]
  const raced = await Promise.all(racing)
  const late = sql(`SELECT COUNT(*) FROM session_poll_votes v JOIN session_polls p ON p.id=v.poll_id WHERE p.id='${p3}' AND v.created_at > p.closed_at`)
  const ok3 = raced.filter((x, i) => i !== 5 && x.status === 200).length, closed3 = raced.filter((x, i) => i !== 5 && x.status === 409).length
  check('closing during voting: no vote recorded after the close; every request answered 200 or 409', raced[5].status === 200 && late === '0' && ok3 + closed3 === 10, `ok=${ok3} closed=${closed3} late=${late} close=${raced[5].status}`)
  const ballots3 = Number(sql(`SELECT COUNT(*) FROM session_poll_ballots WHERE poll_id='${p3}'`)), votes3 = Number(sql(`SELECT COUNT(*) FROM session_poll_votes WHERE poll_id='${p3}'`))
  check('...and one vote per ballot on the single-choice poll (vote changes replaced, not added)', ballots3 === votes3 && ballots3 <= 5, `${ballots3} ballots ${votes3} votes`)

  // Multiple choice with a limit, vote change, hidden results
  r = await chair.post(pbase, { question: 'Pick up to two topics', options: ['AI', 'Health', 'Energy', 'Water'], allow_multiple: true, max_choices: 2, allow_vote_change: true, results_visibility: 'hidden' })
  const p4 = r.json?.id
  await chair.post(`${pbase}/${p4}/open`)
  const p4opts = sql(`SELECT id FROM session_poll_options WHERE poll_id='${p4}' ORDER BY position`).split('\n')
  r = await a2.put(`${base}/audience/polls/${p4}/vote`, { option_ids: p4opts.slice(0, 3) })
  check('more than the allowed choices: 400', r.status === 400, msg(r))
  r = await a2.put(`${base}/audience/polls/${p4}/vote`, { option_ids: p4opts.slice(0, 2) })
  const r2 = await a2.put(`${base}/audience/polls/${p4}/vote`, { option_ids: [p4opts[3]] })
  check('multiple choice, then a permitted change replaces the earlier choices', r.status === 200 && r2.status === 200 && sql(`SELECT GROUP_CONCAT(option_id) FROM session_poll_votes WHERE poll_id='${p4}' AND user_id='f0000000-0000-4000-8000-000000000012'`) === p4opts[3], msg(r2))
  r = await a3.get(`${base}/audience/sessions/${S1}/live`)
  check('hidden results: the audience sees no totals', r.json.poll?.id === p4 && r.json.poll.options.every((o) => !('votes' in o)), msg(r))
  r = await chair.get(`${base}/sessions/${S1}/live/display`)
  check('projector respects hidden results too', r.json.poll?.id === p4 && r.json.poll.options.every((o) => !('votes' in o)), msg(r))
  r = await chair.patch(`${pbase}/${p4}/visibility`, { results_visibility: 'live' })
  r = await chair.get(`${base}/sessions/${S1}/live/display`)
  check('after switching to live results, the projector shows totals', r.json.poll?.options?.some((o) => o.votes === 1), msg(r))
  r = await chair.get(`${pbase}/${p1}/export.csv`)
  const csv = r.buf?.toString('utf8') ?? ''
  check('poll export has totals only', r.status === 200 && csv.includes('Ballots') && !/Bikash|Asha|@example/.test(csv), csv.slice(0, 300))
  r = await chair.del(`${pbase}/${p1}`)
  check('an opened poll cannot be deleted (kept as a record)', r.status === 409, msg(r))
  r = await convenor.get(`${pbase}`)
  check('convenor sees the poll history of the session', r.status === 200 && r.json.polls.length >= 3, msg(r))
  check('poll actions audited', Number(sql(`SELECT COUNT(*) FROM audit_logs WHERE entity_type='session_polls' AND conference_id='${CONF}'`)) >= 8)
}


// ------------------------------------------------------------------------------------------------------------
// Phase 27: the whole journey through the real endpoints, on the synthetic conference (feat-conf, free).
async function demo() {
  section = 'demo'
  const { qrTextsInPdf } = await import('./pdf-qr.mjs')
  const base = `/conferences/${CONF}`
  const email = `demo-${randomBytes(4).toString('hex')}@example.com`
  const step = (n, name, ok, detail) => check(`${String(n).padStart(2, '0')} ${name}`, ok, detail)
  // Its own room and live session, so earlier sections' state (open polls, required sessions) does not matter.
  const D1 = 'f0000000-0000-4000-8000-000000000082'
  sql(`INSERT IGNORE INTO rooms (id, conference_id, name) VALUES ('f0000000-0000-4000-8000-000000000081', '${CONF}', 'Demo Hall');
       INSERT IGNORE INTO conference_sessions (id, conference_id, room_id, title, session_type, starts_at, ends_at, status)
       VALUES ('${D1}', '${CONF}', 'f0000000-0000-4000-8000-000000000081', 'Demonstration Session', 'paper', UTC_TIMESTAMP(3) - INTERVAL 15 MINUTE, UTC_TIMESTAMP(3) + INTERVAL 75 MINUTE, 'published');`)
  // 1-2. Register (free conference: the existing workflow confirms at once).
  const anon = new Client('demo')
  const phone = '9800' + String(Math.floor(Math.random() * 1e6)).padStart(6, '0') // synthetic
  let r = await anon.post('/auth/register', { full_name: 'Demo Participant', email, phone, password: PASSWORD, requested_role: 'attendee', conference_id: CONF, category_id: 'f0000000-0000-4000-8000-000000000021' })
  const reg = sql(`SELECT CONCAT(r.id,' ',r.status,' ',u.id) FROM registrations r JOIN users u ON u.id=r.user_id WHERE u.email='${email}'`).split(' ')
  step(1, 'participant registers', [200, 201].includes(r.status) && reg.length === 3, msg(r))
  step(2, 'registration confirmed by the existing workflow (free conference)', reg[1] === 'confirmed', reg.join(' '))
  const me = await login(email, 'attendee')
  const staff = await login('e2e-staff@example.com', 'staff'), convenor = await login('e2e-convenor@example.com', 'convenor')
  const others = await Promise.all(['a2', 'a3'].map((k) => login(`feat-${k}@example.com`, 'attendee')))
  // 3. Digital QR ticket
  r = await me.get(`/conferences/feat-conf/my-ticket`)
  step(3, 'participant receives a digital QR ticket', r.status === 200 && String(r.json?.qr_data_url).startsWith('data:image/png') && r.json.holder.full_name === 'Demo Participant', msg(r))
  const ticket = token(reg[0])
  // 4-5. Scan, duplicate
  r = await staff.post(`${base}/checkin`, { qr_token: `${ORIGIN}/checkin/${ticket}` })
  step(4, 'authorised staff scans the ticket', r.status === 200, msg(r))
  r = await staff.post(`${base}/checkin`, { qr_token: ticket })
  step(5, 'duplicate scan prevented', r.status === 409, msg(r))
  // 6. Session attendance
  r = await staff.post(`${base}/sessions/${D1}/checkin`, { qr_token: ticket })
  step(6, 'participant attends a session (session check-in)', r.status === 200, msg(r))
  // 7-9. Question, approval, upvotes
  await convenor.put(`${base}/sessions/${D1}/qa-settings`, { qa_premoderation: true, qa_state: 'open' })
  r = await me.post(`${base}/audience/sessions/${D1}/questions`, { body: 'How will the results be shared with participants?' })
  const qid = r.json?.id
  step(7, 'participant submits a question (held for moderation)', r.status === 201 && sql(`SELECT status FROM session_questions WHERE id='${qid}'`) === 'pending', msg(r))
  r = await convenor.patch(`${base}/sessions/${D1}/questions/${qid}`, { status: 'visible' })
  step(8, 'moderator approves the question', r.status === 200, msg(r))
  const ups = await Promise.all(others.map((c) => c.put(`${base}/audience/questions/${qid}/vote`)))
  step(9, 'other participants upvote it', ups.every((x) => x.status === 200) && sql(`SELECT vote_count FROM session_questions WHERE id='${qid}'`) === '2', ups.map((x) => x.status).join(','))
  // 10-12. Poll
  r = await convenor.post(`${base}/sessions/${D1}/polls`, { question: 'Was this session useful?', options: ['Very', 'Somewhat', 'Not really'], results_visibility: 'live' })
  const pid = r.json?.id
  const popen = await convenor.post(`${base}/sessions/${D1}/polls/${pid}/open`)
  step(10, 'moderator creates and opens a poll', r.status === 201 && popen.status === 200, msg(popen))
  const opts = sql(`SELECT id FROM session_poll_options WHERE poll_id='${pid}' ORDER BY position`).split('\n')
  const votes = await Promise.all([me, ...others].map((c, i) => c.put(`${base}/audience/polls/${pid}/vote`, { option_ids: [opts[i === 2 ? 1 : 0]] })))
  step(11, 'participants submit votes', votes.every((x) => x.status === 200), votes.map((x) => x.status).join(','))
  r = await convenor.get(`${base}/sessions/${D1}/live/display`)
  step(12, 'live results displayed (projector view)', r.status === 200 && r.json.poll?.ballots === 3 && r.json.poll.options[0].votes === 2 && r.json.poll.options[1].votes === 1, msg(r))
  await convenor.post(`${base}/sessions/${D1}/polls/${pid}/close`)
  await convenor.put(`${base}/sessions/${D1}/qa-settings`, { qa_premoderation: false, qa_state: 'scheduled' })
  // 13-15. Eligibility (the demonstration session is the required one), issue, download
  await convenor.put(`${base}/sessions/${S3}/attendance-settings`, { required_for_certificate: false })
  await convenor.put(`${base}/sessions/${D1}/attendance-settings`, { required_for_certificate: true })
  r = await convenor.get(`${base}/certificates/eligibility?user_id=${reg[2]}`)
  const eligibleNow = r.status === 200 && r.json.eligible === true
  step(13, 'attendance eligibility evaluated (eligible)', eligibleNow, msg(r))
  r = await convenor.post(`${base}/certificates/generate`, { certificate_type: 'participation' })
  const cert = sql(`SELECT CONCAT(id,' ',verification_token) FROM certificates WHERE recipient_user_id='${reg[2]}' AND certificate_type='participation' AND status='issued'`).split(' ')
  step(14, 'authorised certificate issued', r.status === 200 && cert.length === 2, msg(r))
  await convenor.post(`${base}/certificates/release-now`)
  r = await me.get(`${base}/certificates/${cert[0]}/download`)
  step(15, 'participant downloads the certificate', r.status === 200 && r.buf.subarray(0, 4).toString() === '%PDF', msg(r))
  // 16. QR verification from the PDF itself
  const qr = (await qrTextsInPdf(r.buf)).find((t) => t.includes('/verify/'))
  const vid = qr?.split('/verify/')[1]
  const v = await new Client('verifier').get(`/certificates/verify/${vid}`)
  step(16, 'certificate QR (decoded from the PDF) verifies as valid', vid === cert[1] && v.json?.status === 'valid' && v.json.certificate.recipient_name === 'Demo Participant', `${qr} ${msg(v)}`)
  // 17-18. Revoke and verify again
  r = await convenor.patch(`${base}/certificates/${cert[0]}/revoke`, { reason: 'Demonstration of revocation' })
  step(17, 'authorised staff revokes the synthetic certificate', r.status === 200, msg(r))
  r = await new Client('verifier2').get(`/certificates/verify/${vid}`)
  step(18, 'verification now shows revoked', r.json?.status === 'revoked', msg(r))
}

// Enumeration: the public verification endpoint is rate limited per address (60 per 10 minutes). Runs last,
// because it uses up this address's allowance.
async function enumeration() {
  section = 'enumeration'
  const anon = new Client('guesser')
  let limited = 0
  for (let i = 0; i < 70; i++) { const x = await anon.get(`/certificates/verify/${randomBytes(24).toString('base64url')}`); if (x.status === 429) limited++ }
  check('bulk guessing of verification IDs is rate limited (429 after 60 attempts)', limited >= 5, `${limited} limited`)
}

const sections = { attendance, certificates, qa, polls, demo, enumeration }
const wanted = process.argv.slice(2).length ? process.argv.slice(2) : Object.keys(sections)
for (const name of wanted) {
  try { await sections[name]() } catch (e) { section = name; check('section ran to the end', false, e.stack) }
}
const failed = results.filter((r) => !r.ok)
mkdirSync(LAB + '/feature-out', { recursive: true })
writeFileSync(LAB + `/feature-out/api-${wanted.join('-')}.json`, JSON.stringify({ at: new Date().toISOString(), results }, null, 1))
console.log(`\n${results.length - failed.length}/${results.length} passed`)
process.exit(failed.length ? 1 : 0)
