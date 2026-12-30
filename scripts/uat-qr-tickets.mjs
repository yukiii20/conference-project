// User acceptance testing: synthetic QR tickets for the real-camera check (UAT_QR_CAMERA_CHECKLIST.md). TEST copy only
// (http://localhost:8090, conference_cms_scale; every email is caught at http://localhost:8026). Run after
// scripts/uat-setup.mjs. It refuses to run against anything else, so it never touches the live copy or real people.
//
//   node scripts/uat-qr-tickets.mjs
//
// Creates 32 synthetic attendees of "UAT Conference 2027" (uat-qr01..32@example.com, password UatTest!2027) through the
// normal sign-up, role approval and payment screens' API, plus a second synthetic conference "UAT Other Conference"
// (uat-other-2027) with 2 attendees for wrong-conference tests. Ticket states, as the checklist expects them:
//   01-24 valid (confirmed, paid in full)       25-26 unpaid (registration pending)   27 cancelled by the convenor
//   28 revoked                                   29-30 reissued (old and new ticket saved)  31 long name (98 characters)  32 name to be corrected to Unicode on its certificate (account names are ASCII only)
// Writes every ticket's QR image and a printable sheet to %LOCALAPPDATA%\ConferenceCMS\scalable\uat-qr\index.html
// (synthetic data; outside the repository). Run it again at any time: existing accounts are reused, nothing duplicated.
// Reset: restore the UAT baseline backup (UAT_GUIDE.md section 7), then run uat-setup.mjs and this script again.
import { spawnSync } from 'node:child_process'
import { mkdirSync, readFileSync, writeFileSync, existsSync } from 'node:fs'
import path from 'node:path'

const HOME = path.join(process.env.LOCALAPPDATA, 'ConferenceCMS', 'scalable')
const setting = (k, d) => readFileSync(path.join(HOME, 'scalable.env'), 'utf8').match(new RegExp(`^${k}=(.*)$`, 'm'))?.[1].trim() || d
const BASE = `http://localhost:${setting('CMS_PORT', '8090')}`
if (setting('DB_NAME', '') !== 'conference_cms_scale' || (await fetch(`${BASE}/api/conferences/e2e-conf`).catch(() => ({}))).status !== 200) {
  console.log(`Refusing: ${BASE} is not the test copy.`); process.exit(2)
}
const DOCKER = process.platform === 'win32' ? 'C:\\Program Files\\Docker\\Docker\\resources\\bin\\docker.exe' : 'docker'
const flushRateLimits = () => spawnSync(DOCKER, ['exec', 'cms-scalable-redis-1', 'sh', '-c', 'REDISCLI_AUTH=$REDIS_PASSWORD redis-cli --scan --pattern "rl:*" | xargs -r -n 100 env REDISCLI_AUTH=$REDIS_PASSWORD redis-cli DEL > /dev/null'])
const PASSWORD = 'UatTest!2027', SLUG = 'uat-2027', OTHER = 'uat-other-2027'
const OUT = path.join(HOME, 'uat-qr')
let failed = 0
const step = (name, ok, info = '') => { if (!ok) failed++; console.log(`${ok ? 'OK  ' : 'FAIL'}  ${name}${info === '' ? '' : `  (${info})`}`); return ok }

class Session {
  cookie = ''
  async raw(method, p, body) {
    const r = await fetch(BASE + '/api' + p, {
      method, redirect: 'manual',
      headers: { origin: BASE, accept: 'application/json', ...(this.cookie ? { cookie: this.cookie } : {}), ...(body !== undefined ? { 'content-type': 'application/json' } : {}) },
      body: body === undefined ? undefined : JSON.stringify(body),
    })
    for (const c of r.headers.getSetCookie?.() ?? []) { const kv = c.split(';')[0]; this.cookie = [...this.cookie.split('; ').filter((x) => x && !x.startsWith(kv.split('=')[0] + '=')), kv].join('; ') }
    return r
  }
  async req(method, p, body) { const r = await this.raw(method, p, body); const text = await r.text(); let json = null; try { json = JSON.parse(text) } catch { } return { status: r.status, json } }
  get = (p) => this.req('GET', p); post = (p, b) => this.req('POST', p, b ?? {}); put = (p, b) => this.req('PUT', p, b); patch = (p, b) => this.req('PATCH', p, b)
  async png(p) { const r = await this.raw('GET', p); return r.status === 200 ? Buffer.from(await r.arrayBuffer()) : null }
}
const err = (r) => `HTTP ${r.status} ${r.json?.error?.message ?? ''}`.trim()

