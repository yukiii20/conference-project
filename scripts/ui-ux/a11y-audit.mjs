// Accessibility audit with axe-core (WCAG 2.0/2.1/2.2 A and AA rules) on representative pages of the TEST copy.
//   node scripts/ui-ux/a11y-audit.mjs <folder containing node_modules/axe-core> [label]
// axe finds about a third to a half of accessibility problems; it does not prove compliance.
import fs from 'node:fs'
import path from 'node:path'
import { chromium } from '@playwright/test'

const BASE = process.env.UIUX_BASE ?? 'http://localhost:8090'
const [axeDir, label = 'audit'] = process.argv.slice(2)
if ((await fetch(`${BASE}/api/conferences/e2e-conf`).catch(() => ({}))).status !== 200) throw new Error(`Refusing: ${BASE} is not the test copy.`)
const axe = fs.readFileSync(path.join(axeDir, 'node_modules/axe-core/axe.min.js'), 'utf8')
const pw = path.join(process.env.LOCALAPPDATA, 'ms-playwright')
const browser = await chromium.launch({ executablePath: path.join(pw, fs.readdirSync(pw).filter((d) => d.startsWith('chromium-')).sort().pop(), 'chrome-win64', 'chrome.exe') })

const sets = [
  { who: 'visitor', pages: ['/', '/c/e2e-conf', '/c/e2e-conf/login', '/c/e2e-conf/signup', '/super-admin/login', '/forgot-password', '/no-such-page'] },
  { who: 'convenor', login: ['e2e-convenor@example.com', 'convenor'], pages: ['/convenor/dashboard', '/convenor/setup', '/convenor/papers', '/convenor/people', '/convenor/event', '/convenor/communication'] },
  { who: 'author', login: ['e2e-author@example.com', 'author'], pages: ['/portal/dashboard', '/portal/author', '/portal/profile', '/portal/notifications'] },
  { who: 'reviewer', login: ['e2e-reviewer@example.com', 'reviewer'], pages: ['/portal/reviewer'] },
  { who: 'super admin', admin: 'e2e-admin@example.com', pages: ['/super-admin'] },
]
const all = []
for (const set of sets) {
  const ctx = await browser.newContext({ baseURL: BASE, viewport: { width: 1366, height: 900 } }); const p = await ctx.newPage()
  if (set.login) await p.request.post('/api/auth/login', { data: { email: set.login[0], password: 'Str0ng!Pass1', role: set.login[1], conference: 'e2e-conf' } })
  if (set.admin) await p.request.post('/api/auth/admin-login', { data: { email: set.admin, password: 'Str0ng!Pass1' } })
  for (const url of set.pages) {
    await p.goto(url); await p.waitForLoadState('networkidle'); await p.waitForTimeout(400)
    await p.addScriptTag({ content: axe })
    const r = await p.evaluate(async () => (await window.axe.run(document, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] } })).violations
      .map((v) => ({ id: v.id, impact: v.impact, help: v.help, nodes: v.nodes.length, sample: v.nodes[0]?.target.join(' ') + ' :: ' + (v.nodes[0]?.failureSummary ?? '').split('\n')[1]?.trim() })))
    for (const v of r) all.push({ who: set.who, url, ...v })
    console.log(`${set.who.padEnd(11)} ${url.padEnd(26)} ${r.length ? r.map((v) => `${v.id}(${v.nodes})`).join(', ') : 'no violations'}`)
  }
  await ctx.close()
}
const byRule = {}
for (const v of all) (byRule[v.id] ??= { impact: v.impact, help: v.help, pages: 0, nodes: 0, sample: v.sample }), byRule[v.id].pages++, byRule[v.id].nodes += v.nodes
console.log('\nBy rule:'); for (const [id, v] of Object.entries(byRule)) console.log(`  ${id} [${v.impact}] on ${v.pages} pages, ${v.nodes} elements: ${v.help}\n     e.g. ${v.sample}`)
fs.writeFileSync(`docs/images/ui-ux/a11y-${label}.json`, JSON.stringify({ byRule, all }, null, 1))
await browser.close()
