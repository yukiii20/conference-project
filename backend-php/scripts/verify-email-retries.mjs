// Differential retry-route verifier. Seeds only synthetic email_logs rows and refuses every DB
// except conference_cms_php_test under cms_php_test. Both application email modes must be console.
import fs from 'node:fs'
import path from 'node:path'
import { createRequire } from 'node:module'
import { fileURLToPath } from 'node:url'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..')
const phpDir = path.join(root, 'backend-php')
const serverDir = path.join(root, 'server')
const require = createRequire(path.join(serverDir, 'package.json'))
const mysql = require('mysql2/promise')
function readEnv(file) {
  if (!fs.existsSync(file)) return {}
  return Object.fromEntries(fs.readFileSync(file, 'utf8').split(/\r?\n/).filter((line) => /^\w+=/.test(line)).map((line) => {
    const i = line.indexOf('=')
    return [line.slice(0, i), line.slice(i + 1).replace(/^['"]|['"]$/g, '')]
  }))
}
const phpEnv = readEnv(path.join(phpDir, '.env'))
const nodeEnv = readEnv(path.join(serverDir, '.env'))
if (phpEnv.DB_NAME !== 'conference_cms_php_test' || phpEnv.DB_USER !== 'cms_php_test'
  || !['127.0.0.1', 'localhost'].includes(phpEnv.DB_HOST)) throw new Error('Refusing non-test database.')
if ((process.env.EMAIL_MODE ?? phpEnv.EMAIL_MODE ?? 'console') !== 'console'
  || (process.env.EMAIL_MODE ?? nodeEnv.EMAIL_MODE ?? 'console') !== 'console') throw new Error('Refusing retry verification unless email delivery is in console mode.')

const db = await mysql.createConnection({ host: phpEnv.DB_HOST, port: Number(phpEnv.DB_PORT || 3306), user: phpEnv.DB_USER,
  password: phpEnv.DB_PASSWORD, database: phpEnv.DB_NAME, timezone: 'Z' })
const nodeBase = process.env.NODE_BASE ?? 'http://localhost:4100'
const phpBase = process.env.PHP_BASE ?? 'http://127.0.0.1:4200'
const phpConcurrencyBases = (process.env.PHP_CONCURRENT_BASES ?? '').split(',').map((value) => value.trim()).filter(Boolean)
const password = 'Str0ng!Pass1'
const marker = `emailretry${Date.now().toString(36)}`
const requests = { node: [], php: [] }
const requireThat = (ok, message) => { if (!ok) throw new Error(message) }

async function login(base, endpoint, payload) {
  const response = await fetch(base + endpoint, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify(payload) })
  requireThat(response.status === 200, 'Synthetic account login failed.')
  const cookie = response.headers.getSetCookie().map((value) => value.split(';')[0]).join('; ')
  requireThat(cookie.length > 0, 'Expected a server-side session cookie.')
  return cookie
}

async function send(base, cookie, route) {
  const response = await fetch(base + route, { method: 'POST', headers: { cookie } })
  const text = await response.text()
  let body
  try { body = JSON.parse(text) } catch { body = text }
  return { status: response.status, body }
}

function sameResponse(a, b, label, status = 200) {
  requireThat(a.status === status && b.status === status, `${label} expected HTTP ${status}; got Node ${a.status}, PHP ${b.status}.`)
  requireThat(JSON.stringify(a.body) === JSON.stringify(b.body), `${label} response bodies differ.`)
}

try {
  const [[identity]] = await db.query('SELECT DATABASE() AS db')
  const [grantRows] = await db.query('SHOW GRANTS FOR CURRENT_USER()')
  const grants = grantRows.map((row) => Object.values(row)[0]).join('\n')
  requireThat(identity.db === 'conference_cms_php_test' && (grants.match(/GRANT /g) ?? []).length === 2
    && grants.includes('`conference_cms_php_test`.*'), 'Restricted test database grants do not match the required boundary.')
  const [[conference]] = await db.query("SELECT id FROM conferences WHERE slug='e2e-conf' LIMIT 1")
  const [[admin]] = await db.query("SELECT id FROM users WHERE email='e2e-admin@example.com' LIMIT 1")
  const [[convenor]] = await db.query("SELECT id FROM users WHERE email='e2e-convenor@example.com' LIMIT 1")
  const [[author]] = await db.query("SELECT id FROM users WHERE email='e2e-author@example.com' LIMIT 1")
  requireThat(conference?.id && admin?.id && convenor?.id && author?.id, 'Required synthetic fixture accounts/conference are unavailable.')

  const [existingOverride] = await db.query('SELECT id FROM email_templates WHERE conference_id=? AND template_key=?', [conference.id, 'account_created'])
  requireThat(existingOverride.length === 0, 'Email Templates test override must be absent before retry verification.')
  const nodeAdmin = await login(nodeBase, '/api/auth/admin-login', { email: 'e2e-admin@example.com', password })
  const phpAdmin = await login(phpBase, '/api/auth/admin-login', { email: 'e2e-admin@example.com', password })
  const nodeConvenor = await login(nodeBase, '/api/auth/login', { email: 'e2e-convenor@example.com', password, role: 'convenor', conference: 'e2e-conf' })
  const phpConvenor = await login(phpBase, '/api/auth/login', { email: 'e2e-convenor@example.com', password, role: 'convenor', conference: 'e2e-conf' })
  const nodeAuthor = await login(nodeBase, '/api/auth/login', { email: 'e2e-author@example.com', password, role: 'author', conference: 'e2e-conf' })
  const phpAuthor = await login(phpBase, '/api/auth/login', { email: 'e2e-author@example.com', password, role: 'author', conference: 'e2e-conf' })

  const cases = [
    { name: 'admin', scope: 'admin', nodeCookie: nodeAdmin, phpCookie: phpAdmin, conferenceId: conference.id, concurrent: false },
    { name: 'conference', scope: 'conference', nodeCookie: nodeConvenor, phpCookie: phpConvenor, conferenceId: conference.id, concurrent: false },
    { name: 'admin-concurrent', scope: 'admin', nodeCookie: nodeAdmin, phpCookie: phpAdmin, conferenceId: conference.id, concurrent: true },
  ]
  for (const item of cases) {
    const rows = {}
    for (const backend of ['node', 'php']) {
      const recipient = `retry-${backend}-${item.name}-${marker}@example.invalid`
      const [result] = await db.query("INSERT INTO email_logs (conference_id,user_id,recipient_email,template_key,subject,template_data,status,error_message,attempts) VALUES (?,?,?,?,?,JSON_OBJECT(),'failed','Synthetic retry verifier failure',1)",
        [item.conferenceId, item.name === 'admin' ? admin.id : convenor.id, recipient, 'retry_contract', `Synthetic retry ${item.name}`])
      rows[backend] = Number(result.insertId)
    }
    const routeFor = (id) => item.scope === 'admin'
      ? `/api/admin/email-log/${id}/retry`
      : `/api/conferences/${item.conferenceId}/email-log/${id}/retry`
    const calls = async (backend) => {
      const base = backend === 'node' ? nodeBase : phpBase
      const cookie = backend === 'node' ? item.nodeCookie : item.phpCookie
      const route = routeFor(rows[backend])
      if (item.concurrent && backend === 'php' && phpConcurrencyBases.length >= 2) {
        return Promise.all(phpConcurrencyBases.slice(0, 2).map((workerBase) => send(workerBase, cookie, route)))
      }
      if (item.concurrent) return Promise.all([send(base, cookie, route), send(base, cookie, route)])
      return [await send(base, cookie, route)]
    }
    const [nodeResults, phpResults] = await Promise.all([calls('node'), calls('php')])
    requireThat(JSON.stringify(nodeResults.map((x) => x.status).sort()) === JSON.stringify(phpResults.map((x) => x.status).sort()), `${item.name} Node/PHP retry statuses differ: Node ${JSON.stringify(nodeResults.map((x) => x.status))}, PHP ${JSON.stringify(phpResults.map((x) => x.status))}.`)
    const canonicalResults = (results) => results.map((x) => ({ status: x.status, body: x.body })).sort((a, b) => a.status - b.status)
    requireThat(JSON.stringify(canonicalResults(nodeResults)) === JSON.stringify(canonicalResults(phpResults)), `${item.name} Node/PHP retry response bodies differ.`)
    for (const result of [...nodeResults, ...phpResults]) requireThat([200, item.concurrent ? 409 : 200].includes(result.status), `${item.name} retry returned an unexpected status.`)
    requireThat(nodeResults.some((x) => x.status === 200), `${item.name} retry did not produce a successful retry.`)
    if (!item.concurrent) sameResponse(nodeResults[0], phpResults[0], `${item.name} retry`)

    for (const backend of ['node', 'php']) {
      const id = rows[backend]
      const [[state]] = await db.query('SELECT status,attempts,conference_id,recipient_email FROM email_logs WHERE id=?', [id])
      const [auditRows] = await db.query("SELECT action,entity_type,entity_id,actor_user_id,conference_id,JSON_UNQUOTE(JSON_EXTRACT(new_values,'$.recipient_email')) AS recipient FROM audit_logs WHERE entity_type='email_log' AND entity_id=? AND action='email.retry' ORDER BY id", [String(id)])
      requireThat(state?.status === 'queued' && Number(state.attempts) === 1 && state.conference_id === conference.id
        && state.recipient_email === `retry-${backend}-${item.name}-${marker}@example.invalid`, `${item.name} retry database state mismatch.`)
      const successful = backend === 'node' ? nodeResults.filter((x) => x.status === 200).length : phpResults.filter((x) => x.status === 200).length
      requireThat(auditRows.length === successful && auditRows.every((a) => a.action === 'email.retry'
        && a.entity_type === 'email_log' && a.entity_id === String(id) && a.actor_user_id === (item.scope === 'admin' ? admin.id : convenor.id)
        && a.conference_id === conference.id && a.recipient === state.recipient_email), `${item.name} retry audit mismatch.`)
      const afterQueued = await send(backend === 'node' ? nodeBase : phpBase,
        backend === 'node' ? item.nodeCookie : item.phpCookie, routeFor(id))
      requireThat(afterQueued.status === 409 && afterQueued.body?.error?.message === 'Only a failed email can be retried.', `${item.name} queued-only retry rejection mismatch.`)
    }
    requests.node.push(item.name)
  }

  const notFoundNode = await send(nodeBase, nodeAdmin, '/api/admin/email-log/9223372036854770000/retry')
  const notFoundPhp = await send(phpBase, phpAdmin, '/api/admin/email-log/9223372036854770000/retry')
  sameResponse(notFoundNode, notFoundPhp, 'unknown retry id', 404)

  const [forbiddenRows] = await db.query("INSERT INTO email_logs (conference_id,user_id,recipient_email,template_key,subject,template_data,status,error_message,attempts) VALUES (?,?,?,?,?,JSON_OBJECT(),'failed','Synthetic retry verifier failure',1)",
    [conference.id, author.id, `retry-denied-${marker}@example.invalid`, 'retry_contract', 'Synthetic unauthorized retry'])
  const forbiddenId = Number(forbiddenRows.insertId)
  const forbiddenCases = [
    [nodeBase, nodeAuthor, phpBase, phpAuthor, `/api/admin/email-log/${forbiddenId}/retry`, 'non-admin platform route'],
    [nodeBase, nodeAuthor, phpBase, phpAuthor, `/api/conferences/${conference.id}/email-log/${forbiddenId}/retry`, 'conference permission route'],
  ]
  for (const [nodeUrl, nodeCookie, phpUrl, phpCookie, retryPath, label] of forbiddenCases) {
    const [n, p] = await Promise.all([send(nodeUrl, nodeCookie, retryPath), send(phpUrl, phpCookie, retryPath)])
    sameResponse(n, p, label, 403)
  }
  for (const retryPath of [`/api/admin/email-log/${forbiddenId}/retry`, `/api/conferences/${conference.id}/email-log/${forbiddenId}/retry`]) {
    const [n, p] = await Promise.all([send(nodeBase, '', retryPath), send(phpBase, '', retryPath)])
    sameResponse(n, p, 'unauthenticated retry', 401)
  }
  const [[forbiddenState]] = await db.query('SELECT status FROM email_logs WHERE id=?', [forbiddenId])
  const [[forbiddenAuditCount]] = await db.query("SELECT COUNT(*) AS n FROM audit_logs WHERE entity_type='email_log' AND entity_id=? AND action='email.retry'", [String(forbiddenId)])
  requireThat(forbiddenState.status === 'failed' && Number(forbiddenAuditCount.n) === 0, 'Unauthorized retry changed status or wrote audit.')

  const [unscopedRows] = await db.query("INSERT INTO email_logs (conference_id,user_id,recipient_email,template_key,subject,template_data,status,error_message,attempts) VALUES (NULL,?,?,?,?,JSON_OBJECT(),'failed','Synthetic retry verifier failure',1)",
    [convenor.id, `retry-unscoped-${marker}@example.invalid`, 'retry_contract', 'Synthetic unscoped retry'])
  const unscopedId = Number(unscopedRows.insertId)
  const route = `/api/conferences/${conference.id}/email-log/${unscopedId}/retry`
  const [unscopedNode, unscopedPhp] = await Promise.all([send(nodeBase, nodeConvenor, route), send(phpBase, phpConvenor, route)])
  sameResponse(unscopedNode, unscopedPhp, 'cross-conference log scoping', 404)
  const [[unscopedState]] = await db.query('SELECT status FROM email_logs WHERE id=?', [unscopedId])
  requireThat(unscopedState.status === 'failed', 'Cross-conference retry changed an unscoped email row.')

  const expectedSteps = [
    ['admin', '/api/admin/email-log/{id}/retry'],
    ['conference', '/api/conferences/:id/email-log/:logId/retry'],
    ['admin-concurrent', 'two concurrent POST requests per backend'],
    ['cross-conference log scoping', 'unscoped log returns 404'],
    ['authorization', 'unauthorized callers cannot mutate failed rows'],
  ]
  console.log(`Email retry differential verification passed: ${expectedSteps.length} route/security cases; Node and PHP responses, queue transitions, actor-scoped audit rows, failed-only conflicts, and concurrency matched. Synthetic marker: ${marker}.`)
} finally {
  await db.end()
}
