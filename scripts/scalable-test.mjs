// Verifies the running TEST copy of the Docker environment (synthetic data only): several copies, shared state, failures.
// It refuses to run against anything without the synthetic test conference, so it can never touch the live copy.
//   node scripts/scalable-test.mjs
import { execFileSync, execFile } from 'node:child_process'
import { readFileSync } from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
const password = 'Str0ng!Pass1', slug = 'e2e-conf', HOME = path.join(process.env.LOCALAPPDATA, 'ConferenceCMS', 'scalable')
const setting = (k, d) => readFileSync(path.join(HOME, 'scalable.env'), 'utf8').match(new RegExp(`^${k}=(.*)$`, 'm'))?.[1].trim() || d
const BASE = `http://localhost:${setting('CMS_PORT', '8090')}`, MAIL = `http://localhost:${setting('MAIL_PORT', '8026')}`
const bin = 'C:\\Program Files\\Docker\\Docker\\resources\\bin', env = { ...process.env, PATH: `${bin};${process.env.PATH}` }, docker = `${bin}\\docker.exe`
// LAB_COMPOSE_EXTRA: an extra compose file for the test copy (e.g. a candidate image), as in scripts/test-lab/lab.sh;
// without it, the restarts below would bring the copies back on the default image.
const EXTRA = process.env.LAB_COMPOSE_EXTRA || ''
if (/live\.yaml$/i.test(EXTRA)) { console.log('Refusing: LAB_COMPOSE_EXTRA must not be the live copy\'s file.'); process.exit(2) }
const compose = ['compose', '-p', 'cms-scalable', '--env-file', path.join(HOME, 'scalable.env'), '-f', fileURLToPath(new URL('../deploy/scalable/compose.yaml', import.meta.url)), ...(EXTRA ? ['-f', EXTRA] : [])]
const dc = (...a) => execFileSync(docker, [...compose, ...a], { env, encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }).trim()
const dcAsync = (...a) => new Promise((r) => execFile(docker, [...compose, ...a], { env }, (e, out) => r(String(out))))
const secret = (k) => readFileSync(path.join(HOME, 'scalable.env'), 'utf8').match(new RegExp(`^${k}=(.*)$`, 'm'))[1].trim()
const sql = (q) => dc('exec', '-T', 'mysql', 'sh', '-c', `MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysql -uroot -N conference_cms_scale -e "${q}"`)
const flush = () => dc('exec', '-T', 'redis', 'sh', '-c', 'REDISCLI_AUTH=$REDIS_PASSWORD redis-cli FLUSHALL')
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))
let failed = 0
const check = (name, ok, info = '') => { if (!ok) failed++; console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${info === '' ? '' : `  (${info})`}`) }
const api = (p, o = {}) => fetch(BASE + p, { ...o, headers: { ...(o.cookie ? { cookie: o.cookie } : {}), ...(o.json ? { 'content-type': 'application/json' } : {}) }, body: o.json ? JSON.stringify(o.json) : o.body, method: o.method ?? (o.json || o.body ? 'POST' : 'GET') })
const login = async (p, body) => { const r = await api(p, { json: body }); if (r.status !== 200) throw new Error(`${p} ${r.status} ${await r.text()}`); return r.headers.getSetCookie().map((c) => c.split(';')[0]).join('; ') }
const role = (r, email = `e2e-${r}@example.com`) => login('/api/auth/login', { email, password, role: r, conference: slug })
const apps = () => dc('ps', '-q', 'app').split(/\s+/)
const raw = (...a) => execFileSync(docker, a, { env, encoding: 'utf8' }).trim()
const healthy = async (s = 60) => { for (let i = 0; i < s; i++) { if ((await api('/api/health').catch(() => ({}))).status === 200) return true; await sleep(1000) } return false }

if ((await fetch(`${BASE}/api/conferences/${slug}`).catch(() => ({}))).status !== 200) { console.log(`Refusing: ${BASE} is not the test copy.`); process.exit(2) }
flush()
const conf = (await (await api(`/api/conferences/${slug}`)).json()).conference.id, c = `/api/conferences/${conf}`
const convenor = await role('convenor'), author = await role('author')
const served = {}; for (let i = 0; i < 60; i++) { const r = await api('/api/auth/session', { cookie: author }); const b = await r.json(); const k = r.headers.get('x-served-by') ?? 'unknown'; served[k] = (served[k] ?? 0) + (b.user ? 1 : 0) }
check('requests reach every copy, and one sign-in works on all of them', Object.keys(served).length === apps().length && Object.values(served).reduce((a, b) => a + b) === 60, JSON.stringify(served))

// Shared rate limit: 20 sign-in attempts per address in 15 minutes, whichever copy answers.
flush(); const statuses = []; for (let i = 0; i < 24; i++) statuses.push((await api('/api/auth/login', { json: { email: `nobody${i}@example.com`, password: 'x', role: 'author', conference: slug } })).status)
check('sign-in limit is shared: attempt 21 is refused', statuses.slice(0, 20).every((s) => s !== 429) && statuses.slice(20).every((s) => s === 429), `first 429 at attempt ${statuses.indexOf(429) + 1}`); flush()

// Files
const track = (await (await api(`${c}/author-form`, { cookie: author })).json()).tracks?.[0]?.id ?? (await (await api(`${c}/tracks`, { cookie: convenor, json: { name: 'Scale track' } })).json()).id
const draft = async (t) => (await (await api(`${c}/submissions`, { cookie: author, json: { track_id: track, title: t, abstract: 'Synthetic abstract.' } })).json()).id
// Submissions need an open window and a conference that has not ended; the synthetic conference's dates are fixed at
// seeding time, so keep them current (test copy only) before the draft is created.
sql(`UPDATE conferences SET end_date = GREATEST(end_date, CURDATE() + INTERVAL 30 DAY) WHERE id='${conf}'; DELETE FROM conference_deadlines WHERE conference_id='${conf}' AND deadline_type='abstract_submission'; INSERT INTO conference_deadlines (conference_id,deadline_type,opens_at,closes_at) VALUES ('${conf}','abstract_submission',DATE_SUB(NOW(3),INTERVAL 1 DAY),DATE_ADD(NOW(3),INTERVAL 30 DAY))`)
const paper = await draft('Scale paper')
const pdf = (kb) => Buffer.concat([Buffer.from('%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 612 792]>>endobj\n'), Buffer.from(`%${'x'.repeat(98)}\n`.repeat(kb * 10)), Buffer.from('trailer<</Root 1 0 R>>\n%%EOF\n')])
const upload = async (id, kb, name = 'paper.pdf', type = 'application/pdf', bytes = pdf(kb)) => { const f = new FormData(); f.append('file', new Blob([bytes], { type }), name); return api(`/api/submissions/${id}/files/abstract`, { cookie: author, body: f, method: 'POST' }) }
const up = await upload(paper, 19 * 1024), upBody = await up.json()
check('a 19 MB paper uploads', up.status === 201, up.status === 201 ? '' : JSON.stringify(upBody))
const fileUrl = `/api/submissions/${paper}/files/${upBody.id}/download`, downloads = new Set()
for (let i = 0; i < 12; i++) { const r = await api(fileUrl, { cookie: author }); const n = (await r.arrayBuffer()).byteLength; if (r.status === 200 && n > 1000) downloads.add(r.headers.get('x-served-by')) }
check('every copy can read the uploaded file', downloads.size === apps().length, `${downloads.size} copies`)
check('the file is private', (await api(fileUrl)).status === 401)
const anon = dc('exec', '-T', 'gateway', 'sh', '-c', 'wget -S -qO- http://storage:7070/cms-files 2>&1 | head -1')
check('file storage refuses unsigned requests', /403/.test(anon), anon)
check('a disguised file is refused', (await upload(paper, 0, 'x.pdf', 'application/pdf', Buffer.from('<?php echo 1;'))).status === 400)
const many = await Promise.all([1, 2, 3, 4].map(() => upload(paper, 20))), versions = (await Promise.all(many.map((r) => r.json()))).map((b) => b.version)
check('4 simultaneous uploads get 4 different versions', many.every((r) => r.status === 201) && new Set(versions).size === 4, versions.join(','))

// Concurrent writes
const cat = (await (await api(`${c}/registration-categories/public`)).json()).categories?.[0]?.id
const regs = await Promise.all(Array.from({ length: 10 }, () => api(`${c}/register`, { cookie: author, json: { category_id: cat } })))
check('10 simultaneous registrations by one person create one', sql(`SELECT COUNT(*) FROM registrations r JOIN users u ON u.id=r.user_id WHERE u.email='e2e-author@example.com' AND r.status<>'cancelled'`) === '1' && regs.every((r) => r.status < 500), regs.map((r) => r.status).join(','))

// Two schedulers at the same moment
const title = `Scale notice ${Date.now()}`
await api(`${c}/announcements`, { cookie: convenor, json: { title, body: 'Synthetic notice.', audience: ['authors'], status: 'scheduled', publish_at: new Date(Date.now() + 864e5).toISOString() } })
sql(`UPDATE announcements SET publish_at=DATE_SUB(NOW(3),INTERVAL 1 MINUTE) WHERE title='${title}'`)
const ids = apps(), ran = await Promise.all([0, 1, 2].map((i) => new Promise((r) => execFile(docker, ['exec', ids[i % ids.length], 'php', 'artisan', 'schedule:run'], { env }, (e, out) => r(/announcement-publisher.*DONE/.test(out))))))
check('three schedulers at once publish a notice only once', sql(`SELECT COUNT(*) FROM audit_logs a JOIN announcements n ON n.id=a.entity_id WHERE n.title='${title}' AND a.action='announcement.publish_scheduled'`) === '1' && ran.every(Boolean), `${ran.filter(Boolean).length} ran`)

// Email: several workers, one delivery each, nothing leaves this computer
const stamp = Date.now(); sql('DELETE FROM email_logs'); sql(`INSERT INTO email_logs (recipient_email,template_key,subject,template_data) SELECT CONCAT('mail-${stamp}-',n,'@example.com'),'account_created','Queue test','{}' FROM (WITH RECURSIVE s AS (SELECT 1 n UNION ALL SELECT n+1 FROM s WHERE n<60) SELECT n FROM s) x`)
dc('up', '-d', '--no-build', '--no-recreate', '--scale', 'worker=3', 'worker')
for (let i = 0; i < 60 && sql(`SELECT COUNT(*) FROM email_logs WHERE recipient_email LIKE 'mail-${stamp}-%' AND status<>'sent'`) !== '0'; i++) await sleep(1000)
const caught = (await (await fetch(`${MAIL}/api/v1/search?query=${encodeURIComponent(`to:"mail-${stamp}"`)}&limit=200`)).json()).messages ?? []
const to = caught.map((m) => m.To[0].Address)
check('60 queued emails, 3 workers: each caught exactly once', to.length === 60 && new Set(to).size === 60, `${to.length} caught, ${new Set(to).size} different`)
dc('up', '-d', '--no-build', '--no-recreate', '--scale', 'worker=1', 'worker')
// Daily allowance (300): put 290 messages in today's history, queue 30 more.
sql(`DELETE FROM email_logs; INSERT INTO email_logs (recipient_email,template_key,subject,template_data,status,sent_at) SELECT 'old@example.com','account_created','Sent earlier','{}','sent',NOW(3) FROM (WITH RECURSIVE s AS (SELECT 1 n UNION ALL SELECT n+1 FROM s WHERE n<290) SELECT n FROM s) x; INSERT INTO email_logs (recipient_email,template_key,subject,template_data) SELECT 'quota@example.com','account_created','Quota test','{}' FROM (WITH RECURSIVE s AS (SELECT 1 n UNION ALL SELECT n+1 FROM s WHERE n<60) SELECT n FROM s) x`)
const w = apps(); await Promise.all([0, 1, 2, 3].map((i) => new Promise((r) => execFile(docker, ['exec', w[i % w.length], 'php', 'artisan', 'emails:work', '--once'], { env }, r))))
const sentToday = sql(`SELECT COUNT(*) FROM email_logs WHERE status='sent'`)
check('4 workers at once stay within the daily email allowance', sentToday === '300', `${sentToday} of 300`); sql('DELETE FROM email_logs')
const egress = dc('exec', '-T', 'app', 'php', '-r', "echo @fsockopen('api.brevo.com', 443, $e, $s, 4) ? 'open' : 'closed';")
check('application containers cannot reach the internet or Brevo', egress === 'closed', egress)
check('no Brevo key in any container', !dc('ps', '-aq').split(/\s+/).some((id) => /BREVO_API_KEY=[^"]|xkeysib/.test(raw('inspect', id))))
const ports = raw('ps', '--filter', 'label=com.docker.compose.project=cms-scalable', '--format', '{{.Ports}}')
const published = [...ports.matchAll(/([0-9.]+|\[[0-9a-f:]*\]):(\d+)->/g)].map((m) => `${m[1]}:${m[2]}`)
check('only loopback ports are published (127.0.0.1 and ::1)', published.length > 0 && published.every((p) => /^(127\.0\.0\.1|\[::1\]):/.test(p)), published.join(' '))

// Failures
async function during(action, seconds) {
  const result = { ok: 0, bad: 0 }; let stop = false
  const load = Promise.all([1, 2, 3].map(async () => { while (!stop) { const r = await api('/api/auth/session', { cookie: author }).catch(() => ({ status: 0 })); result[r.status === 200 ? 'ok' : 'bad']++; await sleep(40) } }))
  await sleep(500); await action(); await sleep(seconds * 1000); stop = true; await load; return result
}
if (apps().length > 1) {
  let r = await during(async () => { raw('kill', apps()[0]) }, 6); check('one copy is killed: people notice nothing', r.bad === 0, `${r.ok} ok, ${r.bad} failed`)
  raw('start', apps()[0] ?? dc('ps', '-aq', 'app').split(/\s+/)[0]); dc('up', '-d', '--no-build', 'app'); await sleep(8000)
  r = await during(async () => { await dcAsync('restart', '-t', '20', 'app') }, 4); console.log(`info  restarting every copy at the same time: ${r.ok} ok, ${r.bad} failed`)
}
await healthy()
let r = await during(async () => { dc('stop', '-t', '1', 'redis') }, 4); check('Redis stops: the site keeps working', r.bad === 0, `${r.ok} ok, ${r.bad} failed`)
const local = []; for (let i = 0; i < 20 * apps().length + 6; i++) local.push((await api('/api/auth/login', { json: { email: `nobody${i}@example.com`, password: 'x', role: 'author', conference: slug } })).status)
check('Redis stops: sign-in attempts are still limited', local.includes(429) && !local.includes(500), `first 429 at attempt ${local.indexOf(429) + 1}`)
dc('start', 'redis'); await sleep(7000); flush()
dc('stop', '-t', '20', 'mysql'); const down = await api('/api/health'); const sess = await api('/api/auth/session', { cookie: author })
check('database stops: clear error, nobody is let in', down.status === 503 && sess.status >= 500 && !/SQLSTATE|password/i.test(await sess.text()), `health ${down.status}, session ${sess.status}`)
const t0 = Date.now(); dc('start', 'mysql'); check('database returns: the site recovers by itself', await healthy(90), `${Math.round((Date.now() - t0) / 1000)} s`)
check('the sign-in survived all of it', (await (await api('/api/auth/session', { cookie: author })).json()).user?.email === 'e2e-author@example.com')
dc('restart', 'gateway'); check('load balancer restarts', await healthy(30))
console.log(failed ? `\n${failed} FAILED` : '\nAll checks passed'); process.exit(failed ? 1 : 0)