// Names allow letters, spaces, '.', apostrophes and hyphens only, so the numbers are words.
const WORDS = ['One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen',
  'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen', 'Twenty']
const word = (n) => n <= 20 ? WORDS[n - 1] : `${n < 30 ? 'Twenty' : 'Thirty'}-${WORDS[(n % 10) - 1] ?? ''}`.replace(/-$/, '')
const NAMES = { 31: 'UAT QR Attendee Thirty-One Maximilian Alexander Bartholomew-Featherstonehaugh Wolfeschlegelstein', 32: 'Ananda Shri Nguyen Thi Hang' }
const attendees = Array.from({ length: 32 }, (_, i) => {
  const n = String(i + 1).padStart(2, '0')
  return { n: i + 1, email: `uat-qr${n}@example.com`, name: NAMES[i + 1] ?? `UAT QR Attendee ${word(i + 1)}`, phone: `98000002${n}` }
})
const others = [1, 2].map((i) => ({ n: i, email: `uat-other${i}@example.com`, name: `UAT Other Conference Attendee ${WORDS[i - 1]}`, phone: `980000030${i}` }))

flushRateLimits()
const anon = new Session()
const conf = (await anon.get(`/conferences/${SLUG}`)).json
const confId = conf?.conference?.id ?? conf?.id
step(`"${SLUG}" exists (run scripts/uat-setup.mjs first)`, Boolean(confId)) || process.exit(1)
const admin = new Session()
step('the test copy Super Admin signs in', (await admin.post('/auth/admin-login', { email: 'e2e-admin@example.com', password: 'Str0ng!Pass1' })).status === 200) || process.exit(1)
const convenor = new Session()
step('uat-convenor signs in', (await convenor.post('/auth/login', { email: 'uat-convenor@example.com', password: PASSWORD, role: 'convenor', conference: SLUG })).status === 200) || process.exit(1)

// A second synthetic conference for "wrong conference" scans, run by the same UAT convenor (invited by the Super Admin).
async function otherConference() {
  const found = (await anon.get(`/conferences/${OTHER}`)).json
  if (found?.conference?.id ?? found?.id) return found.conference?.id ?? found.id
  const day = (n) => new Date(Date.now() + n * 86400000).toISOString().slice(0, 10)
  const c = await admin.post('/admin/conferences', { name: 'UAT Other Conference 2027', short_name: 'UAT Other', code: 'UATOTHER', slug: OTHER,
    start_date: day(50), end_date: day(50), city: 'Pokhara', country: 'np', timezone: 'Asia/Kathmandu' })
  step('second synthetic conference created (wrong-conference tests)', c.status === 201, err(c)) || process.exit(1)
  const id = c.json.id
  const inv = await admin.post(`/admin/conferences/${id}/convenor-invite`, { email: 'uat-convenor@example.com', full_name: 'UAT Convenor', phone: '9800000102' })
  step('uat-convenor added as its convenor', inv.status === 200, err(inv))
  const s = new Session()
  await s.post('/auth/login', { email: 'uat-convenor@example.com', password: PASSWORD, role: 'convenor', conference: OTHER })
  const iso = (ms) => new Date(Date.now() + ms).toISOString()
  const dl = await s.put(`/conferences/${id}/deadlines`, { deadlines: [{ deadline_type: 'registration', opens_at: iso(-3600000), closes_at: iso(44 * 86400000) }] })
  step('its registration window is open', dl.status === 200, err(dl))
  const pub = await admin.post(`/admin/conferences/${id}/publish`)
  step('it is published', pub.status === 200, err(pub))
  return id
}

