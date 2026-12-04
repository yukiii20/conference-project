// Read-only load test against the lab API. Usage (through lab.sh): load [concurrency ...]
const BASE = process.env.LOAD_BASE ?? 'http://127.0.0.1:4400', password = 'Str0ng!Pass1', slug = 'e2e-conf'
const levels = process.argv.slice(2).map(Number).filter(Boolean)
const conf = (await (await fetch(`${BASE}/api/conferences/${slug}`)).json()).conference?.id
if (!conf) throw new Error('Refusing to run: not the seeded lab API.')
async function login(path, body) {
  const r = await fetch(BASE + path, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify(body) })
  if (r.status !== 200) throw new Error(`${path}: ${r.status}`)
  return r.headers.getSetCookie().map((c) => c.split(';')[0]).join('; ')
}
const role = (email, r) => login('/api/auth/login', { email, password, role: r, conference: slug })
const convenor = await role('e2e-convenor@example.com', 'convenor'), author = await role('e2e-author@example.com', 'author')
const admin = await login('/api/auth/admin-login', { email: 'e2e-admin@example.com', password })
const c = `/api/conferences/${conf}`
const targets = [
  ['public list', '/api/conferences/public'], ['public stats', '/api/conferences/public-stats'], ['conference page', `/api/conferences/${slug}`], ['health', '/api/health'],
  ['session', '/api/auth/session', author], ['author submissions', `${c}/my-submissions`, author], ['notifications', '/api/me/notifications', convenor],
  ['convenor submissions', `${c}/submissions`, convenor], ['convenor registrations', `${c}/registrations`, convenor], ['convenor members', `${c}/members`, convenor],
  ['convenor analytics', `${c}/analytics`, convenor], ['convenor email log', `${c}/email-log`, convenor], ['convenor activity', `${c}/activity-log`, convenor],
  ['audience report', `${c}/audience-report`, convenor], ['admin users', '/api/admin/users?page=1', admin], ['admin audit log', '/api/admin/audit-log', admin], ['admin dashboard', '/api/admin/dashboard', admin],
]
const pct = (a, p) => Math.round(a[Math.min(a.length - 1, Math.floor(a.length * p))])
const hit = async ([, path, cookie]) => {
  const t = performance.now()
  const r = await fetch(BASE + path, { headers: cookie ? { cookie } : {} }).catch(() => ({ status: 0, arrayBuffer: async () => new ArrayBuffer(0) }))
  const size = (await r.arrayBuffer()).byteLength
  return [performance.now() - t, r.status, size]
}
console.log('One request at a time (median of 7, ms):')
for (const t of targets) {
  await hit(t); const runs = []; for (let i = 0; i < 7; i++) runs.push(await hit(t))
  console.log(`  ${t[0].padEnd(24)} ${String(pct(runs.map((r) => r[0]).sort((a, b) => a - b), 0.5)).padStart(6)} ms  ${runs[0][1]}  ${Math.round(runs[0][2] / 1024)} KB`)
}
const mix = targets.filter((t) => !/health|analytics|report|dashboard/.test(t[0]))
for (const n of levels) {
  const times = []; let bad = 0; const end = Date.now() + 15000, start = Date.now()
  await Promise.all(Array.from({ length: n }, async (_, w) => { for (let i = w; Date.now() < end; i++) { const [ms, s] = await hit(mix[i % mix.length]); times.push(ms); if (s !== 200) bad++ } }))
  times.sort((a, b) => a - b)
  console.log(`${String(n).padStart(3)} at once: ${(times.length / ((Date.now() - start) / 1000)).toFixed(0)} requests/s, median ${pct(times, 0.5)} ms, p95 ${pct(times, 0.95)} ms, not-200: ${bad}`)
}
