// Email system verification on the Docker TEST copy (synthetic data; every email is caught by the local catcher).
// Covers what the other checks do not: invitation and password-reset lifecycles through the API, the email page's
// endpoints (authorization, conference isolation, preview redaction), queue reliability (provider outage, permanent
// refusal, missing template, stuck rows, worker restart, database restart, retry of held email, double clicks) and
// every email template rendered through the real worker. It refuses to run against anything without the synthetic
// test conference, so it can never touch the live copy or send real email.
//   node scripts/email-verify.mjs            (about 5 minutes; stops and restarts the TEST worker)
import { readFileSync } from 'node:fs'
import { spawnSync } from 'node:child_process'
import path from 'node:path'

const ROOT = path.resolve(path.dirname(new URL(import.meta.url).pathname.replace(/^\/([A-Za-z]:)/, '$1')), '..')
const HOME = path.join(process.env.LOCALAPPDATA, 'ConferenceCMS', 'scalable')
const ENV_FILE = path.join(HOME, 'scalable.env')
const setting = (k, d) => readFileSync(ENV_FILE, 'utf8').match(new RegExp(`^${k}=(.*)$`, 'm'))?.[1].trim() || d
const BASE = `http://localhost:${setting('CMS_PORT', '8090')}`
const MAIL = `http://localhost:${setting('MAIL_PORT', '8026')}`
const DB = setting('DB_NAME', 'conference_cms_scale')
const PROJECT = 'cms-scalable'
const ADMIN = 'e2e-admin@example.com', ADMIN_PASSWORD = 'Str0ng!Pass1', CONVENOR = 'e2e-convenor@example.com'
const NEW_PASSWORD = 'Ev!Verify-2026x', RESET_PASSWORD = 'Ev!Reset-2026y'
const DOCKER = process.platform === 'win32' ? 'C:\\Program Files\\Docker\\Docker\\resources\\bin\\docker.exe' : 'docker'
const stamp = Date.now().toString(36)
let failed = 0, passed = 0
const check = (name, ok, info = '') => {
  if (ok) passed++
  else failed++
  console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${info === '' ? '' : `  (${info})`}`)
}
const section = (t) => console.log(`\n== ${t}`)
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

if (DB !== 'conference_cms_scale' || (await fetch(`${BASE}/api/conferences/e2e-conf`).catch(() => ({}))).status !== 200) {
  console.log(`Refusing: ${BASE} is not the test copy.`)
  process.exit(2)
}

// ---------- helpers ----------
function docker(args, input) {
  const r = spawnSync(DOCKER, args, { input, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 })
  if (r.status !== 0) throw new Error(`docker ${args.slice(0, 3).join(' ')}: ${(r.stderr || '').trim().split('\n').pop()}`)
  return r.stdout
}
// LAB_COMPOSE_EXTRA: an extra compose file for the test copy (e.g. a candidate image), as in scripts/test-lab/lab.sh.
const EXTRA = process.env.LAB_COMPOSE_EXTRA || ''
if (/live\.yaml$/i.test(EXTRA)) { console.log('Refusing: LAB_COMPOSE_EXTRA must not be the live copy\'s file.'); process.exit(2) }
const compose = (...args) => docker(['compose', '-p', PROJECT, '--env-file', ENV_FILE, '-f', path.join(ROOT, 'deploy', 'scalable', 'compose.yaml'), ...(EXTRA ? ['-f', EXTRA] : []), ...args])
/** Runs SQL as root in the TEST database; returns rows of tab-separated values. */
function sql(query) {
  const out = docker(['exec', '-i', `${PROJECT}-mysql-1`, 'sh', '-c', `MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysql -uroot -N -B ${DB}`], query)
  return out.split('\n').filter((l) => l !== '').map((l) => l.split('\t'))
}
const one = (query) => sql(query)[0]?.[0]
const q = (s) => `'${String(s).replace(/\\/g, '\\\\').replace(/'/g, "\\'")}'`

class Session {
  constructor() { this.cookies = new Map() }
  async req(method, url, body) {
    const headers = { origin: BASE, accept: 'application/json' }
    if (body !== undefined) headers['content-type'] = 'application/json'
    if (this.cookies.size) headers.cookie = [...this.cookies].map(([k, v]) => `${k}=${v}`).join('; ')
    const res = await fetch(`${BASE}/api${url}`, { method, headers, body: body === undefined ? undefined : JSON.stringify(body), redirect: 'manual' })
    for (const c of res.headers.getSetCookie?.() ?? []) {
      const [pair] = c.split(';'); const i = pair.indexOf('=')
      this.cookies.set(pair.slice(0, i), pair.slice(i + 1))
    }
    let json = null
    try { json = await res.json() } catch { /* not JSON */ }
    return { status: res.status, json }
  }
  get(u) { return this.req('GET', u) }
  post(u, b = {}) { return this.req('POST', u, b) }
  del(u) { return this.req('DELETE', u) }
}

