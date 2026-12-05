// Screenshots of how the interface behaves when things go wrong or are slow, on the TEST copy only (synthetic data).
//   node scripts/ui-ux/probe.mjs before|after [scenario ...]
// Failures are simulated in the browser (request interception, Chrome network throttling); the server is not changed.
import fs from 'node:fs'
import path from 'node:path'
import { chromium } from '@playwright/test'

const BASE = process.env.UIUX_BASE ?? 'http://localhost:8090'
const [label = 'before', ...only] = process.argv.slice(2)
const OUT = path.resolve('docs/images/ui-ux'); fs.mkdirSync(OUT, { recursive: true })
const PASSWORD = 'Str0ng!Pass1'
if ((await fetch(`${BASE}/api/conferences/e2e-conf`).catch(() => ({}))).status !== 200) throw new Error(`Refusing: ${BASE} is not the test copy.`)

const pw = path.join(process.env.LOCALAPPDATA, 'ms-playwright')
const browser = await chromium.launch({ executablePath: path.join(pw, fs.readdirSync(pw).filter((d) => d.startsWith('chromium-')).sort().pop(), 'chrome-win64', 'chrome.exe') })
const results = []

async function page(viewport = { width: 1366, height: 860 }) {
  const context = await browser.newContext({ viewport, baseURL: BASE })
  return context.newPage()
}
async function signIn(p, email, role) {
  await p.goto('/c/e2e-conf/login')
  await p.locator('#si-email').fill(email)
  await p.locator('#si-password').fill(PASSWORD)
  await p.locator('#si-role').selectOption(role)
  await Promise.all([p.waitForResponse((r) => r.url().includes('/api/auth/login')), p.getByRole('button', { name: 'Sign in' }).click()])
  await p.waitForLoadState('networkidle')
}
async function shot(p, name, note) {
  const file = `${label}-${name}.png`
  await p.screenshot({ path: path.join(OUT, file) })
  const text = (await p.locator('main, [role=dialog], body').first().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 300)
  results.push({ name, file, note, text })
  console.log(`${name}: ${file}\n   ${note}\n   visible: ${text.slice(0, 220)}`)
}
const dashboard = (url) => /\/api\/conferences\/[^/]+\/dashboard/.test(url)

