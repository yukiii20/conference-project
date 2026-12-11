// User acceptance testing (UAT): prepares one synthetic conference with a test account for every role, on the Docker
// TEST copy only (http://localhost:8090, synthetic database conference_cms_scale, every email caught by the local
// catcher at http://localhost:8026; the test copy sends only to @example.com / @example.test / @test.local).
// It refuses to run against anything else, so it can never touch the live copy (8080) or real people.
//
//   node scripts/uat-setup.mjs            creates "UAT Conference 2027" (slug uat-2027) and the accounts; if it
//                                         already exists, only checks that every account can sign in
//
// The conference is left at the START of its lifecycle (published, tracks, review settings, fee, room, open
// submission and registration windows). Papers, reviews, decisions, payments, the programme and certificates are
// what the testers do (UAT_GUIDE.md). Reset afterwards: restore the "UAT baseline" backup (UAT_GUIDE.md section 7).
import { spawnSync } from 'node:child_process'
import { readFileSync } from 'node:fs'
import path from 'node:path'

const HOME = path.join(process.env.LOCALAPPDATA, 'ConferenceCMS', 'scalable')
const setting = (k, d) => readFileSync(path.join(HOME, 'scalable.env'), 'utf8').match(new RegExp(`^${k}=(.*)$`, 'm'))?.[1].trim() || d
const BASE = `http://localhost:${setting('CMS_PORT', '8090')}`, MAIL = `http://localhost:${setting('MAIL_PORT', '8026')}`
if (setting('DB_NAME', '') !== 'conference_cms_scale' || (await fetch(`${BASE}/api/conferences/e2e-conf`).catch(() => ({}))).status !== 200) {
  console.log(`Refusing: ${BASE} is not the test copy.`); process.exit(2)
}
const DOCKER = process.platform === 'win32' ? 'C:\\Program Files\\Docker\\Docker\\resources\\bin\\docker.exe' : 'docker'
// Fresh sign-in counters (rl:* keys only; the limits themselves are unchanged): this run signs in many times.
const flushRateLimits = () => spawnSync(DOCKER, ['exec', 'cms-scalable-redis-1', 'sh', '-c', 'REDISCLI_AUTH=$REDIS_PASSWORD redis-cli --scan --pattern "rl:*" | xargs -r -n 100 env REDISCLI_AUTH=$REDIS_PASSWORD redis-cli DEL > /dev/null'])
flushRateLimits()

// Synthetic, shared by every UAT account, printed in UAT_GUIDE.md. Valid only on the test copy.
const UAT_PASSWORD = 'UatTest!2027'
const SEED_ADMIN = { email: 'e2e-admin@example.com', password: 'Str0ng!Pass1' }   // the test copy's own fixture
const SLUG = 'uat-2027'
const ACCOUNTS = [
  { key: 'superadmin', email: 'uat-superadmin@example.com', name: 'UAT Super Admin', role: 'super_admin', phone: '9800000101' },
  // Platform administrator without super-administrator rights (cannot manage other administrators).
  { key: 'admin', email: 'uat-admin@example.com', name: 'UAT Platform Administrator', role: 'admin', phone: '9800000112' },
  { key: 'convenor', email: 'uat-convenor@example.com', name: 'UAT Convenor', role: 'convenor', phone: '9800000102' },
  { key: 'manager', email: 'uat-manager@example.com', name: 'UAT Manager', role: 'manager', phone: '9800000103' },
  { key: 'staff', email: 'uat-staff@example.com', name: 'UAT Check-in Staff', role: 'staff', phone: '9800000104' },
  { key: 'chair', email: 'uat-chair@example.com', name: 'UAT Session Chair', role: 'session_chair', phone: '9800000105' },
  { key: 'reviewer1', email: 'uat-reviewer1@example.com', name: 'UAT Reviewer One', role: 'reviewer', phone: '9800000106' },
  { key: 'reviewer2', email: 'uat-reviewer2@example.com', name: 'UAT Reviewer Two', role: 'reviewer', phone: '9800000107' },
  { key: 'author1', email: 'uat-author1@example.com', name: 'UAT Author One', role: 'author', phone: '9800000108' },
  { key: 'author2', email: 'uat-author2@example.com', name: 'UAT Author Two', role: 'author', phone: '9800000109' },
  { key: 'attendee1', email: 'uat-attendee1@example.com', name: 'UAT Attendee One', role: 'attendee', phone: '9800000110' },
  { key: 'attendee2', email: 'uat-attendee2@example.com', name: 'UAT Attendee Two', role: 'attendee', phone: '9800000111' },
]

const day = (n) => new Date(Date.now() + n * 86400000).toISOString().slice(0, 10)
const iso = (ms) => new Date(Date.now() + ms).toISOString()
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))
let failed = 0
const step = (name, ok, info = '') => { if (!ok) failed++; console.log(`${ok ? 'OK  ' : 'FAIL'}  ${name}${info === '' ? '' : `  (${info})`}`); return ok }

