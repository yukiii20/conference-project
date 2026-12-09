// Runtime security probe of the Docker TEST copy (synthetic data). Safe, read-mostly requests that check access control,
// conference isolation, CSRF, injection, mass assignment, sessions, rate limits, headers and path traversal.
// It refuses to run against anything without the synthetic test conference, so it can never touch the live copy.
//   node scripts/security-probe.mjs
import { readFileSync } from 'node:fs'
import path from 'node:path'

const HOME = path.join(process.env.LOCALAPPDATA, 'ConferenceCMS', 'scalable')
const setting = (k, d) => readFileSync(path.join(HOME, 'scalable.env'), 'utf8').match(new RegExp(`^${k}=(.*)$`, 'm'))?.[1].trim() || d
const BASE = `http://localhost:${setting('CMS_PORT', '8090')}`
const PW = 'Str0ng!Pass1'
let failed = 0, passed = 0
const check = (name, ok, info = '') => { ok ? passed++ : failed++; console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${info === '' ? '' : `  (${info})`}`) }

if (setting('DB_NAME', '') !== 'conference_cms_scale' || (await fetch(`${BASE}/api/conferences/e2e-conf`).catch(() => ({}))).status !== 200) {
  console.log(`Refusing: ${BASE} is not the test copy.`); process.exit(2)
}

class S {
  constructor() { this.c = new Map() }
  async req(method, url, body, headers = {}) {
    const h = { origin: BASE, accept: 'application/json', ...headers }
    if (body !== undefined) h['content-type'] = 'application/json'
    if (this.c.size) h.cookie = [...this.c].map(([k, v]) => `${k}=${v}`).join('; ')
    const r = await fetch(`${BASE}${url}`, { method, headers: h, body: body === undefined ? undefined : JSON.stringify(body), redirect: 'manual' })
    this.setCookies = r.headers.getSetCookie?.() ?? []
    for (const c of this.setCookies) { const [p] = c.split(';'); const i = p.indexOf('='); this.c.set(p.slice(0, i), p.slice(i + 1)) }
    let json = null; const text = await r.text(); try { json = JSON.parse(text) } catch { /* not JSON */ }
    return { status: r.status, json, text, headers: r.headers }
  }
}
const login = async (email, role) => {
  const s = new S()
  const r = role === 'admin' ? await s.req('POST', '/api/auth/admin-login', { email, password: PW })
    : await s.req('POST', '/api/auth/login', { email, password: PW, role, conference: 'e2e-conf' })
  return [s, r]
}

const [admin] = await login('e2e-admin@example.com', 'admin')
const [convenor, convLogin] = await login('e2e-convenor@example.com', 'convenor')
const [author] = await login('e2e-author@example.com', 'author')
const [reviewer] = await login('e2e-reviewer@example.com', 'reviewer')
const anon = new S()
const e2eId = (await admin.req('GET', '/api/conferences/e2e-conf')).json?.conference?.id ?? (await anon.req('GET', '/api/conferences/e2e-conf')).json?.id
const others = ((await admin.req('GET', '/api/admin/conferences')).json?.conferences ?? []).map((c) => c.id).filter((id) => id && id !== e2eId)
const other = others[0]

// Session cookie
const cookieLine = convenor.setCookies.find((c) => /httponly/i.test(c)) ?? convenor.setCookies[0] ?? ''
check('session cookie is HttpOnly and SameSite=Lax', /httponly/i.test(cookieLine) && /samesite=lax/i.test(cookieLine), `login HTTP ${convLogin.status}`)
check('session id is not readable from the response body', !JSON.stringify(convLogin.json ?? {}).match(/session(_id|Token)/i))
const forged = new S(); forged.c = new Map([...convenor.c].map(([k, v]) => [k, v.slice(0, -4) + 'AAAA']))
check('a tampered session cookie is refused', (await forged.req('GET', '/api/auth/me')).status === 401)

// Broken access control (vertical)
for (const [who, s] of [['anonymous', anon], ['author', author], ['reviewer', reviewer], ['convenor', convenor]]) {
  const r = await s.req('GET', '/api/admin/conferences')
  check(`${who}: platform admin API refused`, r.status === 401 || r.status === 403, `HTTP ${r.status}`)
}
check('author: conference member list refused', [401, 403].includes((await author.req('GET', `/api/conferences/${e2eId}/members`)).status))
check('reviewer: email log refused', [401, 403].includes((await reviewer.req('GET', `/api/conferences/${e2eId}/email-log`)).status))
check('author: bulk email refused', [401, 403].includes((await author.req('POST', `/api/conferences/${e2eId}/bulk-email`, { subject: 'x', body_html: 'x', audience: 'all' })).status))

// Cross-conference (horizontal)
if (other) {
  for (const p of ['members', 'email-log', 'registrations', 'submissions', 'audit-log']) {
    const r = await convenor.req('GET', `/api/conferences/${other}/${p}`)
    check(`convenor of e2e-conf: another conference's ${p} refused`, [401, 403, 404].includes(r.status), `HTTP ${r.status}`)
  }
} else check('a second conference exists for isolation checks', false)

// CSRF
const csrf = await convenor.req('PATCH', '/api/auth/profile', { full_name: 'CSRF Probe' }, { origin: 'https://evil.example' })
check('state change from another origin is refused (CSRF)', csrf.status === 403, `HTTP ${csrf.status}`)
// A browser that leaves out Origin still marks a cross-site request with Sec-Fetch-Site (Kernel origin check).
const cookieHeader = [...convenor.c].map(([k, v]) => `${k}=${v}`).join('; ')
const noOrigin = await fetch(`${BASE}/api/auth/profile`, { method: 'PATCH', headers: { 'content-type': 'application/json', 'sec-fetch-site': 'cross-site', cookie: cookieHeader }, body: '{"full_name":"No Origin"}' })
check('cross-site state change without Origin is refused (Fetch Metadata)', noOrigin.status === 403, `HTTP ${noOrigin.status}`)