const scenarios = {
  // 1. The connection drops while a page loads its data.
  async offline() {
    const p = await page(); await signIn(p, 'e2e-convenor@example.com', 'convenor')
    await p.route((u) => dashboard(u.href), (r) => r.abort('internetdisconnected'))
    await p.goto('/convenor/dashboard'); await p.waitForTimeout(2500)
    await shot(p, 'offline-dashboard', 'Dashboard data cannot be loaded: no connection')
    await p.context().close()
  },
  // 2. The load balancer answers 502 (an application copy restarting) with an HTML page.
  async gateway() {
    const p = await page(); await signIn(p, 'e2e-convenor@example.com', 'convenor')
    await p.route((u) => dashboard(u.href), (r) => r.fulfill({ status: 502, contentType: 'text/html', body: '<html><body>502 Bad Gateway</body></html>' }))
    await p.goto('/convenor/dashboard'); await p.waitForTimeout(2500)
    await shot(p, 'server-restarting', 'Dashboard request answered 502 by the load balancer')
    await p.context().close()
  },
  // 3. The request never answers.
  async hung() {
    const p = await page(); await signIn(p, 'e2e-convenor@example.com', 'convenor')
    await p.route((u) => dashboard(u.href), () => {})
    await p.goto('/convenor/dashboard'); await p.waitForTimeout(35_000)
    await shot(p, 'no-answer-35s', 'Dashboard request has had no answer for 35 seconds')
    await p.context().close()
  },
  // 4. The session ends while the user is working.
  async expired() {
    const p = await page(); await signIn(p, 'e2e-convenor@example.com', 'convenor')
    await p.goto('/convenor/dashboard'); await p.waitForLoadState('networkidle')
    // A real expiry: the session check now says "signed out" as well.
    await p.route((u) => u.pathname === '/api/auth/session', (r) => r.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ user: null, roles: [], isAdmin: false, isSuperAdmin: false, conference: null }) }))
    await p.route((u) => u.pathname.startsWith('/api/') && !u.pathname.startsWith('/api/auth/'), (r) =>
      r.fulfill({ status: 401, contentType: 'application/json', body: JSON.stringify({ error: { message: 'You need to sign in to do that.' } }) }))
    await p.getByRole('link', { name: /Submissions|Papers/ }).first().click(); await p.waitForTimeout(2500)
    await shot(p, 'session-expired', 'The session ended; the next page asks the server for data')
    await p.context().close()
  },
  // 5. A paper upload on a slow connection (real upload, throttled by Chrome).
  async upload() {
    const p = await page(); await signIn(p, 'e2e-author@example.com', 'author')
    const conf = (await (await p.request.get('/api/conferences/e2e-conf')).json()).conference.id
    const form = await (await p.request.get(`/api/conferences/${conf}/author-form`)).json()
    const created = await p.request.post(`/api/conferences/${conf}/submissions`, { data: { track_id: form.tracks[0].id, title: `UX upload probe ${Date.now()}`, abstract: 'Synthetic.' } })
    if (!created.ok()) throw new Error(`draft: ${created.status()}`)
    await p.goto('/portal/author'); await p.waitForLoadState('networkidle')
    await p.getByText(/UX upload probe/).first().click(); await p.waitForLoadState('networkidle')
    const cdp = await p.context().newCDPSession(p)
    await cdp.send('Network.emulateNetworkConditions', { offline: false, latency: 50, downloadThroughput: 2e6, uploadThroughput: 150_000 })
    const pdf = Buffer.concat([Buffer.from('%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 612 792]>>endobj\n'), Buffer.alloc(3 * 1024 * 1024, 37), Buffer.from('\ntrailer<</Root 1 0 R>>\n%%EOF\n')])
    await p.locator('input[type=file]').first().setInputFiles({ name: 'paper-draft.pdf', mimeType: 'application/pdf', buffer: pdf })
    await p.waitForTimeout(6000)
    // The page scrolls inside the app shell, so photograph the upload area itself (Playwright scrolls to it).
    const area = (await p.locator('[role=progressbar]').count())
      ? p.locator('[role=progressbar]').first().locator('xpath=ancestor::div[4]')
      : p.locator('input[type=file]').first().locator('xpath=ancestor::div[2]')
    const file = `${label}-upload-in-progress.png`
    await area.screenshot({ path: path.join(OUT, file) })
    results.push({ name: 'upload-in-progress', file, note: 'A 3 MB paper is being uploaded on a slow connection (6 s in)', text: (await area.innerText()).replace(/\s+/g, ' ').slice(0, 300) })
    console.log(`upload-in-progress: ${file}`)
    await p.context().close()
  },
  // 6. Too many sign-in attempts.
  async limited() {
    const p = await page({ width: 390, height: 844 })
    await p.route((u) => u.pathname === '/api/auth/login', (r) => r.fulfill({ status: 429, contentType: 'application/json', headers: { 'Retry-After': '600' }, body: JSON.stringify({ error: { message: 'Too many attempts. Please wait a few minutes and try again.' } }) }))
    await p.goto('/c/e2e-conf/login'); await p.locator('#si-email').fill('e2e-author@example.com'); await p.locator('#si-password').fill('wrong-password-1')
    await p.locator('#si-role').selectOption('author'); await p.getByRole('button', { name: 'Sign in' }).click(); await p.waitForTimeout(1500)
    await shot(p, 'too-many-attempts-mobile', 'Sign-in refused with 429 (phone width)')
    await p.context().close()
  },
}

for (const [name, run] of Object.entries(scenarios)) {
  if (only.length && !only.includes(name)) continue
  try { await run() } catch (e) { console.log(`${name}: probe failed: ${e.message.split('\n')[0]}`) }
}
fs.writeFileSync(path.join(OUT, `${label}.json`), JSON.stringify(results, null, 1))
await browser.close()