async function registerAndPay(person, conferenceId, slug, manager, pay) {
  const s = new Session()
  let login = await s.post('/auth/login', { email: person.email, password: PASSWORD, role: 'attendee', conference: slug })
  if (login.status !== 200) {
    const cats = (await anon.get(`/conferences/${conferenceId}/registration-categories/public`)).json?.categories ?? []
    const r = await anon.post('/auth/register', { full_name: person.name, email: person.email, password: PASSWORD, phone: person.phone, requested_role: 'attendee', conference_id: conferenceId, category_id: cats[0]?.id })
    if (r.status !== 201) { step(`${person.email} signs up`, false, err(r)); return null }
    const pending = (await manager.get(`/conferences/${conferenceId}/role-requests?status=pending`)).json?.requests ?? []
    for (const q of pending) await manager.post(`/role-requests/${q.id}/approve`)
    login = await s.post('/auth/login', { email: person.email, password: PASSWORD, role: 'attendee', conference: slug })
    if (login.status !== 200) { step(`${person.email} signs in after approval`, false, err(login)); return null }
  }
  let reg = (await s.get(`/conferences/${conferenceId}/my-registration`)).json?.registration
  if (!reg) {
    const cats = (await anon.get(`/conferences/${conferenceId}/registration-categories/public`)).json?.categories ?? []
    const r = await s.post(`/conferences/${conferenceId}/register`, { category_id: cats[0]?.id })
    if (r.status !== 201) { step(`${person.email} registers`, false, err(r)); return null }
    reg = (await s.get(`/conferences/${conferenceId}/my-registration`)).json?.registration
  }
  if (pay && reg.status === 'pending') {
    const due = Number(reg.amount_due) - Number(reg.amount_paid ?? 0)
    const p = due > 0
      ? await manager.post(`/conferences/${conferenceId}/registrations/${reg.id}/payments`, { idempotency_key: crypto.randomUUID(), amount: due, method: 'cash', reference: `UAT-QR-${person.n}` })
      : await manager.patch(`/conferences/${conferenceId}/registrations/${reg.id}/confirm`)
    if (![200, 201].includes(p.status)) { step(`${person.email} payment recorded`, false, err(p)); return null }
    reg = (await s.get(`/conferences/${conferenceId}/my-registration`)).json?.registration
  }
  return { s, reg }
}

mkdirSync(OUT, { recursive: true })
const sheet = []
const save = async (s, conferenceId, file, label, expect, who) => {
  const png = await s.png(`/conferences/${conferenceId}/my-registration/qr.png`)
  if (png) writeFileSync(path.join(OUT, file), png)
  else if (!existsSync(path.join(OUT, file))) { step(`${who}: ticket image ${file}`, false, 'no image'); return }
  sheet.push({ file, label, expect, who })
}

