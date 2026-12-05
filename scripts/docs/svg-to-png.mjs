// PNG copies (2x) of the chart SVGs in docs/images, for slides and Word documents.
import fs from 'node:fs'
import path from 'node:path'
import { chromium } from '@playwright/test'
const dir = path.resolve('docs/images'), pw = path.join(process.env.LOCALAPPDATA, 'ms-playwright')
const browser = await chromium.launch({ executablePath: path.join(pw, fs.readdirSync(pw).filter((d) => d.startsWith('chromium-')).sort().pop(), 'chrome-win64', 'chrome.exe') })
const page = await browser.newPage({ deviceScaleFactor: 2 })
for (const f of fs.readdirSync(dir).filter((f) => f.endsWith('.svg'))) {
  await page.setContent(`<body style="margin:0">${fs.readFileSync(path.join(dir, f), 'utf8')}</body>`)
  await page.locator('svg').first().screenshot({ path: path.join(dir, f.replace('.svg', '.png')) }); console.log(f)
}
await browser.close()
