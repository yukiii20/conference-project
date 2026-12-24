// Mobile UX audit: screenshots and layout measurements of the public pages and every role's main screens at the phone
// and tablet widths of MOBILE_UX_IMPROVEMENT_REPORT.md. Read-only apart from signing the synthetic UAT accounts in.
//
//   node scripts/mobile-ux-audit.mjs --base http://localhost:8090 --api http://localhost:8090 --out docs/evidence/mobile-ux/before
//   node scripts/mobile-ux-audit.mjs --base http://localhost:5274 --api http://localhost:8090 --out .../after   (Vite dev → practice copy)
//   options: --browser chromium|firefox|webkit  --widths 360,390  --shots 360,768  --only public,attendee
//
// Only the practice copy (8090) or a local dev server in front of it may be used: never the live CMS (8080).
// Accounts are the synthetic ones in UAT_GUIDE.md §3 (@example.com).
import { mkdirSync, writeFileSync } from 'node:fs'
import path from 'node:path'
import { chromium, firefox, webkit } from '@playwright/test'

const args = Object.fromEntries(
  process.argv.slice(2).reduce((acc, a, i, all) => (a.startsWith('--') ? [...acc, [a.slice(2), all[i + 1]]] : acc), []),
)
const BASE = args.base ?? 'http://localhost:8090'
const API = args.api ?? 'http://localhost:8090'
const OUT = args.out ?? 'docs/evidence/mobile-ux/run'
const BROWSER = args.browser ?? 'chromium'
for (const u of [BASE, API]) {
  const url = new URL(u)
  if (!['localhost', '127.0.0.1'].includes(url.hostname) || url.port === '8080' || url.port === '' || url.port === '80') {
    console.error(`Refusing ${u}: only the practice copy (8090) or a local dev server may be audited.`)
    process.exit(2)
  }
}
const PASSWORD = 'UatTest!2027'
const SLUG = 'uat-2027'
const WIDTHS = (args.widths ?? '320,360,375,390,393,414,430,480,600,768,820,834,1024').split(',').map(Number)
const SHOT_WIDTHS = new Set((args.shots ?? '360,768').split(',').map(Number))
const LANDSCAPE = args.landscape === 'no' ? [] : [
  { width: 667, height: 375 },
  { width: 844, height: 390 },
]
const heightFor = (w) => (w < 600 ? Math.round(w * 2.16) : w < 900 ? Math.round(w * 1.4) : 768)

// [group, account email or null, login role, pages]
const GROUPS = [
  ['public', null, null, ['/', `/c/${SLUG}`, `/c/${SLUG}#key-dates`, `/c/${SLUG}/login`, `/c/${SLUG}/signup`, '/login', '/verify', '/super-admin/login']],
  ['attendee', 'uat-attendee1@example.com', 'attendee', ['/portal/dashboard', '/portal/ticket', '/portal/programme', '/portal/qa', '/portal/certificates', '/portal/notifications', '/profile']],
  ['author', 'uat-author1@example.com', 'author', ['/portal/author']],
  ['reviewer', 'uat-reviewer1@example.com', 'reviewer', ['/portal/reviewer']],
  ['staff', 'uat-staff@example.com', 'staff', ['/portal/staff']],
  ['convenor', 'uat-convenor@example.com', 'convenor', ['/convenor/dashboard', '/convenor/event/attendance', '/convenor/papers/submissions', '/convenor/event/programme', '/convenor/people/members']],
  ['manager', 'uat-manager@example.com', 'manager', ['/manager/dashboard', '/manager/papers/reviews']],
  ['superadmin', 'uat-superadmin@example.com', 'admin', ['/super-admin']],
  ['platformadmin', 'uat-admin@example.com', 'admin', ['/super-admin']],
]
const only = args.only ? new Set(args.only.split(',')) : null

