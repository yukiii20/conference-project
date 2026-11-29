// Exact (non-estimating) reconciliation: match every canonical route (method + path template)
// against every statically-extracted scenario step (method + path template), using real
// segment-by-segment template matching -- not substring search. Reports, per canonical route,
// the list of scenario files/scenarios/steps that exercise it, and flags routes with zero matches.
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const here = path.dirname(fileURLToPath(import.meta.url))
const canonical = JSON.parse(fs.readFileSync(path.join(here, 'canonical_routes.json'), 'utf8'))
const steps = JSON.parse(fs.readFileSync(path.join(here, 'scenario_steps.json'), 'utf8'))

function segs(p) {
  const [bare] = p.split('?')
  return bare.split('/').filter((s) => s.length)
}

function matches(canonicalPath, stepPath) {
  const cs = segs(canonicalPath)
  const ss = segs(stepPath)
  if (cs.length === 0 && ss.length === 0) return true
  if (cs[cs.length - 1] === '*') {
    // wildcard trailing segment (e.g. /files/public/*): prefix must match, any remainder ok
    const prefix = cs.slice(0, -1)
    if (ss.length < prefix.length) return false
    return prefix.every((seg, i) => seg === ss[i])
  }
  if (cs.length !== ss.length) return false
  return cs.every((seg, i) => (seg.startsWith(':') ? true : seg === ss[i]))
}

const results = []
for (const route of canonical) {
  const hits = steps.filter((s) => s.method === route.method && matches(route.path, s.path))
  results.push({ ...route, hitCount: hits.length, hits: hits.map((h) => `${h.file}>${h.scenario}>#${h.step}`) })
}

const zero = results.filter((r) => r.hitCount === 0)
fs.writeFileSync(path.join(here, 'route_reconciliation.json'), JSON.stringify(results, null, 2))
console.log(`Canonical routes: ${results.length}`)
console.log(`Matched by >=1 scenario step: ${results.length - zero.length}`)
console.log(`Zero scenario-step matches: ${zero.length}`)
for (const r of zero) console.log(`  #${r.n} ${r.method} ${r.path} (${r.module})`)
