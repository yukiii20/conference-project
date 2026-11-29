// Pure static extraction: import every contract scenario file (no HTTP calls) and dump
// every step's method + path template exactly as authored, plus the file/scenario name.
// Used to build an exact (not substring-matched) reconciliation against canonical routes.
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath, pathToFileURL } from 'node:url'

const here = path.dirname(fileURLToPath(import.meta.url))
const scenariosDir = path.join(here, '..', 'tests', 'contract', 'scenarios')
const files = fs.readdirSync(scenariosDir).filter((f) => f.endsWith('.mjs')).sort()

const out = []
for (const file of files) {
  const { default: scenarios } = await import(pathToFileURL(path.join(scenariosDir, file)).href)
  for (const scenario of scenarios) {
    for (const [i, step] of scenario.steps.entries()) {
      if (!step.path) continue
      out.push({
        file,
        scenario: scenario.name,
        step: i + 1,
        method: step.method ?? 'GET',
        path: step.path,
        expectStatus: step.expectStatus ?? null,
      })
    }
  }
}
fs.writeFileSync(path.join(here, 'scenario_steps.json'), JSON.stringify(out, null, 2))
console.log(`Extracted ${out.length} steps from ${files.length} files`)