/** Runs in the page: overflow, small touch targets, clipped text, tiny text. */
function measure() {
  const de = document.documentElement
  const visible = (el) => {
    const r = el.getBoundingClientRect()
    const cs = getComputedStyle(el)
    return r.width > 0 && r.height > 0 && cs.visibility !== 'hidden' && cs.display !== 'none' && !el.closest('[aria-hidden="true"],[inert]')
  }
  const describe = (el) => {
    const label = (el.getAttribute('aria-label') || el.textContent || el.getAttribute('placeholder') || el.name || '').trim().replace(/\s+/g, ' ').slice(0, 40)
    return `${el.tagName.toLowerCase()}${el.type ? `[${el.type}]` : ''} "${label}"`
  }
  const interactive = [...document.querySelectorAll('a[href], button, input:not([type=hidden]), select, textarea, [role=button], [role=tab], [role=menuitem]')]
    .filter(visible)
    // WCAG 2.5.8 exception: links inside running text.
    .filter((el) => !(el.tagName === 'A' && el.closest('p, li') && getComputedStyle(el).display === 'inline'))
  const small44 = []
  const small24 = []
  for (const el of interactive) {
    // A checkbox or radio inside a label: the label is the target.
    const target = (el.type === 'checkbox' || el.type === 'radio') && el.closest('label') ? el.closest('label') : el
    const r = target.getBoundingClientRect()
    const m = Math.min(r.width, r.height)
    if (m < 24) small24.push(`${describe(el)} ${Math.round(r.width)}×${Math.round(r.height)}`)
    else if (m < 44) small44.push(`${describe(el)} ${Math.round(r.width)}×${Math.round(r.height)}`)
  }
  const clipped = []
  for (const el of document.querySelectorAll('body *')) {
    if (!el.childElementCount && el.textContent.trim() && visible(el)) {
      const cs = getComputedStyle(el)
      const hides = ['hidden', 'clip'].includes(cs.overflowX) || ['hidden', 'clip'].includes(cs.overflow)
      if (hides && cs.textOverflow !== 'ellipsis' && !cs.webkitLineClamp?.match(/\d/) && el.scrollWidth > el.clientWidth + 1 && !el.classList.contains('sr-only')) clipped.push(describe(el))
    }
  }
  const offRight = [...document.querySelectorAll('body *')]
    .filter((el) => visible(el) && el.getBoundingClientRect().right > de.clientWidth + 1 && !el.closest('.overflow-x-auto, [class*="overflow-x-"], [data-scroll-x]') && getComputedStyle(el).position !== 'fixed')
    .slice(0, 5)
    .map(describe)
  let tiny = 0
  for (const el of document.querySelectorAll('body *')) {
    if ([...el.childNodes].some((n) => n.nodeType === 3 && n.textContent.trim()) && visible(el) && parseFloat(getComputedStyle(el).fontSize) < 12) tiny++
  }
  return {
    overflowX: de.scrollWidth - de.clientWidth,
    offRight,
    targets: interactive.length,
    under24: small24.length,
    under44: small44.length,
    under24List: small24.slice(0, 8),
    under44List: small44.slice(0, 8),
    clipped: clipped.slice(0, 8),
    tinyText: tiny,
    colorScheme: getComputedStyle(de).colorScheme,
  }
}

const engines = { chromium, firefox, webkit }
const browser = await engines[BROWSER].launch()
mkdirSync(OUT, { recursive: true })
const results = []
for (const [group, email, role, pages] of GROUPS) {
  if (only && !only.has(group)) continue
  const context = await browser.newContext({ hasTouch: true, isMobile: false, viewport: { width: 390, height: 844 }, deviceScaleFactor: 1 })
  if (email) {
    const res = await context.request.post(`${API}/api/auth/${role === 'admin' ? 'admin-login' : 'login'}`, {
      headers: { Origin: API, 'Content-Type': 'application/json' },
      data: role === 'admin' ? { email, password: PASSWORD } : { email, password: PASSWORD, role, conference: SLUG, remember_me: false },
    })
    if (!res.ok()) {
      console.error(`sign-in failed for ${group}: ${res.status()}`)
      results.push({ group, error: `sign-in ${res.status()}` })
      await context.close()
      continue
    }
  }
  const page = await context.newPage()
  for (const p of pages) {
    const viewports = [...WIDTHS.map((w) => ({ width: w, height: heightFor(w) })), ...LANDSCAPE]
    for (const vp of viewports) {
      await page.setViewportSize(vp)
      try {
        await page.goto(`${BASE}${p}${p.includes('?') || p.includes('#') || !email ? '' : `?conference=${SLUG}`}`, { waitUntil: 'networkidle', timeout: 30_000 })
      } catch {
        await page.waitForTimeout(1500)
      }
      await page.waitForTimeout(400)
      const m = await page.evaluate(measure)
      const name = `${group}${p.replace(/[/#?=]+/g, '_')}_${vp.width}x${vp.height}`
      const portrait = vp.height > vp.width
      if ((portrait && SHOT_WIDTHS.has(vp.width)) || (!portrait && vp.width === 667)) {
        await page.screenshot({ path: path.join(OUT, `${name}.png`), fullPage: false })
      }
      results.push({ group, page: p, viewport: `${vp.width}x${vp.height}`, url: page.url().replace(BASE, ''), ...m })
      process.stdout.write(`${name}: overflow ${m.overflowX}, <24 ${m.under24}, <44 ${m.under44}, clipped ${m.clipped.length}\n`)
    }
  }
  await context.close()
}
await browser.close()
writeFileSync(path.join(OUT, `audit-${BROWSER}.json`), JSON.stringify(results, null, 2))
const bad = results.filter((r) => r.overflowX > 1)
console.log(`\n${results.length} measurements, ${bad.length} with horizontal overflow; results in ${OUT}/audit-${BROWSER}.json`)