class Session {
  cookie = ''
  async req(method, p, body) {
    const r = await fetch(BASE + '/api' + p, {
      method, redirect: 'manual',
      headers: { origin: BASE, accept: 'application/json', ...(this.cookie ? { cookie: this.cookie } : {}), ...(body !== undefined ? { 'content-type': 'application/json' } : {}) },
      body: body === undefined ? undefined : JSON.stringify(body),
    })
    for (const c of r.headers.getSetCookie?.() ?? []) { const kv = c.split(';')[0]; this.cookie = [...this.cookie.split('; ').filter((x) => x && !x.startsWith(kv.split('=')[0] + '=')), kv].join('; ') }
    const text = await r.text(); let json = null; try { json = JSON.parse(text) } catch { }
    return { status: r.status, json, text }
  }
  get = (p) => this.req('GET', p); post = (p, b) => this.req('POST', p, b ?? {}); put = (p, b) => this.req('PUT', p, b); patch = (p, b) => this.req('PATCH', p, b)
}
const err = (r) => `HTTP ${r.status} ${r.json?.error?.message ?? ''}`.trim()
async function mailTo(email, wait = 60) {
  for (let i = 0; i < wait; i++) {
    const list = (await (await fetch(`${MAIL}/api/v1/search?query=${encodeURIComponent(`to:"${email}"`)}`)).json()).messages ?? []
    if (list.length) return list
    await sleep(1000)
  }
  return []
}
async function signInAll() {
  flushRateLimits()
  console.log('\n== Sign-in check (every account, its own role)')
  for (const a of ACCOUNTS) {
    const s = new Session()
    const r = ['super_admin', 'admin'].includes(a.role)
      ? await s.post('/auth/admin-login', { email: a.email, password: UAT_PASSWORD })
      : await s.post('/auth/login', { email: a.email, password: UAT_PASSWORD, role: a.role, conference: SLUG })
    step(`${a.email} signs in as ${a.role}`, r.status === 200, err(r))
  }
}

// Platform accounts: signed up as attendees of the UAT conference (a real sign-up path), then given admin rights by
// the test copy's own Super Admin; the super administrator also gets super rights. Missing ones are added on re-runs.
async function ensurePlatformAccounts(admin, conferenceId, categoryId) {
  const list = async () => (await admin.get('/admin/admins')).json?.admins ?? []
  for (const a of ACCOUNTS.filter((x) => ['super_admin', 'admin'].includes(x.role))) {
    let row = (await list()).find((x) => x.email === a.email)
    if (!row) {
      const reg = await anon.post('/auth/register', { full_name: a.name, email: a.email, password: UAT_PASSWORD, phone: a.phone, requested_role: 'attendee', conference_id: conferenceId, category_id: categoryId })
      step(`${a.email} account created`, reg.status === 201 || reg.status === 409, err(reg))
      const grant = await admin.post('/admin/admins', { email: a.email })
      step(`${a.email}: platform administrator access granted`, grant.status === 200, err(grant))
      row = (await list()).find((x) => x.email === a.email)
    }
    if (a.role === 'super_admin' && row && !row.is_super_admin) {
      const sup = await admin.post(`/admin/admins/${row.id}/super`)
      step(`${a.email}: super administrator access granted`, sup.status === 200, err(sup))
    }
  }
}

const anon = new Session()
const existing = await anon.get(`/conferences/${SLUG}`)
if (existing.status === 200) {
  console.log(`"${SLUG}" already exists on the test copy: nothing created except missing platform accounts.`)
  const admin = new Session()
  step('the test copy Super Admin signs in', (await admin.post('/auth/admin-login', SEED_ADMIN)).status === 200) || process.exit(1)
  const confId = existing.json?.conference?.id ?? existing.json?.id
  const cats = (await anon.get(`/conferences/${confId}/registration-categories/public`)).json?.categories ?? []
  await ensurePlatformAccounts(admin, confId, cats[0]?.id)
  await signInAll()
  console.log(failed ? `\n${failed} problem(s).` : '\nReady.'); process.exit(failed ? 1 : 0)
}

console.log(`== Creating the UAT conference on ${BASE} (synthetic)`)
const admin = new Session()
step('the test copy Super Admin signs in', (await admin.post('/auth/admin-login', SEED_ADMIN)).status === 200) || process.exit(1)
const created = await admin.post('/admin/conferences', {
  name: 'UAT Conference 2027', short_name: 'UAT 2027', code: 'UAT2027', slug: SLUG,
  start_date: day(45), end_date: day(46), city: 'Kathmandu', country: 'np', timezone: 'Asia/Kathmandu',
})
step('conference created', created.status === 201, err(created)) || process.exit(1)
const conf = created.json.id, C = `/conferences/${conf}`

