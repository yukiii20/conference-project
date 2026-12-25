// Whitespace audit: finds the largest empty vertical bands (no text, image, control or coloured box edge) on the public
// pages and every role's main screens, with the content just above and below each band. Read-only apart from signing
// the synthetic UAT accounts in. Used for UI_UX_IMPROVEMENT_REPORT.md.
//
//   node scripts/whitespace-audit.mjs --base http://localhost:8090 --out docs/evidence/ui-ux/whitespace-before
//   node scripts/whitespace-audit.mjs --base http://localhost:5274 --api http://localhost:8090 --out .../whitespace-after
//   options: --widths 390,1280  --only public,convenor  --shots yes  --min 120 (smallest band reported, px)
//
// Only the practice copy (8090) or a local dev server in front of it may be used: never the live CMS (8080).
import { mkdirSync, writeFileSync } from 'node:fs'
import path from 'node:path'
import { chromium } from '@playwright/test'

const args = Object.fromEntries(
  process.argv.slice(2).reduce((acc, a, i, all) => (a.startsWith('--') ? [...acc, [a.slice(2), all[i + 1]]] : acc), []),
)
const BASE = args.base ?? 'http://localhost:8090'
const API = args.api ?? BASE
const OUT = args.out ?? 'docs/evidence/ui-ux/whitespace-run'
for (const u of [BASE, API]) {
  const url = new URL(u)
  if (!['localhost', '127.0.0.1'].includes(url.hostname) || ['8080', '', '80'].includes(url.port)) {
    console.error(`Refusing ${u}: only the practice copy (8090) or a local dev server may be audited.`)
    process.exit(2)
  }
}
const PASSWORD = 'UatTest!2027'
const SLUG = 'uat-2027'
const WIDTHS = (args.widths ?? '390,1280').split(',').map(Number)
const MIN_GAP = Number(args.min ?? 120)
const SHOTS = args.shots !== 'no'

const GROUPS = [
  ['public', null, null, ['/', `/c/${SLUG}`, `/c/${SLUG}/login`, `/c/${SLUG}/signup`, '/login', '/verify']],
  ['attendee', 'uat-attendee1@example.com', 'attendee', ['/portal/dashboard', '/portal/ticket', '/portal/programme', '/portal/certificates', '/portal/notifications', '/profile']],
  ['author', 'uat-author1@example.com', 'author', ['/portal/author']],
  ['reviewer', 'uat-reviewer1@example.com', 'reviewer', ['/portal/reviewer']],
  ['convenor', 'uat-convenor@example.com', 'convenor', ['/convenor/dashboard', '/convenor/event/attendance', '/convenor/papers/submissions', '/convenor/people/members', '/convenor/setup/branding']],
  ['manager', 'uat-manager@example.com', 'manager', ['/manager/dashboard']],
  ['superadmin', 'uat-superadmin@example.com', 'admin', ['/super-admin']],
]
const only = args.only ? new Set(args.only.split(',')) : null

/** Runs in the page: vertical empty bands between visible content, in document coordinates. */
function emptyBands(minGap) {
  const de = document.documentElement
  const docH = de.scrollHeight
  const covered = []
  const label = (el) => (el.getAttribute?.('aria-label') || el.textContent || el.getAttribute?.('alt') || el.tagName).trim().replace(/\s+/g, ' ').slice(0, 50)
  const visible = (el, r) => {
    if (r.width < 2 || r.height < 2) return false
    const cs = getComputedStyle(el)
    return cs.visibility !== 'hidden' && cs.display !== 'none' && Number(cs.opacity) > 0.05 && !el.closest('[aria-hidden="true"]')
  }
  const items = []
  for (const el of document.querySelectorAll('body *')) {
    if (el.closest('.sr-only')) continue
    const r = el.getBoundingClientRect()
    if (!visible(el, r)) continue
    const cs = getComputedStyle(el)
    const hasText = [...el.childNodes].some((n) => n.nodeType === 3 && n.textContent.trim())
    const media = ['IMG', 'SVG', 'VIDEO', 'CANVAS', 'INPUT', 'SELECT', 'TEXTAREA', 'BUTTON', 'IFRAME'].includes(el.tagName.toUpperCase())
    // A visible box (border or filled background different from the page) counts as content only at its edges, so an
    // empty card interior is still reported as space.
    const boxed = cs.borderTopWidth !== '0px' || (cs.backgroundColor !== 'rgba(0, 0, 0, 0)' && el !== document.body && r.width < de.clientWidth - 4)
    const top = r.top + window.scrollY
    if (hasText || media) items.push({ top, bottom: top + r.height, el })
    else if (boxed) {
      items.push({ top, bottom: top + 2, el })
      items.push({ top: top + r.height - 2, bottom: top + r.height, el })
    }
  }
  items.sort((a, b) => a.top - b.top)
  let cursor = 0
  let prev = null
  const bands = []
  for (const it of items) {
    if (it.top - cursor >= minGap && prev) bands.push({ from: Math.round(cursor), to: Math.round(it.top), size: Math.round(it.top - cursor), above: label(prev.el), below: label(it.el) })
    if (it.bottom > cursor) {
      cursor = it.bottom
      prev = it
    }
  }
  if (docH - cursor >= minGap && prev) bands.push({ from: Math.round(cursor), to: docH, size: Math.round(docH - cursor), above: label(prev.el), below: '(end of page)' })
  covered.push(...bands)
  return { docHeight: docH, viewport: window.innerHeight, bands: covered.sort((a, b) => b.size - a.size).slice(0, 6) }
}

const browser = await chromium.launch()
mkdirSync(OUT, { recursive: true })
const results = []
for (const [group, email, role, pages] of GROUPS) {
  if (only && !only.has(group)) continue
  const context = await browser.newContext({ viewport: { width: 390, height: 844 }, deviceScaleFactor: 1, reducedMotion: 'reduce' })
  if (email) {
    const res = await context.request.post(`${API}/api/auth/${role === 'admin' ? 'admin-login' : 'login'}`, {
      headers: { Origin: API, 'Content-Type': 'application/json' },
      data: role === 'admin' ? { email, password: PASSWORD } : { email, password: PASSWORD, role, conference: SLUG, remember_me: false },
    })
    if (!res.ok()) {
      results.push({ group, error: `sign-in ${res.status()}` })
      await context.close()
      continue
    }
  }
  const page = await context.newPage()
  for (const p of pages) {
    for (const w of WIDTHS) {
      await page.setViewportSize({ width: w, height: w < 600 ? 844 : 900 })
      try {
        await page.goto(`${BASE}${p}${p.includes('?') || !email ? '' : `?conference=${SLUG}`}`, { waitUntil: 'networkidle', timeout: 30_000 })
      } catch {
        await page.waitForTimeout(1500)
      }
      await page.waitForTimeout(500)
      const m = await page.evaluate(emptyBands, MIN_GAP)
      const name = `${group}${p.replace(/[/#?=]+/g, '_')}_${w}`
      if (SHOTS) await page.screenshot({ path: path.join(OUT, `${name}.png`), fullPage: true })
      results.push({ group, page: p, width: w, ...m })
      console.log(`${name.padEnd(48)} doc ${String(m.docHeight).padStart(5)} px  largest gap ${m.bands[0]?.size ?? 0} px${m.bands[0] ? `  (${m.bands[0].above} → ${m.bands[0].below})` : ''}`)
    }
  }
  await context.close()
}
await browser.close()
writeFileSync(path.join(OUT, 'whitespace.json'), JSON.stringify(results, null, 2))