async function mails(to) {
  const r = await (await fetch(`${MAIL}/api/v1/search?query=${encodeURIComponent(`to:"${to}"`)}&limit=50`)).json()
  return r.messages ?? []
}
/** Waits for `count` messages to `to`, then a little longer so a duplicate would show. */
async function waitMail(to, count = 1, seconds = 45) {
  let list = []
  for (let i = 0; i < seconds && list.length < count; i++) { list = await mails(to); if (list.length < count) await sleep(1000) }
  await sleep(1500)
  list = await mails(to)
  return Promise.all(list.map(async (m) => (await fetch(`${MAIL}/api/v1/message/${m.ID}`)).json()))
}
const linkIn = (msg, pathPart) => `${msg?.Text ?? ''} ${msg?.HTML ?? ''}`.match(new RegExp(`https?://[^\\s"'<>()]+${pathPart}[^\\s"'<>()]*`))?.[0]?.replace(/&amp;/g, '&')
async function waitRow(where, wanted, seconds = 60) {
  let row
  for (let i = 0; i < seconds; i++) {
    row = sql(`SELECT status, attempts, COALESCE(error_message,''), queued_at FROM email_logs WHERE ${where} ORDER BY id DESC LIMIT 1`)[0]
    if (row && wanted(row)) return row
    await sleep(1000)
  }
  return row
}
const nepalDate = (ms) => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kathmandu' }).format(new Date(ms))
function insertQueued(recipient, extra = {}) {
  const o = { template: 'account_created', status: 'queued', attempts: 0, queuedAt: 'NOW(3)', updatedAt: 'NOW(3)', conference: null, ...extra }
  sql(`INSERT INTO email_logs (conference_id, recipient_email, template_key, subject, template_data, status, attempts, queued_at, updated_at)
       VALUES (${o.conference ? q(o.conference) : 'NULL'}, ${q(recipient)}, ${q(o.template)}, ${q(`Email check ${o.template}`)},
       JSON_OBJECT('full_name', 'Email Check', 'platform_name', 'Conference CMS'), ${q(o.status)}, ${o.attempts}, ${o.queuedAt}, ${o.updatedAt})`)
  return one(`SELECT MAX(id) FROM email_logs WHERE recipient_email = ${q(recipient)}`)
}
const workerName = `${PROJECT}-worker-1`
const stopWorker = () => docker(['stop', '-t', '40', workerName])
const startWorker = () => docker(['start', workerName])

// ---------- sessions ----------
// Start from fresh sign-in counters on the TEST copy, like run-load-tests.ps1: every check here signs in from the same
// address, so a suite run just before (e.g. scalable-invite-check.mjs) would otherwise use up the shared allowance and
// later sign-ins would get 429. Only rate-limit keys (rl:*) are removed; the limit itself is unchanged.
docker(['exec', `${PROJECT}-redis-1`, 'sh', '-c', 'REDISCLI_AUTH=$REDIS_PASSWORD redis-cli --scan --pattern "rl:*" | xargs -r -n 100 env REDISCLI_AUTH=$REDIS_PASSWORD redis-cli DEL > /dev/null'])
const admin = new Session()
const adminLogin = await admin.post('/auth/admin-login', { email: ADMIN, password: ADMIN_PASSWORD })
if (adminLogin.status !== 200) { console.log(`Cannot sign in as ${ADMIN} (HTTP ${adminLogin.status}).`); process.exit(2) }
const e2eConf = one(`SELECT id FROM conferences WHERE slug = 'e2e-conf'`)
const convenor = new Session()
const convLogin = await convenor.post('/auth/login', { email: CONVENOR, password: ADMIN_PASSWORD, role: 'convenor', conference: 'e2e-conf' })
const author = new Session()
await author.post('/auth/login', { email: 'e2e-author@example.com', password: ADMIN_PASSWORD, role: 'author', conference: 'e2e-conf' })

