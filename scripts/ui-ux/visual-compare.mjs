// Compares normal pages of two builds pixel by pixel, to show the visual identity did not change.
//   node scripts/ui-ux/visual-compare.mjs <old base url> <new base url>
// Both must use the same test API and data. Differences are reported as a share of all pixels.
import fs from 'node:fs'
import path from 'node:path'
import { chromium } from '@playwright/test'

const [OLD, NEW] = process.argv.slice(2)
const OUT = path.resolve('docs/images/ui-ux/visual'); fs.mkdirSync(OUT, { recursive: true })
const pw = path.join(process.env.LOCALAPPDATA, 'ms-playwright')
const browser = await chromium.launch({ executablePath: path.join(pw, fs.readdirSync(pw).filter((d) => d.startsWith('chromium-')).sort().pop(), 'chrome-win64', 'chrome.exe') })
const pages = [
  { name: 'home', url: '/' },
  { name: 'conference', url: '/c/e2e-conf' },
  { name: 'sign-in', url: '/c/e2e-conf/login' },
  { name: 'convenor-dashboard', url: '/convenor/dashboard', as: ['e2e-convenor@example.com', 'convenor'] },
  { name: 'convenor-papers', url: '/convenor/papers/submissions', as: ['e2e-convenor@example.com', 'convenor'] },
  { name: 'author-submissions', url: '/portal/author', as: ['e2e-author@example.com', 'author'] },
  { name: 'author-profile-mobile', url: '/portal/profile', as: ['e2e-author@example.com', 'author'], mobile: true },
]
async function shoot(base, p, file) {
  const ctx = await browser.newContext({ baseURL: base, viewport: p.mobile ? { width: 390, height: 844 } : { width: 1366, height: 900 }, reducedMotion: 'reduce' })
  const page = await ctx.newPage()
  if (p.as) await page.request.post('/api/auth/login', { data: { email: p.as[0], password: 'Str0ng!Pass1', role: p.as[1], conference: 'e2e-conf' } })
  await page.goto(p.url); await page.waitForLoadState('networkidle'); await page.waitForTimeout(1200)
  // Things that change on their own (clock, counters) are hidden in both.
  await page.addStyleTag({ content: 'video, [aria-live], time { visibility: hidden !important }' })
  await page.screenshot({ path: file }); await ctx.close()
}
const page = await (await browser.newContext()).newPage()
const results = []
for (const p of pages) {
  const a = path.join(OUT, `${p.name}-before.png`), b = path.join(OUT, `${p.name}-after.png`)
  await shoot(OLD, p, a); await shoot(NEW, p, b)
  const diff = await page.evaluate(async ([x, y]) => {
    const load = (src) => new Promise((ok) => { const i = new Image(); i.onload = () => ok(i); i.src = src })
    const [i1, i2] = await Promise.all([load(x), load(y)])
    const w = Math.min(i1.width, i2.width), h = Math.min(i1.height, i2.height)
    const c = document.createElement('canvas'); c.width = w; c.height = h; const g = c.getContext('2d')
    g.drawImage(i1, 0, 0); const d1 = g.getImageData(0, 0, w, h).data
    g.drawImage(i2, 0, 0); const d2 = g.getImageData(0, 0, w, h).data
    let n = 0; for (let k = 0; k < d1.length; k += 4) if (Math.abs(d1[k] - d2[k]) + Math.abs(d1[k + 1] - d2[k + 1]) + Math.abs(d1[k + 2] - d2[k + 2]) > 24) n++
    return { changed: n, total: w * h }
  }, ['data:image/png;base64,' + fs.readFileSync(a).toString('base64'), 'data:image/png;base64,' + fs.readFileSync(b).toString('base64')])
  const share = (100 * diff.changed / diff.total).toFixed(2)
  results.push({ page: p.name, changed_pct: +share }); console.log(`${p.name.padEnd(24)} ${share}% of pixels differ`)
}
fs.writeFileSync(path.join(OUT, 'visual-compare.json'), JSON.stringify(results, null, 1))
await browser.close()
