// k6 workload: people browsing with about one second between pages. Started by scripts/run-load-tests.ps1.
import http from 'k6/http'
import { check, sleep } from 'k6'

const BASE = __ENV.BASE_URL || 'http://gateway:8080', slug = 'e2e-conf', password = 'Str0ng!Pass1'
export const options = {
  scenarios: { people: { executor: 'ramping-vus', startVUs: 1, gracefulRampDown: '5s', gracefulStop: '10s',
    stages: [{ duration: '8s', target: +__ENV.VUS }, { duration: `${__ENV.SECONDS || 30}s`, target: +__ENV.VUS }] } },
  thresholds: { http_req_failed: [{ threshold: 'rate<0.10', abortOnFail: true, delayAbortEval: '12s' }] },
  summaryTrendStats: ['avg', 'med', 'p(95)', 'p(99)', 'max'],
}

export function setup() {
  const conf = http.get(`${BASE}/api/conferences/${slug}`).json('conference.id')
  if (!conf) throw new Error('Not the seeded test environment.')
  const login = (path, body) => {
    const r = http.post(BASE + path, JSON.stringify(body), { headers: { 'Content-Type': 'application/json' } })
    if (r.status !== 200) throw new Error(`${path} ${r.status}`)
    return Object.entries(r.cookies).map(([k, v]) => `${k}=${v[0].value}`).join('; ')
  }
  const role = (r) => login('/api/auth/login', { email: `e2e-${r}@example.com`, password, role: r, conference: slug })
  const convenor = role('convenor'), author = role('author')
  const track = http.get(`${BASE}/api/conferences/${conf}/author-form`, { headers: { Cookie: author } }).json('tracks.0.id')
  return { conf, convenor, author, track, admin: login('/api/auth/admin-login', { email: 'e2e-admin@example.com', password }) }
}

export default function (d) {
  const c = `/api/conferences/${d.conf}`
  const get = (name, path, cookie) => check(http.get(BASE + path, { headers: cookie ? { Cookie: cookie } : {}, tags: { name } }), { ok: (r) => r.status === 200 })
  const p = __ENV.MIX === 'visitors' ? 0 : Math.random()
  if (p < 0.45) { // visitor
    get('public list', '/api/conferences/public'); get('conference page', `/api/conferences/${slug}`)
  } else if (p < 0.75) { // author
    get('session', '/api/auth/session', d.author); get('my submissions', `${c}/my-submissions`, d.author); get('notifications', '/api/me/notifications', d.author)
  } else if (p < 0.90) { // organiser
    get('session', '/api/auth/session', d.convenor); get('submissions', `${c}/submissions`, d.convenor); get('registrations', `${c}/registrations`, d.convenor)
  } else if (p < 0.96) { // administrator
    get('users', '/api/admin/users?page=1', d.admin); get('audit log', '/api/admin/audit-log', d.admin)
  } else { // writes
    const r = http.post(`${BASE}/api/me/notifications/read-all`, null, { headers: { Cookie: d.author }, tags: { name: 'mark read' } })
    check(r, { ok: (x) => x.status === 200 })
    if (d.track) check(http.post(`${BASE}${c}/submissions`, JSON.stringify({ track_id: d.track, title: `Load draft ${__VU}-${__ITER}`, abstract: 'Synthetic draft.' }),
      { headers: { Cookie: d.author, 'Content-Type': 'application/json' }, tags: { name: 'new draft' } }), { ok: (x) => x.status === 201 })
  }
  sleep(0.5 + Math.random())
}

export function handleSummary({ metrics: m }) {
  const t = m.http_req_duration.values, n = (x) => Math.round(x)
  return { stdout: 'RESULT ' + JSON.stringify({ vus: +__ENV.VUS, rps: +m.http_reqs.values.rate.toFixed(1), requests: m.http_reqs.values.count, errors_pct: +(m.http_req_failed.values.rate * 100).toFixed(2),
    checks_failed: m.checks ? m.checks.values.fails : 0, avg: n(t.avg), p50: n(t.med), p95: n(t['p(95)']), p99: n(t['p(99)']), max: n(t.max) }) + '\n' }
}