try {
  // =====================================================================================
  section('Convenor invitation for a new account (admin), set password, forgot-password fallback, expiry')
  const confSlug = `ev-${stamp}`
  const created = await admin.post('/admin/conferences', {
    name: `Email Verify ${stamp}`, short_name: `EV${stamp}`.slice(0, 20), code: `EV${stamp}`.toUpperCase().slice(0, 20),
    slug: confSlug, start_date: nepalDate(Date.now() + 86_400_000), end_date: nepalDate(Date.now() + 2 * 86_400_000), country: 'NP',
  })
  check('Super Admin creates an isolated conference', created.status === 201, `HTTP ${created.status}`)
  const evConf = created.json?.id
  const evConvenor = `ev-convenor-${stamp}@example.com`
  const inv = await admin.post(`/admin/conferences/${evConf}/convenor-invite`, { full_name: 'Ev Convenor', email: evConvenor, phone: '9811111111' })
  check('convenor invitation is accepted by the API', inv.status === 200 && inv.json?.invited === true, `HTTP ${inv.status}`)
  const convMail = await waitMail(evConvenor)
  check('the worker delivers the convenor invitation exactly once', convMail.length === 1, `${convMail.length} caught`)
  const setLink = linkIn(convMail[0], '/set-password')
  check('the link points to this environment (APP_URL)', Boolean(setLink?.startsWith(`${BASE}/set-password?token=`)), setLink ? new URL(setLink).origin : 'no link')
  check('the link names the conference', setLink ? new URL(setLink).searchParams.get('conference') === confSlug : false)
  const row = sql(`SELECT status, attempts, JSON_UNQUOTE(JSON_EXTRACT(template_data, '$.invite_url')) FROM email_logs WHERE recipient_email = ${q(evConvenor)}`)[0]
  check('after sending, the stored link is redacted', row?.[0] === 'sent' && row?.[2] === '[redacted]', row?.join(' / '))
  const bad = await new Session().post('/auth/accept-invitation', { token: 'not-a-real-token', password: NEW_PASSWORD })
  check('an invalid invitation token is refused', bad.status === 400, `HTTP ${bad.status}`)

  // Forgot password works for an invited account that never set a password.
  const forgot = await new Session().post('/auth/forgot-password', { email: evConvenor, conference: confSlug })
  check('forgot password answers generically', forgot.status === 200, `HTTP ${forgot.status}`)
  const resetMail = (await waitMail(evConvenor, 2)).filter((m) => /reset/i.test(m.Subject))
  check('the password reset email is delivered once by the worker', resetMail.length === 1, `${resetMail.length} caught`)
  const resetLink = linkIn(resetMail[0], '/reset-password')
  check('the reset link points to this environment', Boolean(resetLink?.startsWith(`${BASE}/reset-password?token=`)))
  const resetToken = resetLink ? new URL(resetLink).searchParams.get('token') : ''
  const weak = await new Session().post('/auth/reset-password', { token: resetToken, password: 'short' })
  check('a weak new password is refused and the link stays usable', weak.status === 400, `HTTP ${weak.status}`)
  const reset = await new Session().post('/auth/reset-password', { token: resetToken, password: RESET_PASSWORD })
  check('the invited account sets its password through "forgot password"', reset.status === 200, `HTTP ${reset.status}`)
  const resetAgain = await new Session().post('/auth/reset-password', { token: resetToken, password: RESET_PASSWORD + 'z' })
  check('the reset link cannot be used twice', resetAgain.status === 400, `HTTP ${resetAgain.status}`)
  const evConvenorSession = new Session()
  const evLogin = await evConvenorSession.post('/auth/login', { email: evConvenor, password: RESET_PASSWORD, role: 'convenor', conference: confSlug })
  check('the invited convenor signs in with the new password', evLogin.status === 200, `HTTP ${evLogin.status}`)
  const wrongRole = await new Session().post('/auth/login', { email: evConvenor, password: RESET_PASSWORD, role: 'convenor', conference: 'e2e-conf' })
  check('...but is not a convenor of another conference', wrongRole.status >= 400, `HTTP ${wrongRole.status}`)
  const tokenLeak = sql(`SELECT COUNT(*) FROM email_logs WHERE recipient_email = ${q(evConvenor)} AND status = 'sent' AND JSON_SEARCH(template_data, 'one', '%token=%') IS NOT NULL`)[0][0]
  check('no sent email keeps a token in the log', tokenLeak === '0', tokenLeak)

  // An expired convenor invitation.
  const created2 = await admin.post('/admin/conferences', {
    name: `Email Verify B ${stamp}`, short_name: `EVB${stamp}`.slice(0, 20), code: `EVB${stamp}`.toUpperCase().slice(0, 20),
    slug: `evb-${stamp}`, start_date: nepalDate(Date.now() + 86_400_000), end_date: nepalDate(Date.now() + 2 * 86_400_000), country: 'NP',
  })
  const expiredInvitee = `ev-expired-${stamp}@example.com`
  await admin.post(`/admin/conferences/${created2.json?.id}/convenor-invite`, { full_name: 'Ev Expired', email: expiredInvitee, phone: '9811111111' })
  const expMail = await waitMail(expiredInvitee)
  const expToken = new URL(linkIn(expMail[0], '/set-password') ?? `${BASE}/x?token=`).searchParams.get('token')
  sql(`UPDATE auth_tokens SET expires_at = NOW(3) - INTERVAL 1 MINUTE WHERE purpose = 'invitation' AND used_at IS NULL
       AND user_id = (SELECT id FROM users WHERE email = ${q(expiredInvitee)})`)
  const expired = await new Session().post('/auth/accept-invitation', { token: expToken, password: NEW_PASSWORD })
  check('an expired invitation link is refused', expired.status === 400, `HTTP ${expired.status}`)

  // =====================================================================================
  section('Convenor invitation outcome, test-copy isolation, retry with a new link')
  check('the convenor-invite answer says the email was sent', inv.json?.email?.status === 'sent', JSON.stringify(inv.json?.email))
  const gmail = `ev-real-${stamp}@gmail.com`
  const blockedInv = await admin.post(`/admin/conferences/${created2.json?.id}/convenor-invite`, { full_name: 'Ev Real', email: gmail, phone: '9811111114' })
  check('test copy keeps its allow-list: a real address is blocked, and the answer says so', blockedInv.status === 200
    && blockedInv.json?.email?.status === 'failed' && /^Not delivered:/.test(blockedInv.json?.email?.error_message ?? ''), JSON.stringify(blockedInv.json?.email))
  check('...and nothing reached the catcher', (await mails(gmail)).length === 0)
  // A convenor invitation that failed for good has its link removed ([redacted]); Retry must issue a new one.
  const expRow = one(`SELECT id FROM email_logs WHERE recipient_email = ${q(expiredInvitee)} AND template_key = 'convenor_invitation' ORDER BY id DESC LIMIT 1`)
  sql(`UPDATE email_logs SET status = 'failed', attempts = 5, error_message = 'simulated final failure',
       template_data = JSON_SET(template_data, '$.invite_url', '[redacted]') WHERE id = ${expRow}`)
  const retryNew = await admin.post(`/admin/email-log/${expRow}/retry`)
  check('admin Retry of a redacted convenor invitation is accepted', retryNew.status === 200, `HTTP ${retryNew.status}`)
  const resent = (await waitMail(expiredInvitee, 2, 60)).map((m) => new URL(linkIn(m, '/set-password') ?? `${BASE}/x?token=`).searchParams.get('token'))
  const freshToken = resent.find((t) => t && t !== expToken)
  check('the retried invitation arrives with a new link (never "[redacted]")', resent.length === 2 && !!freshToken, `${resent.length} caught`)
  check('the old link stays refused', (await new Session().post('/auth/accept-invitation', { token: expToken, password: NEW_PASSWORD })).status === 400)
  const freshAccept = await new Session().post('/auth/accept-invitation', { token: freshToken, password: NEW_PASSWORD, conference: `evb-${stamp}` })
  check('the new link sets the password', freshAccept.status === 200, `HTTP ${freshAccept.status}`)
  check('the audit log records a new link, not the link itself', (one(`SELECT JSON_EXTRACT(new_values, '$.new_invitation_link') FROM audit_logs WHERE action = 'email.retry' AND entity_id = ${q(expRow)} ORDER BY occurred_at DESC LIMIT 1`) ?? '') === 'true'
    && !one(`SELECT COUNT(*) FROM audit_logs WHERE action = 'email.retry' AND entity_id = ${q(expRow)} AND new_values LIKE '%token=%'`)?.startsWith('1'))
  const again = await admin.post(`/admin/email-log/${expRow}/retry`)
  check('a second retry is refused (it is no longer failed)', again.status === 409, `HTTP ${again.status}`)

  // =====================================================================================
  section('Member invitations (manager, reviewer): accept, reuse, duplicate, resend, revoke, existing account')
  const mgr = `ev-manager-${stamp}@example.com`
  const mInv = await evConvenorSession.post(`/conferences/${evConf}/members/invite`, { full_name: 'Ev Manager', email: mgr, phone: '9811111112', role_code: 'manager' })
  check('the convenor invites a new conference manager', mInv.status === 201 && mInv.json?.new_account === true, `HTTP ${mInv.status}`)
  check('member invitations are sent at once (not left for the worker)', mInv.json?.email?.status === 'sent', JSON.stringify(mInv.json?.email))
  const dup = await evConvenorSession.post(`/conferences/${evConf}/members/invite`, { full_name: 'Ev Manager', email: mgr, phone: '9811111112', role_code: 'manager' })
  check('a duplicate pending invitation is refused', dup.status === 409, `HTTP ${dup.status}`)
  const badEmail = await evConvenorSession.post(`/conferences/${evConf}/members/invite`, { full_name: 'Ev Typo', email: 'ev-typo@@example', phone: '9811111112', role_code: 'manager' })
  check('a malformed email address is refused', badEmail.status === 400, `HTTP ${badEmail.status}`)
  let mMail = await waitMail(mgr)
  const firstToken = new URL(linkIn(mMail[0], '/invitations/accept') ?? `${BASE}/x?token=`).searchParams.get('token')
  check('the invitation link opens', (await new Session().get(`/invitations/${firstToken}`)).status === 200)
  const invId = (await evConvenorSession.get(`/conferences/${evConf}/members/invitations`)).json?.invitations?.find((i) => i.email === mgr)?.id
  const resend = await evConvenorSession.post(`/conferences/${evConf}/members/invitations/${invId}/resend`)
  check('resending sends a new email', resend.status === 200 && resend.json?.email?.status === 'sent', `HTTP ${resend.status}`)
  mMail = await waitMail(mgr, 2)
  check('two invitation emails now exist (original and resent)', mMail.length === 2, `${mMail.length}`)
  const tokens = mMail.map((m) => new URL(linkIn(m, '/invitations/accept') ?? `${BASE}/x?token=`).searchParams.get('token'))
  const newToken = tokens.find((t) => t !== firstToken)
  check('resending makes the old link invalid', (await new Session().get(`/invitations/${firstToken}`)).status >= 400)
  const mgrSession = new Session()
  const accepted = await mgrSession.post(`/invitations/${newToken}/accept`, { password: NEW_PASSWORD })
  check('the new manager accepts and is signed in', accepted.status === 200 && accepted.json?.signed_in === true, `HTTP ${accepted.status}`)
  check('the role is granted', (accepted.json?.roles ?? []).some((r) => (r.role_code ?? r) === 'manager' || JSON.stringify(r).includes('manager')))
  check('the accepted link cannot be used again', (await new Session().post(`/invitations/${newToken}/accept`, { password: NEW_PASSWORD })).status >= 400)
  const mgrLogin = await new Session().post('/auth/login', { email: mgr, password: NEW_PASSWORD, role: 'manager', conference: confSlug })
  check('the manager signs in later with that password', mgrLogin.status === 200, `HTTP ${mgrLogin.status}`)
  const mgrOther = await mgrSession.get(`/conferences/${e2eConf}/email-log`)
  check("the manager cannot read another conference's email log", mgrOther.status === 403 || mgrOther.status === 404, `HTTP ${mgrOther.status}`)

  // Existing account invited to a second role: the email goes out; accepting needs that person's own session.
  const rInv = await evConvenorSession.post(`/conferences/${evConf}/members/invite`, { full_name: 'Ev Manager', email: mgr, phone: '9811111112', role_code: 'reviewer' })
  check('an existing account is invited as reviewer', rInv.status === 201 && rInv.json?.new_account === false, `HTTP ${rInv.status}`)
  const rMail = (await waitMail(mgr, 3)).filter((m) => /review/i.test(m.Subject + m.Text))
  const rToken = new URL(linkIn(rMail[0], '/invitations/accept') ?? `${BASE}/x?token=`).searchParams.get('token')
  const rAccept = await mgrSession.post(`/invitations/${rToken}/accept`, {})
  check('the existing account accepts while signed in', rAccept.status === 200, `HTTP ${rAccept.status}`)

  // A member invitation whose link was removed cannot be retried as it is: "Resend invitation" is the way.
  const memberRow = one(`SELECT id FROM email_logs WHERE recipient_email = ${q(mgr)} AND template_key = 'member_invitation' ORDER BY id LIMIT 1`)
  sql(`UPDATE email_logs SET status = 'failed', attempts = 5, template_data = JSON_SET(template_data, '$.accept_url', '[redacted]') WHERE id = ${memberRow}`)
  const memberRetry = await evConvenorSession.post(`/conferences/${evConf}/email-log/${memberRow}/retry`)
  check('retry of a member invitation without its link is refused with the right advice', memberRetry.status === 409
    && /Resend invitation/.test(memberRetry.json?.error?.message ?? ''), `HTTP ${memberRetry.status}`)

  // Revoked invitation.
  const rev = `ev-revoked-${stamp}@example.com`
  await evConvenorSession.post(`/conferences/${evConf}/members/invite`, { full_name: 'Ev Revoked', email: rev, phone: '9811111113', role_code: 'reviewer' })
  const revMail = await waitMail(rev)
  const revToken = new URL(linkIn(revMail[0], '/invitations/accept') ?? `${BASE}/x?token=`).searchParams.get('token')
  const revId = (await evConvenorSession.get(`/conferences/${evConf}/members/invitations`)).json?.invitations?.find((i) => i.email === rev)?.id
  const cancel = await evConvenorSession.del(`/conferences/${evConf}/members/invitations/${revId}`)
  check('the convenor revokes an invitation', cancel.status === 200 || cancel.status === 204, `HTTP ${cancel.status}`)
  check('a revoked invitation link is refused', (await new Session().post(`/invitations/${revToken}/accept`, { password: NEW_PASSWORD })).status >= 400)

  // =====================================================================================
  section('Email page: authorization, conference isolation, preview, search')
  check('anonymous: admin summary refused', (await new Session().get('/admin/email-log/summary')).status === 401)
  check('convenor: admin summary refused', (await convenor.get('/admin/email-log/summary')).status === 403, `convenor sign-in HTTP ${convLogin.status}`)
  const sum = await admin.get('/admin/email-log/summary')
  check('admin summary shows worker, provider and daily limit', sum.status === 200 && !!sum.json?.worker && !!sum.json?.quota && !!sum.json?.provider,
    `worker ${sum.json?.worker?.state}, ${sum.json?.quota?.remaining}/${sum.json?.quota?.limit} left`)
  check('the worker reports itself running', sum.json?.worker?.state === 'running', sum.json?.worker?.state)
  const cs = await evConvenorSession.get(`/conferences/${evConf}/email-log/summary`)
  check('convenor summary: counts only, no worker or provider details', cs.status === 200 && !!cs.json?.counts && cs.json?.worker === undefined && cs.json?.quota === undefined)
  check("convenor: another conference's summary refused", (await evConvenorSession.get(`/conferences/${e2eConf}/email-log/summary`)).status === 403)
  check('author: conference email summary refused', (await author.get(`/conferences/${e2eConf}/email-log/summary`)).status === 403)
  const otherRow = one(`SELECT id FROM email_logs WHERE conference_id = ${q(e2eConf)} ORDER BY id DESC LIMIT 1`) ?? '1'
  check("convenor: another conference's email cannot be previewed via their own conference", (await evConvenorSession.get(`/conferences/${evConf}/email-log/${otherRow}/preview`)).status === 404)
  check('convenor: preview through another conference is refused', (await evConvenorSession.get(`/conferences/${e2eConf}/email-log/${otherRow}/preview`)).status === 403)
  const pendingInvite = one(`SELECT id FROM email_logs WHERE recipient_email = ${q(mgr)} AND template_key = 'member_invitation' ORDER BY id DESC LIMIT 1`)
  sql(`UPDATE email_logs SET template_data = JSON_SET(template_data, '$.accept_url', 'http://localhost/invitations/accept?token=SECRETTOKEN') WHERE id = ${pendingInvite}`)
  const pv = await evConvenorSession.get(`/conferences/${evConf}/email-log/${pendingInvite}/preview`)
  check('preview renders the email', pv.status === 200 && (pv.json?.html ?? '').includes('<html'), `HTTP ${pv.status}`)
  check('preview hides sign-in links and tokens', !JSON.stringify(pv.json ?? {}).includes('SECRETTOKEN') && JSON.stringify(pv.json ?? {}).includes('link hidden'))
  const search = await admin.get(`/admin/email-log?q=${encodeURIComponent(`ev-manager-${stamp}`)}`)
  check('search by recipient finds exactly that person', search.status === 200 && search.json?.entries?.length > 0 && search.json.entries.every((e) => e.recipient_email === mgr) && search.json.total === search.json.entries.length,
    `${search.json?.entries?.length} of total ${search.json?.total}`)
  check('search with SQL wildcards is literal', (await admin.get(`/admin/email-log?q=${encodeURIComponent('%_%')}`)).json?.total === 0)
  check('an unknown status filter is refused', (await admin.get('/admin/email-log?status=nonsense')).status === 400)

  // =====================================================================================
  section('Queue reliability')
  // Permanent refusal and missing template: final at once, never caught.
  const blocked = `ev-blocked-${stamp}@not-allowed.org`
  insertQueued(blocked)
  let r = await waitRow(`recipient_email = ${q(blocked)}`, (x) => x[0] === 'failed')
  check('a recipient outside EMAIL_ALLOWED_RECIPIENTS fails for good, at once', r?.[0] === 'failed' && r?.[1] === '5' && r?.[2].includes('EMAIL_ALLOWED_RECIPIENTS'), r?.slice(0, 3).join(' / '))
  check('...and nothing was sent', (await mails(blocked)).length === 0)
  const noTpl = `ev-notemplate-${stamp}@example.com`
  insertQueued(noTpl, { template: 'no_such_template' })
  r = await waitRow(`recipient_email = ${q(noTpl)}`, (x) => x[0] === 'failed')
  check('a missing template fails for good', r?.[0] === 'failed' && r?.[1] === '5', r?.slice(0, 3).join(' / '))

  // Provider outage: the worker cannot reach the mail server. Nothing may use up attempts or be lost.
  stopWorker()
  check('test worker stopped for the outage test', docker(['inspect', '-f', '{{.State.Running}}', workerName]).trim() === 'false')
  const hb = JSON.parse(one(`SELECT setting_value FROM platform_settings WHERE setting_key = 'email_worker_status'`) ?? '{}')
  check('a cleanly stopped worker says so in its heartbeat', hb.state === 'stopped', hb.state)
  const outage = [1, 2, 3].map((n) => `ev-outage-${n}-${stamp}@example.com`)
  outage.forEach((a) => insertQueued(a))
  compose('run', '--rm', '--no-deps', '-e', 'SMTP_PORT=1', 'worker', 'php', 'artisan', 'emails:work', '--once')
  const after = sql(`SELECT status, attempts, COALESCE(error_message,'') FROM email_logs WHERE recipient_email IN (${outage.map(q).join(',')}) ORDER BY id`)
  check('outage: every message is still queued', after.length === 3 && after.every((x) => x[0] === 'queued'), after.map((x) => x[0]).join(','))
  check('outage: no attempt was used up', after.every((x) => x[1] === '0'))
  check('outage: the first message records why it waits; the others were not tried', after[0]?.[2].startsWith('Waiting for the email provider:') && after[1]?.[2] === '' && after[2]?.[2] === '', after[0]?.[2].slice(0, 70))
  // A long-running worker during the outage pauses and reports it.
  const probe = `cms-email-verify-probe-${stamp}`
  compose('run', '-d', '--name', probe, '--no-deps', '-e', 'SMTP_PORT=1', 'worker', 'php', 'artisan', 'emails:work')
  let paused = {}
  for (let i = 0; i < 30 && paused.state !== 'paused'; i++) {
    await sleep(1000)
    paused = JSON.parse(one(`SELECT setting_value FROM platform_settings WHERE setting_key = 'email_worker_status'`) ?? '{}')
  }
  check('the worker pauses instead of trying every message', paused.state === 'paused' && !!paused.paused_until, `${paused.state}, until ${paused.paused_until}`)
  const sumPaused = await admin.get('/admin/email-log/summary')
  check('the email page shows the provider refusing, with the reason', sumPaused.json?.provider?.state === 'refusing' && /could not be reached/.test(sumPaused.json?.provider?.error ?? ''), sumPaused.json?.worker?.state)
  check('the email page counts the waiting message', (sumPaused.json?.counts?.waiting ?? 0) >= 1, String(sumPaused.json?.counts?.waiting))
  docker(['stop', '-t', '40', probe]); docker(['rm', probe])
  // Stuck "sending" row from a crashed worker: recovered when the worker starts.
  const stuck = `ev-stuck-${stamp}@example.com`
  insertQueued(stuck, { status: 'sending', updatedAt: 'NOW(3) - INTERVAL 20 MINUTE' })
  startWorker()
  for (const a of outage) {
    const m = await waitMail(a, 1, 60)
    check(`outage over: ${a.split('@')[0]} delivered exactly once`, m.length === 1, `${m.length}`)
  }
  const cleared = sql(`SELECT status, COALESCE(error_message,'') FROM email_logs WHERE recipient_email IN (${outage.map(q).join(',')})`)
  check('outage over: the waiting reason is cleared', cleared.every((x) => x[0] === 'sent' && x[1] === ''))
  check('a message stuck in "sending" by a crashed worker is recovered at restart and sent once', (await waitMail(stuck, 1, 60)).length === 1)

  // Database restart: the worker reconnects by itself.
  docker(['restart', `${PROJECT}-mysql-1`])
  for (let i = 0; i < 60; i++) {
    try { sql('SELECT 1'); break } catch { await sleep(2000) }
  }
  await sleep(3000)
  const afterDb = `ev-dbrestart-${stamp}@example.com`
  insertQueued(afterDb)
  check('after a database restart the worker sends new email by itself', (await waitMail(afterDb, 1, 90)).length === 1)

  // Retry of a failed email queued before the worker's start time (EMAIL_WORKER_NOT_BEFORE).
  const held = `ev-held-${stamp}@example.com`
  const heldId = insertQueued(held, { status: 'failed', attempts: 5, queuedAt: "'2019-06-01 00:00:00.000'" })
  const list = await admin.get(`/admin/email-log?q=${encodeURIComponent(held)}`)
  check('an email older than the start time is marked held', list.json?.entries?.[0]?.held === true)
  const [r1, r2] = await Promise.all([admin.post(`/admin/email-log/${heldId}/retry`), admin.post(`/admin/email-log/${heldId}/retry`)])
  check('two retry clicks at once: one succeeds, the other is refused', [r1.status, r2.status].sort().join(',') === '200,409', `${r1.status},${r2.status}`)
  check('the retried email is sent (not stuck behind the start time)', (await waitMail(held, 1, 60)).length === 1)
  const audit = one(`SELECT JSON_UNQUOTE(JSON_EXTRACT(new_values, '$.original_queued_at')) FROM audit_logs WHERE action = 'email.retry' AND entity_id = ${q(heldId)} ORDER BY occurred_at DESC LIMIT 1`)
  check('the audit log keeps the original queue time', (audit ?? '').startsWith('2019-06-01'), audit)

  // =====================================================================================
  section('Every email template through the real worker')
  const php = `<?php
require 'vendor/autoload.php'; $app = require 'bootstrap/app.php'; $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
use App\\Db\\Db; use App\\Email\\EmailQueue;
$base = getenv('APP_URL'); $stamp = '${stamp}'; $out = [];
$rows = Db::query("SELECT template_key, subject, body_html FROM email_templates WHERE conference_id IS NULL AND is_active = TRUE");
$rows[] = ['template_key' => 'email_verification', 'subject' => 'Confirm your email for {{platform_name}}', 'body_html' => App\\Modules\\Auth\\EmailVerification::DEFAULT_BODY];
foreach ($rows as $t) {
  preg_match_all('/\\{\\{(\\w+)\\}\\}/', $t['subject'] . ' ' . $t['body_html'], $m);
  $data = [];
  foreach (array_unique($m[1]) as $k) {
    $data[$k] = preg_match('/(^|_)(url|link)$/', $k) ? "$base/check/$k?token=abc&x=1" : (preg_match('/(_at|date)$/', $k) ? '2026-12-24T04:15:00.000Z' : "Tëst <b>&\\"'</b> नेपाल $k");
  }
  $to = "tpl-" . str_replace('_', '-', $t['template_key']) . "-$stamp@example.com";
  EmailQueue::queue(Db::pool(), ['userId' => null, 'recipientEmail' => $to, 'templateKey' => $t['template_key'],
    'subject' => EmailQueue::render($t['subject'], $data), 'templateData' => $data]);
  $out[] = $t['template_key'] . ' ' . $to . ' ' . count($data);
}
echo implode("\\n", $out);`
  const appContainer = docker(['ps', '--filter', `label=com.docker.compose.project=${PROJECT}`, '--filter', 'label=com.docker.compose.service=app', '--format', '{{.Names}}']).trim().split('\n')[0]
  const templates = docker(['exec', '-i', appContainer, 'php'], php).trim().split('\n').filter(Boolean).map((l) => l.split(' '))
  check('every active template was queued', templates.length >= 25, `${templates.length} templates`)
  const unused = ['attendance_confirmed', 'deadline_reminder', 'full_paper_reminder', 'registration_received', 'invitation']
  for (const [key, to, placeholders] of templates) {
    const m = await waitMail(to, 1, 60)
    const msg = m[0] ?? {}
    const html = msg.HTML ?? '', text = msg.Text ?? ''
    const problems = []
    if (m.length !== 1) problems.push(`${m.length} caught`)
    if (/\{\{\w+\}\}/.test(html + text + (msg.Subject ?? ''))) problems.push('unfilled placeholder')
    if (/<b>&"'<\/b>|<script/i.test(html)) problems.push('value not escaped in HTML')
    if (placeholders !== '0' && !/&lt;b&gt;|check\//.test(html)) problems.push('values missing in HTML')
    if (text.trim() === '') problems.push('no plain-text part')
    // The injected test value itself contains "<b>"; the plain text must show it literally, and nothing else.
    if (/<[a-z][^>]*>/i.test(text.split(`<b>&"'</b>`).join(''))) problems.push('tags in plain text')
    if (placeholders !== '0' && !text.includes(`<b>&"'</b>`) && !text.includes('/check/')) problems.push('value not shown literally in plain text')
    if (placeholders !== '0' && !text.includes('नेपाल') && !text.includes('/check/')) problems.push('Unicode lost in plain text')
    if (/<img[^>]+src=["']https?:/i.test(html) || /<script|<iframe/i.test(html)) problems.push('external image or script')
    const links = [...html.matchAll(/href="([^"]+)"/g)].map((x) => x[1].replace(/&amp;/g, '&')).filter((h) => !h.startsWith('mailto:'))
    if (links.some((h) => !h.startsWith(BASE))) problems.push(`link outside APP_URL: ${links.find((h) => !h.startsWith(BASE))}`)
    if (!/name="viewport"/.test(html)) problems.push('no viewport')
    check(`template ${key}${unused.includes(key) ? ' (exists, not sent by any workflow)' : ''}`, problems.length === 0, problems.join('; ') || `${links.length} link(s)`)
  }
} catch (e) {
  check('verification completed', false, String(e.stack ?? e.message).split('\n').slice(0, 3).join(' | '))
} finally {
  try { if (docker(['inspect', '-f', '{{.State.Running}}', workerName]).trim() !== 'true') startWorker() } catch { /* reported above */ }
}
console.log(`\n${passed} passed, ${failed} failed`)
console.log(failed ? `${failed} check(s) failed` : 'All checks passed')
process.exit(failed ? 1 : 0)
