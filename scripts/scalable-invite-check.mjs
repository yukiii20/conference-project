// End-to-end check of a convenor invitation on the Docker TEST copy (synthetic data, email caught locally):
// the Super Admin creates a conference and invites a convenor, the worker delivers the email to the catcher,
// the invitee opens the link, sets a password and lands in the convenor portal, then signs in again with it.
// It refuses to run against anything without the synthetic test conference, so it can never touch the live copy.
//   node scripts/scalable-invite-check.mjs
import { spawnSync } from 'node:child_process'
import { readFileSync } from 'node:fs'
import path from 'node:path'
import { chromium } from 'playwright'

const HOME = path.join(process.env.LOCALAPPDATA, 'ConferenceCMS', 'scalable')
const setting = (k, d) => readFileSync(path.join(HOME, 'scalable.env'), 'utf8').match(new RegExp(`^${k}=(.*)$`, 'm'))?.[1].trim() || d
const BASE = `http://localhost:${setting('CMS_PORT', '8090')}`, MAIL = `http://localhost:${setting('MAIL_PORT', '8026')}`
const ADMIN = 'e2e-admin@example.com', PASSWORD = 'Str0ng!Pass1', NEW_PASSWORD = 'Inv1ted!Convenor'
let failed = 0
const check = (name, ok, info = '') => { if (!ok) failed++; console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${info === '' ? '' : `  (${info})`}`) }
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

if (setting('DB_NAME', '') !== 'conference_cms_scale' || (await fetch(`${BASE}/api/conferences/e2e-conf`).catch(() => ({}))).status !== 200) { console.log(`Refusing: ${BASE} is not the test copy.`); process.exit(2) }
// Fresh sign-in counters on the TEST copy (only rl:* keys; the limit is unchanged): every check signs in from the same
// address, so a suite run just before (e.g. email-verify.mjs) would otherwise leave this one answered with 429.
const DOCKER = process.platform === 'win32' ? 'C:\\Program Files\\Docker\\Docker\\resources\\bin\\docker.exe' : 'docker'
spawnSync(DOCKER, ['exec', 'cms-scalable-redis-1', 'sh', '-c', 'REDISCLI_AUTH=$REDIS_PASSWORD redis-cli --scan --pattern "rl:*" | xargs -r -n 100 env REDISCLI_AUTH=$REDIS_PASSWORD redis-cli DEL > /dev/null'])

const stamp = Date.now(), email = `invite-check-${stamp}@example.com`, name = `Invite check ${stamp}`, code = `INV${stamp}`.slice(0, 20)
const nepal = (ms) => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kathmandu' }).format(new Date(ms))
const browser = await chromium.launch()
try {
  // 1. Super Admin: new conference, then invite its convenor (as in the admin portal).
  const admin = await (await browser.newContext({ baseURL: BASE })).newPage()
  await admin.goto('/super-admin/login')
  await admin.locator('#sa-email').fill(ADMIN); await admin.locator('#sa-password').fill(PASSWORD)
  await admin.getByRole('button', { name: 'Sign in' }).click()
  await admin.getByRole('tab', { name: 'Conferences', exact: true }).click()
  await admin.getByRole('button', { name: 'New conference', exact: true }).click()
  await admin.locator('#new-name').fill(name); await admin.locator('#new-short-name').fill(`Inv${stamp}`)
  await admin.locator('#new-code').fill(code)
  await admin.locator('#new-start').fill(nepal(Date.now())); await admin.locator('#new-end').fill(nepal(Date.now() + 86_400_000))
  await admin.getByRole('button', { name: 'Create conference' }).click()
  await admin.getByText('Conference created with default key dates').waitFor()
  await admin.getByRole('tab', { name: 'Create convenor', exact: true }).click()
  await admin.locator('#cc-conference').selectOption({ label: `${name} (${code})` })
  await admin.locator('#cc-name').fill('Invited Convenor'); await admin.locator('#cc-email').fill(email); await admin.locator('#cc-phone').fill('9811111111')
  await admin.getByRole('button', { name: 'Send invitation' }).click()
  await admin.getByText(`Invitation sent to ${email}.`).waitFor()
  check('Super Admin creates a conference and invites a convenor', true)

  // 2. The email worker delivers it exactly once.
  let messages = []
  for (let i = 0; i < 60 && messages.length === 0; i++) {
    messages = (await (await fetch(`${MAIL}/api/v1/search?query=${encodeURIComponent(`to:"${email}"`)}`)).json()).messages ?? []
    if (!messages.length) await sleep(1000)
  }
  await sleep(5000)   // a second copy would arrive within the next worker rounds
  messages = (await (await fetch(`${MAIL}/api/v1/search?query=${encodeURIComponent(`to:"${email}"`)}`)).json()).messages ?? []
  check('the invitation email is delivered exactly once', messages.length === 1, `${messages.length} caught`)
  const body = messages.length ? await (await fetch(`${MAIL}/api/v1/message/${messages[0].ID}`)).json() : {}
  const link = `${body.Text ?? ''} ${body.HTML ?? ''}`.match(/https?:\/\/[^\s"'<>()]+\/set-password\?[^\s"'<>()]+/)?.[0]?.replace(/&amp;/g, '&')
  check('it contains a set-password link to this site', Boolean(link?.startsWith(BASE)), link ? new URL(link).pathname : 'no link')

  // 3. The invitee sets a password in the browser and lands in the convenor portal.
  const invitee = await (await browser.newContext()).newPage()
  await invitee.goto(link)
  await invitee.getByText('Set your password').first().waitFor()
  await invitee.locator('#password').fill(NEW_PASSWORD); await invitee.locator('#confirm_password').fill(NEW_PASSWORD)
  await invitee.getByRole('button', { name: 'Set password and continue' }).click()
  await invitee.waitForURL((u) => !u.pathname.startsWith('/set-password'), { timeout: 15000 }).catch(() => {})
  const landed = new URL(invitee.url()).pathname
  check('the invitee sets a password and lands in the portal', !landed.startsWith('/set-password') && !landed.endsWith('/login'), landed)

  // 4. The link works once only, and the new password signs in.
  const again = await (await browser.newContext()).newPage()
  await again.goto(link)
  await again.locator('#password').fill(NEW_PASSWORD).catch(() => {}); await again.locator('#confirm_password').fill(NEW_PASSWORD).catch(() => {})
  await again.getByRole('button', { name: 'Set password and continue' }).click().catch(() => {})
  await sleep(2000)
  check('the same link cannot be used a second time', new URL(again.url()).pathname.startsWith('/set-password'), new URL(again.url()).pathname)
  const slug = new URL(link).searchParams.get('conference')
  const login = await fetch(`${BASE}/api/auth/login`, { method: 'POST', headers: { 'content-type': 'application/json', origin: BASE }, body: JSON.stringify({ email, password: NEW_PASSWORD, role: 'convenor', conference: slug }) })
  check('the invitee signs in later with the new password as convenor', login.status === 200, `HTTP ${login.status}`)
} catch (e) {
  check('flow completed', false, String(e.message).split('\n')[0])
} finally { await browser.close() }
console.log(failed ? `${failed} check(s) failed` : 'All checks passed')
process.exit(failed ? 1 : 0)