const convenorAcct = ACCOUNTS.find((a) => a.role === 'convenor')
const inv = await admin.post(`/admin/conferences/${conf}/convenor-invite`, { email: convenorAcct.email, full_name: convenorAcct.name, phone: convenorAcct.phone })
step('convenor invited', inv.status === 200 && inv.json?.invited === true, err(inv))
const invMail = await mailTo(convenorAcct.email)
const invBody = invMail.length ? await (await fetch(`${MAIL}/api/v1/message/${invMail[0].ID}`)).json() : {}
const link = `${invBody.Text ?? ''} ${invBody.HTML ?? ''}`.match(/https?:\/\/[^\s"'<>()]+\/set-password\?[^\s"'<>()]+/)?.[0]?.replace(/&amp;/g, '&')
step('invitation email caught by the test catcher', Boolean(link?.startsWith(BASE)), link ? new URL(link).origin : 'no link')
const accepted = await anon.post('/auth/accept-invitation', { token: link ? new URL(link).searchParams.get('token') : '', password: UAT_PASSWORD, conference: SLUG })
step('convenor password set', accepted.status === 200, err(accepted))
const convenor = new Session()
step('convenor signs in', (await convenor.post('/auth/login', { email: convenorAcct.email, password: UAT_PASSWORD, role: 'convenor', conference: SLUG })).status === 200) || process.exit(1)

for (const name of ['Artificial Intelligence', 'Sustainable Engineering']) {
  const t = await convenor.post(`${C}/tracks`, { name })
  step(`track "${name}"`, t.status === 201, err(t))
}
const keys = ['review_mode', 'reviews_required', 'max_submissions_per_author', 'max_abstract_words', 'max_file_size_mb', 'allowed_file_types',
  'authors_see_review_comments', 'bidding_enabled', 'bidding_start_at', 'bidding_end_at', 'registration_requires_payment',
  'session_attendance_enabled', 'certificate_min_sessions', 'default_currency', 'review_reminders_enabled', 'review_reminder_days_before', 'review_overdue_reminder_enabled']
const current = (await convenor.get(`${C}/settings`)).json?.settings ?? {}
const wanted = Object.fromEntries(keys.map((k) => [k, current[k]]))
Object.assign(wanted, { review_mode: 'double_blind', reviews_required: 2, authors_see_review_comments: true, registration_requires_payment: true, default_currency: 'NPR', bidding_enabled: false })
const st = await convenor.patch(`${C}/settings`, wanted)
step('settings: double-blind, 2 reviews per paper, paid registration in NPR', st.status === 200, err(st))
const dl = await convenor.put(`${C}/deadlines`, { deadlines: [
  { deadline_type: 'abstract_submission', opens_at: iso(-3600000), closes_at: iso(21 * 86400000) },
  { deadline_type: 'registration', opens_at: iso(-3600000), closes_at: iso(44 * 86400000) },
] })
step('submission window open 21 days, registration 44 days', dl.status === 200, err(dl))
const pub = await admin.post(`/admin/conferences/${conf}/publish`)
step('conference published', pub.status === 200, err(pub))

const categories = (await convenor.get(`${C}/registration-categories/public`)).json?.categories ?? []
step('a registration category exists', categories.length > 0, `${categories.length}`)
for (const c of categories) {
  const f = await convenor.post(`${C}/registration-categories/${c.id}/fees`, { fee_type: 'regular', amount: 2500, currency: 'NPR', valid_from: '2020-01-01T00:00:00.000Z', valid_until: '2099-01-01T00:00:00.000Z', is_active: true })
  step(`fee NPR 2,500 for "${c.name ?? c.id}"`, f.status === 201, err(f))
}
const room = await convenor.post(`${C}/rooms`, { name: 'Main Hall', room_number: 'A101', building: 'UAT Block', floor: '1', capacity: 120, equipment: ['projector', 'microphone'], description: 'Synthetic room for UAT.' })
step('room "Main Hall"', room.status === 201, err(room))

console.log('\n== Accounts (sign-up as a real user would; the convenor approves role requests)')
for (const a of ACCOUNTS.filter((x) => !['convenor', 'super_admin', 'admin'].includes(x.role))) {
  const body = { full_name: a.name, email: a.email, password: UAT_PASSWORD, phone: a.phone, requested_role: a.role, conference_id: conf }
  if (a.role === 'attendee') body.category_id = categories[0]?.id
  const r = await anon.post('/auth/register', body)
  step(`${a.email} signs up as ${a.role}`, r.status === 201, err(r))
}
const pending = (await convenor.get(`${C}/role-requests?status=pending`)).json?.requests ?? []
for (const q of pending) {
  const r = await convenor.post(`/role-requests/${q.id}/approve`)
  step(`role request ${q.role_code ?? q.requested_role ?? q.id} approved`, r.status === 200, err(r))
}
await ensurePlatformAccounts(admin, conf, categories[0]?.id)

await signInAll()
console.log(failed ? `\n${failed} problem(s): see above.` : `\nReady: ${BASE}/c/${SLUG}  (accounts: UAT_GUIDE.md section 3)`)
process.exit(failed ? 1 : 0)
