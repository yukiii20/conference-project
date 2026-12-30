// Complete conference lifecycle on the Docker TEST copy (synthetic data; every email is caught by the local catcher):
// one new conference from creation to archive, through the API the browser uses, with role boundaries checked on the
// way. Request bodies follow backend-php/tests/contract/scenarios (the verified API contract).
// It refuses to run against anything without the synthetic test conference, so it can never touch the live copy.
//   node scripts/lifecycle-check.mjs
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
// Fresh sign-in counters (rl:* keys only; the limit is unchanged): this run signs in many times from one address.
spawnSync(DOCKER, ['exec', 'cms-scalable-redis-1', 'sh', '-c', 'REDISCLI_AUTH=$REDIS_PASSWORD redis-cli --scan --pattern "rl:*" | xargs -r -n 100 env REDISCLI_AUTH=$REDIS_PASSWORD redis-cli DEL > /dev/null'])

const PASS = 'Str0ng!Pass1', NEW = 'Lifecycle!2026x'
const RUN = Date.now().toString(36), slug = `lc-${RUN}`
const day = (n) => new Date(Date.now() + n * 86400000).toISOString().slice(0, 10)
const iso = (ms) => new Date(Date.now() + ms).toISOString()
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))
let passed = 0, failed = 0
const check = (name, ok, info = '') => { ok ? passed++ : failed++; console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${info === '' ? '' : `  (${info})`}`) }
const section = (t) => console.log(`\n== ${t}`)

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
    return { status: r.status, json, text, type: r.headers.get('content-type') ?? '' }
  }
  get = (p) => this.req('GET', p); post = (p, b) => this.req('POST', p, b ?? {}); put = (p, b) => this.req('PUT', p, b); patch = (p, b) => this.req('PATCH', p, b); del = (p, b) => this.req('DELETE', p, b)
}
const login = async (email, password, role, conference) => { const s = new Session(); const r = await s.post('/auth/login', { email, password, role, conference }); return [s, r.status] }
async function mailTo(email, subjectHint = '', wait = 60) {
  for (let i = 0; i < wait; i++) {
    const list = (await (await fetch(`${MAIL}/api/v1/search?query=${encodeURIComponent(`to:"${email}"`)}`)).json()).messages ?? []
    const m = list.filter((x) => !subjectHint || (x.Subject ?? '').toLowerCase().includes(subjectHint))
    if (m.length) return m
    await sleep(1000)
  }
  return []
}

const admin = new Session(), anon = new Session()
const convenorEmail = `lc-convenor-${RUN}@example.com`, authorEmail = `lc-author-${RUN}@example.com`, reviewerEmail = `lc-reviewer-${RUN}@example.com`
const otherAuthorEmail = `lc-other-${RUN}@example.com`

section('1. Super Admin signs in and creates a conference')
check('Super Admin signs in', (await admin.post('/auth/admin-login', { email: 'e2e-admin@example.com', password: PASS })).status === 200)
check('an anonymous visitor cannot create a conference', (await anon.post('/admin/conferences', {})).status === 401)
const created = await admin.post('/admin/conferences', { name: `Lifecycle conference ${RUN}`, short_name: `LC ${RUN}`, code: `LC${RUN}`.slice(0, 20), slug, start_date: day(40), end_date: day(41), city: null, country: 'np', timezone: 'Asia/Kathmandu' })
check('the conference is created', created.status === 201, `HTTP ${created.status}`)
const conf = created.json?.id, C = `/conferences/${conf}`

section('2. A convenor is appointed by invitation and sets a password')
const inv = await admin.post(`/admin/conferences/${conf}/convenor-invite`, { email: convenorEmail, full_name: 'Lifecycle Convenor', phone: '9811122334' })
check('the convenor is invited and appointed', inv.status === 200 && inv.json?.invited === true && inv.json?.appointed === true, JSON.stringify(inv.json))
const invMail = await mailTo(convenorEmail)
check('the invitation email is captured by the test catcher', invMail.length === 1, `${invMail.length} caught`)
const invBody = invMail.length ? await (await fetch(`${MAIL}/api/v1/message/${invMail[0].ID}`)).json() : {}
const link = `${invBody.Text ?? ''} ${invBody.HTML ?? ''}`.match(/https?:\/\/[^\s"'<>()]+\/set-password\?[^\s"'<>()]+/)?.[0]?.replace(/&amp;/g, '&')
check('the link points to this environment', Boolean(link?.startsWith(BASE)), link ? new URL(link).origin : 'no link')
const token = link ? new URL(link).searchParams.get('token') : ''
const accepted = await anon.post('/auth/accept-invitation', { token, password: NEW, conference: slug })
check('the invited convenor sets a password', accepted.status === 200, `HTTP ${accepted.status}`)
check('the link cannot be used twice', (await new Session().post('/auth/accept-invitation', { token, password: NEW, conference: slug })).status >= 400)
const [convenor, cs] = await login(convenorEmail, NEW, 'convenor', slug)
check('the convenor signs in to the new conference', cs === 200, `HTTP ${cs}`)
check('the convenor cannot use platform administration', (await convenor.post('/admin/conferences', {})).status === 403)
check('the convenor cannot manage another conference', [403, 404].includes((await convenor.get('/conferences/' + (await anon.get('/conferences/e2e-conf')).json?.conference?.id + '/submissions')).status))

section('3. Set-up: track, review settings, deadlines, publication')
const track = await convenor.post(`${C}/tracks`, { name: 'Lifecycle track' })
check('a track is created', track.status === 201, `HTTP ${track.status}`)
// The settings form saves the whole object: read it, change what the lifecycle needs, write it back.
const keys = ['review_mode', 'reviews_required', 'max_submissions_per_author', 'max_abstract_words', 'max_file_size_mb', 'allowed_file_types',
  'authors_see_review_comments', 'bidding_enabled', 'bidding_start_at', 'bidding_end_at', 'registration_requires_payment',
  'session_attendance_enabled', 'certificate_min_sessions', 'default_currency', 'review_reminders_enabled', 'review_reminder_days_before', 'review_overdue_reminder_enabled']
const current = (await convenor.get(`${C}/settings`)).json?.settings ?? {}
const wanted = Object.fromEntries(keys.map((k) => [k, current[k]]))
Object.assign(wanted, { reviews_required: 1, authors_see_review_comments: true, registration_requires_payment: true, default_currency: 'NPR', bidding_enabled: false })
const settings = await convenor.patch(`${C}/settings`, wanted)
check('review and registration settings are saved', settings.status === 200, `HTTP ${settings.status} ${settings.json?.error?.message ?? ''}`)
const dl = await convenor.put(`${C}/deadlines`, { deadlines: [
  { deadline_type: 'abstract_submission', opens_at: iso(-3600000), closes_at: iso(7 * 86400000) },
  { deadline_type: 'registration', opens_at: iso(-3600000), closes_at: iso(30 * 86400000) },
] })
check('submission and registration windows are open', dl.status === 200, `HTTP ${dl.status} ${dl.json?.error?.message ?? ''}`)
check('the Super Admin publishes the conference', (await admin.post(`/admin/conferences/${conf}/publish`)).status === 200)
check('the conference page is public', (await anon.get(`/conferences/${slug}`)).status === 200)

section('4. An author and a reviewer join; the convenor approves them')
for (const [email, role, phone] of [[authorEmail, 'author', '9877700001'], [reviewerEmail, 'reviewer', '9877700002'], [otherAuthorEmail, 'author', '9877700003']]) {
  const r = await anon.post('/auth/register', { full_name: `Lifecycle ${role} ${email.split('-')[1]}`, email, password: PASS, phone, requested_role: role, conference_id: conf })
  check(`${email.split('@')[0]} registers as ${role}`, r.status === 201, `HTTP ${r.status} ${r.json?.error?.message ?? ''}`)
}
const pending = (await convenor.get(`${C}/role-requests?status=pending`)).json?.requests ?? []
check('three role requests wait for the convenor', pending.length === 3, `${pending.length}`)
for (const q of pending) check(`request ${q.requested_role ?? ''} approved`, (await convenor.post(`/role-requests/${q.id}/approve`)).status === 200)
const [author, as] = await login(authorEmail, PASS, 'author', slug)
const [reviewer, rs] = await login(reviewerEmail, PASS, 'reviewer', slug)
const [other] = await login(otherAuthorEmail, PASS, 'author', slug)
check('author and reviewer sign in', as === 200 && rs === 200, `${as}/${rs}`)
check('an author cannot approve role requests', (await author.get(`${C}/role-requests?status=pending`)).status === 403)

section('5. Paper submission')
const draft = await author.post(`${C}/submissions`, { track_id: track.json?.id, title: `Lifecycle paper ${RUN}`, abstract: 'A synthetic paper for the lifecycle check.' })
check('the author creates a draft', draft.status === 201, `HTTP ${draft.status} ${draft.json?.error?.message ?? ''}`)
const sid = draft.json?.id
check('the author submits it', (await author.post(`/submissions/${sid}/submit`)).status === 200)
check('another author cannot read it', [403, 404].includes((await other.get(`/submissions/${sid}`)).status))
check('an unassigned reviewer cannot read it', [403, 404].includes((await reviewer.get(`${C}/submissions/${sid}`)).status))

section('6. Review round 1 -> revision required')
const candidates = (await convenor.get(`${C}/reviewers?submission_id=${sid}`)).json?.reviewers ?? []
const reviewerId = candidates.find((r) => r.email === reviewerEmail)?.user_id
check('the reviewer is offered as a candidate for this paper', Boolean(reviewerId), `${candidates.length} candidates`)
async function reviewRound(recommendation) {
  const a = await convenor.post(`${C}/submissions/${sid}/assignments`, { reviewer_id: reviewerId, due_at: iso(5 * 86400000) })
  check('the convenor assigns the reviewer', a.status === 201, `HTTP ${a.status} ${a.json?.error?.message ?? ''}`)
  const aid = a.json?.id
  check('the reviewer accepts', (await reviewer.post(`/reviewer/assignments/${aid}/accept`)).status === 200)
  check('the reviewer can now read the paper', (await reviewer.get(`/reviewer/assignments/${aid}`)).status === 200)
  const r = await reviewer.post(`/reviewer/assignments/${aid}/review/submit`, { originality: 4, quality: 4, relevance: 5, methodology: 3, overall_score: 4, confidence: 4, recommendation, comments_to_author: 'Synthetic review comments.', confidential_comments: 'Synthetic confidential note.' })
  check(`the review is submitted (${recommendation})`, r.status === 200, `HTTP ${r.status} ${r.json?.error?.message ?? ''}`)
  check('a reviewer cannot record a decision', (await reviewer.post(`${C}/submissions/${sid}/decisions`, { stage: 'abstract', decision: 'accepted' })).status === 403)
}
await reviewRound('minor_revision')
const d1 = await convenor.post(`${C}/submissions/${sid}/decisions`, { stage: 'abstract', decision: 'revision_required', comments_to_author: 'Please revise.' })
check('the convenor requires a revision', d1.status === 201, `HTTP ${d1.status} ${d1.json?.error?.message ?? ''}`)

section('7. Revision and review round 2 -> accepted')
check('the author revises the paper', (await author.patch(`/submissions/${sid}`, { title: `Lifecycle paper ${RUN} (revised)` })).status === 200)
check('the author resubmits', (await author.post(`/submissions/${sid}/submit`)).status === 200)
const afterRevision = (await convenor.get(`${C}/submissions/${sid}`)).json
const round = afterRevision?.submission?.current_round
check('the resubmission opens round 2', afterRevision?.submission?.status === 'submitted' && Number(round) === 2, `status ${afterRevision?.submission?.status}, round ${round}`)
await reviewRound('accept')
const d2 = await convenor.post(`${C}/submissions/${sid}/decisions`, { stage: 'abstract', decision: 'accepted', comments_to_author: 'Accepted.' })
check('the convenor accepts the revised paper', d2.status === 201, `HTTP ${d2.status} ${d2.json?.error?.message ?? ''}`)
check('the paper is accepted', (await convenor.get(`${C}/submissions/${sid}`)).json?.submission?.status === 'accepted')

section('8. Participant registration and payment')
const category = (await convenor.get(`${C}/registration-categories/public`)).json?.categories?.[0]?.id
check('a registration category exists', Boolean(category))
const fee = await convenor.post(`${C}/registration-categories/${category}/fees`, { fee_type: 'regular', amount: 25, currency: 'NPR', valid_from: '2020-01-01T00:00:00.000Z', valid_until: '2099-01-01T00:00:00.000Z', is_active: true })
check('the convenor sets a fee', fee.status === 201, `HTTP ${fee.status} ${fee.json?.error?.message ?? ''}`)
const reg = await author.post(`${C}/register`, { category_id: category })
check('the author registers to attend (payment due)', reg.status === 201 && reg.json?.status === 'pending' && Number(reg.json?.amount_due) === 25, `HTTP ${reg.status} ${JSON.stringify(reg.json)?.slice(0, 120)}`)
const rid = reg.json?.id
check('the same person cannot register twice', (await author.post(`${C}/register`, { category_id: category })).status === 409)
check('an author cannot record payments', (await author.post(`${C}/registrations/${rid}/payments`, { idempotency_key: crypto.randomUUID(), amount: 25, method: 'cash' })).status === 403)
const pay = await convenor.post(`${C}/registrations/${rid}/payments`, { idempotency_key: crypto.randomUUID(), amount: 25, method: 'cash' })
check('the convenor records the payment', pay.status === 201, `HTTP ${pay.status} ${pay.json?.error?.message ?? ''}`)
const pays = (await convenor.get(`${C}/registrations/${rid}/payments`)).json
check('the registration is paid in full', Number(pays?.amount_paid) === 25, JSON.stringify(pays)?.slice(0, 120))
const regs = (await convenor.get(`${C}/registrations/search?q=${encodeURIComponent('Lifecycle author')}`)).json?.registrations ?? []
check('the registration is confirmed after payment', regs.some((r) => r.id === rid && r.status === 'confirmed'), regs.map((r) => r.status).join(','))

section('9. Programme')
const room = await convenor.post(`${C}/rooms`, { name: 'Lifecycle hall', room_number: 'L1', building: 'Synthetic', floor: '1', capacity: 50, equipment: ['projector'], description: 'Synthetic room.' })
check('a room is created', room.status === 201, `HTTP ${room.status} ${room.json?.error?.message ?? ''}`)
const startsAt = new Date(`${day(40)}T04:00:00Z`).toISOString(), endsAt = new Date(`${day(40)}T05:00:00Z`).toISOString()
const session = await convenor.post(`${C}/sessions`, { title: 'Lifecycle session', session_type: 'paper', track_id: null, room_id: room.json?.id, slot_id: null, description: 'Synthetic session.', starts_at: startsAt, ends_at: endsAt, status: 'draft', delivery_mode: 'in_person' })
check('a session is scheduled', session.status === 201, `HTTP ${session.status} ${session.json?.error?.message ?? ''}`)
const pres = await convenor.post(`${C}/sessions/${session.json?.id}/presentations/papers`, { submission_id: sid })
check('the accepted paper is placed in the session', pres.status === 201, `HTTP ${pres.status} ${pres.json?.error?.message ?? ''}`)
check('an author cannot edit the programme', (await author.post(`${C}/rooms`, { name: 'x' })).status === 403)

section('10. Certificates, reports, notifications, audit')
const certs = await convenor.post(`${C}/certificates/generate`, { certificate_type: 'reviewer' })
check('reviewer certificates are generated', certs.status === 200 && Number(certs.json?.issued) >= 1, `HTTP ${certs.status} ${JSON.stringify(certs.json)?.slice(0, 100)}`)
check('an author cannot generate certificates', (await author.post(`${C}/certificates/generate`, { certificate_type: 'reviewer' })).status === 403)
for (const kind of ['submissions', 'reviews', 'registrations']) {
  const r = await convenor.get(`${C}/reports/${kind}/csv`)
  check(`the ${kind} report exports as CSV`, r.status === 200 && r.type.includes('csv') && (kind !== 'submissions' || r.text.includes(`Lifecycle paper ${RUN}`)), `HTTP ${r.status} ${r.type}`)
}
check('an author cannot export reports', (await author.get(`${C}/reports/registrations/csv`)).status === 403)
// Emails are checked where the application decides them: the queue. Delivery itself is covered by email-verify.mjs; the
// test copy's daily cap (EMAIL_DAILY_LIMIT) is usually used up by the load tests, so the worker holds the rest until
// the next UTC day by design.
const queued = (email) => spawnSync(DOCKER, ['exec', 'cms-scalable-mysql-1', 'sh', '-c',
  `MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysql -uroot -N -B conference_cms_scale -e "SELECT template_key FROM email_logs WHERE recipient_email='${email}' ORDER BY queued_at"`],
  { encoding: 'utf8' }).stdout.trim().split('\n').filter(Boolean)
const authorMail = queued(authorEmail)
for (const t of ['decision_revision_required', 'decision_accepted', 'payment_received', 'presentation_scheduled']) {
  check(`the author gets the ${t} email`, authorMail.includes(t), authorMail.join(','))
}
const reviewerMail = queued(reviewerEmail)
check('the reviewer gets an email for each assignment', reviewerMail.filter((t) => t === 'review_assigned').length === 2, reviewerMail.join(','))
const notifs = (await author.get('/me/notifications')).json
check('the author has in-app notifications', (notifs?.notifications ?? notifs ?? []).length >= 1)
const activity = (await convenor.get(`${C}/activity-log`)).json
const entries = activity?.entries ?? activity?.logs ?? activity?.items ?? []
check('the conference activity log records the workflow', entries.length >= 5, `${entries.length} entries`)
check('an author cannot read the activity log', (await author.get(`${C}/activity-log`)).status === 403)

section('11. Archive')
check('a convenor cannot archive a conference', (await convenor.post(`/admin/conferences/${conf}/archive`)).status === 403)
const arch = await admin.post(`/admin/conferences/${conf}/archive`)
check('the Super Admin archives the conference', arch.status === 200, `HTTP ${arch.status} ${arch.json?.error?.message ?? ''}`)
const listed = ((await anon.get('/conferences/public')).json?.conferences ?? []).some((c) => c.slug === slug)
check('the archived conference is no longer listed publicly', !listed)

console.log(`\n${passed} passed, ${failed} failed  (conference ${slug})`)
process.exit(failed ? 1 : 0)
