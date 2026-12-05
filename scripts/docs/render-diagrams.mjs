// Renders the Mermaid diagrams in docs/ARCHITECTURE_DIAGRAMS.md to docs/images/diagrams/*.svg and *.png.
//   node scripts/docs/render-diagrams.mjs <folder containing node_modules/mermaid>
// Uses the Chromium that Playwright installed; nothing is downloaded.
import fs from 'node:fs'
import path from 'node:path'
import { chromium } from '@playwright/test'
const root = path.resolve(path.dirname(new URL(import.meta.url).pathname.replace(/^\/(\w:)/, '$1')), '../..')
const doc = fs.readFileSync(path.join(root, 'docs/ARCHITECTURE_DIAGRAMS.md'), 'utf8')
const out = path.join(root, 'docs/images/diagrams'); fs.mkdirSync(out, { recursive: true })
const blocks = [...doc.matchAll(/^## (\d+)\. (.+)\n\n```mermaid\n([\s\S]*?)```/gm)]
const pw = path.join(process.env.LOCALAPPDATA, 'ms-playwright')
const exe = path.join(pw, fs.readdirSync(pw).filter((d) => d.startsWith('chromium-')).sort().pop(), 'chrome-win64', 'chrome.exe')
const browser = await chromium.launch({ executablePath: exe })
const page = await browser.newPage({ deviceScaleFactor: 2 })
await page.setContent('<body style="margin:0;background:#fff"><div id="o" style="display:inline-block;padding:16px;background:#fff"></div></body>')
await page.addScriptTag({ path: path.join(process.argv[2], 'node_modules/mermaid/dist/mermaid.min.js') })
await page.evaluate(() => mermaid.initialize({ startOnLoad: false, theme: 'neutral', fontFamily: 'Segoe UI, Arial, sans-serif', flowchart: { htmlLabels: false, useMaxWidth: false }, sequence: { useMaxWidth: false } }))
let failed = 0
for (const [, n, title, src] of blocks) {
  const name = `${n.padStart(2, '0')}-${title.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '')}`
  const svg = await page.evaluate(async ([s, id]) => { try { const r = await mermaid.render(id, s); document.getElementById('o').innerHTML = r.svg; return r.svg } catch (e) { return 'ERROR ' + e.message } }, [src, `d${n}`])
  if (svg.startsWith('ERROR')) { failed++; console.log(`${name}: ${svg}`); continue }
  fs.writeFileSync(path.join(out, `${name}.svg`), svg)
  await page.locator('#o').screenshot({ path: path.join(out, `${name}.png`) })
  console.log(`${name}: ok`)
}
await browser.close(); process.exit(failed ? 1 : 0)