// Mass assignment
// A fixed, valid name: echoing the current one failed validation whenever the browser-test seed was loaded, because
// its "E2E Convenor" contains a digit, which the name rule refuses (400 before mass assignment could be tested).
const ma = await convenor.req('PATCH', '/api/auth/profile', { full_name: 'Probe Convenor', email: 'hijack@example.com', status: 'suspended', is_super_admin: true, role: 'super_admin', password_hash: 'x' })
const after = (await convenor.req('GET', '/api/auth/me')).json
check('profile update ignores email, status, role and password fields', ma.status === 200 && after?.user?.email === 'e2e-convenor@example.com' && !JSON.stringify(after?.roles ?? []).includes('super_admin'), `HTTP ${ma.status}`)

// Injection
const inj = ["' OR '1'='1", '1; DROP TABLE users; --', '" UNION SELECT password_hash FROM users --', '%27%20OR%201%3D1']
let sqlOk = true
for (const v of inj) {
  for (const u of [`/api/admin/email-log?q=${encodeURIComponent(v)}`, `/api/admin/conferences?search=${encodeURIComponent(v)}`, `/api/conferences?search=${encodeURIComponent(v)}`]) {
    const r = await admin.req('GET', u)
    if (r.status >= 500 || /password_hash|SQLSTATE|syntax/i.test(r.text)) { sqlOk = false; console.log(`   ${u} -> ${r.status}`) }
  }
}
check('SQL injection payloads in search parameters: no errors, no leaks', sqlOk)
const idInj = await convenor.req('GET', `/api/conferences/${encodeURIComponent("x' OR '1'='1")}/members`)
check('SQL injection in a path id is handled', idInj.status < 500, `HTTP ${idInj.status}`)

// XSS: API answers are JSON with a strict CSP; the HTML shell sets security headers
const api = await anon.req('GET', '/api/conferences/e2e-conf')
check('API answers carry a strict CSP and nosniff', /default-src 'none'/.test(api.headers.get('content-security-policy') ?? '') && api.headers.get('x-content-type-options') === 'nosniff')
const page = await fetch(`${BASE}/`)
check('pages set X-Frame-Options, nosniff and frame-ancestors', page.headers.get('x-frame-options') === 'SAMEORIGIN' && page.headers.get('x-content-type-options') === 'nosniff' && /frame-ancestors/.test(page.headers.get('content-security-policy') ?? ''))

// Path traversal and private files
// Unknown page addresses answer with the app's own index.html (200); that is not a leak.
const spa = (t) => /^<!doctype html>/i.test(t.trimStart())
for (const u of ['/files/public/../../.env', '/files/public/..%2f..%2f.env', '/files/private/x.pdf', '/api/files/..%2f..%2fetc/passwd']) {
  const r = await fetch(`${BASE}${u}`); const t = await r.text()
  check(`path traversal / private file refused: ${u}`, (r.status >= 400 || spa(t)) && !/APP_KEY|DB_PASSWORD|root:x:/.test(t), `HTTP ${r.status}${spa(t) ? ', app page' : ''}`)
}
for (const u of ['/.env', '/backend-php/.env', '/storage/logs/laravel.log', '/vendor/composer/installed.json', '/.git/config']) {
  const r = await fetch(`${BASE}${u}`); const t = await r.text()
  check(`internal file not served: ${u}`, !/APP_KEY=|DB_PASSWORD|"packages"|\[core\]/.test(t), `HTTP ${r.status}${spa(t) ? ', app page' : ''}`)
}

// Information exposure
const err = await anon.req('POST', '/api/auth/login', '{bad json')
check('errors do not reveal stack traces or SQL', !/Stack trace|SQLSTATE|\.php on line|vendor\//.test(err.text), `HTTP ${err.status}`)
const health = await anon.req('GET', '/api/health')
check('public health check reveals no versions or secrets', !/password|secret|key|version|php/i.test(health.text))

// Password reset / invitation tokens
const fp = []
for (let i = 0; i < 6; i++) fp.push((await anon.req('POST', '/api/auth/forgot-password', { email: 'e2e-author@example.com' })).status)
check('forgot password is rate limited per address (5 per 15 min)', fp.slice(0, 5).every((x) => x === 200) && fp[5] === 429, fp.join(','))
const unknown = await new S().req('POST', '/api/auth/forgot-password', { email: `nobody-${Date.now()}@example.com` })
check('forgot password does not reveal whether an account exists', [200, 429].includes(unknown.status))
check('a guessed reset token is refused', (await anon.req('POST', '/api/auth/reset-password', { token: 'a'.repeat(64), password: 'N3w!Password-xyz' })).status === 400)
check('a guessed invitation token is refused', (await anon.req('GET', `/api/invitations/${'b'.repeat(64)}`)).status >= 400)

// Brute force
const bf = []
for (let i = 0; i < 25; i++) bf.push((await new S().req('POST', '/api/auth/admin-login', { email: 'nobody-bf@example.com', password: 'wrong' })).status)
check('repeated failed sign-ins are rate limited', bf.includes(429), `first 429 at attempt ${bf.indexOf(429) + 1}`)

console.log(`\n${passed} passed, ${failed} failed`)
process.exit(failed ? 1 : 0)
