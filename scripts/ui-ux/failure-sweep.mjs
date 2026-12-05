// Audit: opens every menu page for each role while every data request fails (HTTP 500), and reports pages that
// then claim there is nothing to show ("No ... yet") or stay empty. TEST copy only.
//   node scripts/ui-ux/failure-sweep.mjs
import fs from 'node:fs'
import path from 'node:path'
import { chromium } from '@playwright/test'

const BASE = process.env.UIUX_BASE ?? 'http://localhost:8090'
if ((await fetch(`${BASE}/api/conferences/e2e-conf`).catch(() => ({}))).status !== 200) throw new Error(`Refusing: ${BASE} is not the test copy.`)
const pw = path.join(process.env.LOCALAPPDATA, 'ms-playwright')
const browser = await chromium.launch({ executablePath: path.join(pw, fs.readdirSync(pw).filter((d) => d.startsWith('chromium-')).sort().pop(), 'chrome-win64', 'chrome.exe') })
// Requests the page shell itself needs; everything else fails.
const KEEP = [/^\/api\/auth\//, /^\/api\/conferences\/e2e-conf$/, /^\/api\/platform-settings/, /^\/api\/me\/(conferences|roles)/, /^\/api\/conferences\/[^/]+\/my-roles/]
const FALSE_EMPTY = /\b(No [a-z][^.\n]{0,60}(yet|found|match(es)?|here|to show)|Nothing (to|here|yet)|You have no |isn't any|aren't any|There are no )/i

const roles = [
  { name: 'convenor', email: 'e2e-convenor@example.com', role: 'convenor', start: '/convenor/dashboard' },
  { name: 'author', email: 'e2e-author@example.com', role: 'author', start: '/portal/dashboard' },
  { name: 'reviewer', email: 'e2e-reviewer@example.com', role: 'reviewer', start: '/portal/dashboard' },
  { name: 'super admin', email: 'e2e-admin@example.com', admin: true, start: '/super-admin' },
]
const findings = []
for (const r of roles) {
  const ctx = await browser.newContext({ baseURL: BASE, viewport: { width: 1366, height: 900 } }); const p = await ctx.newPage()
  if (r.admin) {
    const res = await p.request.post('/api/auth/admin-login', { data: { email: r.email, password: 'Str0ng!Pass1' } })
    if (!res.ok()) { console.log(`${r.name}: sign-in failed ${res.status()}`); continue }
  } else {
    const res = await p.request.post('/api/auth/login', { data: { email: r.email, password: 'Str0ng!Pass1', role: r.role, conference: 'e2e-conf' } })
    if (!res.ok()) { console.log(`${r.name}: sign-in failed ${res.status()}`); continue }
  }
  await p.goto(r.start); await p.waitForLoadState('networkidle')
  const links = await p.locator('aside nav a, nav[aria-label] a, [role=tablist] [role=tab]').evaluateAll((els) => [...new Set(els.map((e) => e.getAttribute('href')).filter((h) => h && h.startsWith('/')))])
  await p.route((u) => u.pathname.startsWith('/api/') && !KEEP.some((k) => k.test(u.pathname)), (route) =>
    route.request().method() === 'GET'
      ? route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ error: { message: 'Something went wrong. Please try again.' } }) })
      : route.continue())
  for (const href of [r.start, ...links.filter((h) => h !== r.start)]) {
    await p.goto(href).catch(() => {}); await p.waitForTimeout(1800)
    const main = (await p.locator('main').first().innerText().catch(() => '')).trim()
    const empty = main.match(FALSE_EMPTY)?.[0]
    const hasError = /went wrong|could not|couldn.t|failed|try again/i.test(main)
    if (empty || !main) findings.push({ role: r.name, page: href, claim: empty ?? '(blank)', errorAlsoShown: hasError })
  }
  console.log(`${r.name}: ${links.length + 1} pages checked`)
  await ctx.close()
}
console.log(`\n${findings.length} pages show "nothing here" (or nothing) when their data failed to load:`)
for (const f of findings) console.log(`  ${f.role.padEnd(11)} ${f.page.padEnd(48)} "${f.claim}"${f.errorAlsoShown ? '  (error also shown)' : ''}`)
fs.writeFileSync('docs/images/ui-ux/failure-sweep.json', JSON.stringify(findings, null, 1))
await browser.close()