console.log(`\n== ${attendees.length} attendees of ${SLUG}`)
for (const a of attendees) {
  if (a.n % 3 === 1) flushRateLimits()
  const unpaid = a.n === 25 || a.n === 26
  if (a.n === 27 && existsSync(path.join(OUT, 'qr-27-cancelled.png'))) {
    // Already cancelled on an earlier run; registering again would create a new registration.
    sheet.push({ file: 'qr-27-cancelled.png', label: `27 ${a.name}`, expect: 'Refused: "This registration has been cancelled."; nothing recorded', who: a.email })
    continue
  }
  const got = await registerAndPay(a, confId, SLUG, convenor, !unpaid)
  if (!got) continue
  const { s, reg } = got
  const id = `${String(a.n).padStart(2, '0')}`
  const no = reg.registration_number
  if (unpaid) {
    // An unpaid registration has no ticket to show; the desk test uses its ticket code instead.
    step(`${a.email} ${no}: registration pending payment (no ticket yet)`, reg.status === 'pending', reg.status)
    sheet.push({ file: null, label: `${id} ${a.name} — ticket code ${no}`, expect: 'Code entry: "This registration is not confirmed yet."; nothing recorded', who: a.email })
    continue
  }
  if (a.n === 27) {
    await save(s, confId, `qr-${id}-cancelled.png`, `${id} ${a.name} (${no})`, 'Refused: "This registration has been cancelled."; nothing recorded', a.email)
    if (reg.status !== 'cancelled') {
      const c = await convenor.req('DELETE', `/conferences/${confId}/registrations/${reg.id}`)
      step(`${a.email} ${no}: cancelled by the convenor`, c.status === 200, err(c))
    }
    continue
  }
  if (a.n === 28) {
    await save(s, confId, `qr-${id}-revoked.png`, `${id} ${a.name} (${no})`, 'Refused: ticket revoked (with the reason); nobody checked in', a.email)
    const t = (await convenor.get(`/conferences/${confId}/registrations/${reg.id}/ticket`)).json
    if (!JSON.stringify(t ?? {}).includes('"revoked"')) {
      const r = await convenor.post(`/conferences/${confId}/registrations/${reg.id}/ticket/revoke`, { reason: 'UAT: lost ticket (synthetic)' })
      step(`${a.email} ${no}: ticket revoked`, r.status === 200, err(r))
    }
    continue
  }
  if (a.n === 29 || a.n === 30) {
    const oldFile = `qr-${id}-old-replaced.png`
    if (!existsSync(path.join(OUT, oldFile))) {
      await save(s, confId, oldFile, `${id} ${a.name} (${no}) — OLD ticket`, 'Refused: "replaced by a newer ticket"; nobody checked in', a.email)
      const r = await convenor.post(`/conferences/${confId}/registrations/${reg.id}/ticket/reissue`, { reason: 'UAT: ticket reissued (synthetic)' })
      step(`${a.email} ${no}: ticket reissued`, r.status === 200, err(r))
    } else sheet.push({ file: oldFile, label: `${id} ${a.name} (${no}) — OLD ticket`, expect: 'Refused: "replaced by a newer ticket"; nobody checked in', who: a.email })
    await save(s, confId, `qr-${id}-new.png`, `${id} ${a.name} (${no}) — NEW ticket`, 'Checked in; a second scan says "Already checked in today"', a.email)
    continue
  }
  step(`${a.email} ${no}: confirmed`, reg.status === 'confirmed', reg.status)
  await save(s, confId, `qr-${id}.png`, `${id} ${a.name} (${no})`, 'Checked in with name and category; a second scan says "Already checked in today"', a.email)
}

console.log(`\n== Wrong-conference tickets (${OTHER})`)
flushRateLimits()
const otherId = await otherConference()
const otherConvenor = new Session()
await otherConvenor.post('/auth/login', { email: 'uat-convenor@example.com', password: PASSWORD, role: 'convenor', conference: OTHER })
for (const o of others) {
  const got = await registerAndPay(o, otherId, OTHER, otherConvenor, true)
  if (!got) continue
  step(`${o.email} ${got.reg.registration_number}: confirmed in ${OTHER}`, got.reg.status === 'confirmed', got.reg.status)
  await save(got.s, otherId, `qr-other-${o.n}.png`, `Other conference ${o.n} ${o.name} (${got.reg.registration_number})`, 'Refused at the UAT 2027 desk: "not registered for this conference"; nothing recorded', o.email)
}

const esc = (t) => String(t).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c])
writeFileSync(path.join(OUT, 'index.html'), `<!doctype html><html lang="en"><meta charset="utf-8"><title>UAT QR tickets (synthetic)</title>
<style>body{font-family:system-ui,sans-serif;margin:16px}.g{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:14px}
.t{border:1px solid #999;padding:8px;break-inside:avoid}.t img{width:200px;height:200px;image-rendering:pixelated}.t p{margin:4px 0;font-size:13px}.e{color:#333}</style>
<h1>UAT QR tickets — synthetic test data only</h1><p>Test copy ${esc(BASE)}, ${new Date().toISOString().slice(0, 16)} UTC. Use with UAT_QR_CAMERA_CHECKLIST.md. Never for real people.</p>
<div class="g">${sheet.map((t) => `<div class="t">${t.file ? `<img src="${esc(t.file)}" alt="QR ticket ${esc(t.label)}">` : '<p><b>(no ticket image)</b></p>'}<p><b>${esc(t.label)}</b></p><p class="e">Expected: ${esc(t.expect)}</p></div>`).join('\n')}</div></html>\n`)
console.log(`\n${sheet.filter((t) => t.file).length} ticket images, ${sheet.length} entries: ${path.join(OUT, 'index.html')}`)
console.log(failed ? `${failed} problem(s): see above.` : 'Ready.')
process.exit(failed ? 1 : 0)
