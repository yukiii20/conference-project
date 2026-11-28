// Isolated PHP-only write/reset verification. Uses the synthetic e2e-conf and refuses every DB
// except conference_cms_php_test under the restricted cms_php_test principal.
import fs from 'node:fs'
import path from 'node:path'
import { createRequire } from 'node:module'
import { fileURLToPath } from 'node:url'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..')
const phpDir = path.join(root, 'backend-php')
const require = createRequire(path.join(root, 'server/package.json'))
const mysql = require('mysql2/promise')
const env = Object.fromEntries(fs.readFileSync(path.join(phpDir, '.env'), 'utf8').split(/\r?\n/)
  .filter((line) => /^\w+=/.test(line)).map((line) => {
    const i = line.indexOf('=')
    return [line.slice(0, i), line.slice(i + 1).replace(/^['"]|['"]$/g, '')]
  }))
if (env.DB_NAME !== 'conference_cms_php_test' || env.DB_USER !== 'cms_php_test'
  || !['127.0.0.1', 'localhost'].includes(env.DB_HOST)) throw new Error('Refusing non-test database.')

const db = await mysql.createConnection({ host: env.DB_HOST, port: Number(env.DB_PORT || 3306), user: env.DB_USER,
  password: env.DB_PASSWORD, database: env.DB_NAME, timezone: 'Z' })
let hasOverride = false
let cookie = ''
let conferenceId = ''
let actorId = ''
const key = 'account_created'
const subject = `Synthetic email template effect ${Date.now()}`
const endpoint = process.env.PHP_BASE ?? 'http://127.0.0.1:4200'
const request = async (route, options = {}) => {
  const response = await fetch(endpoint + route, { ...options, headers: { ...(cookie ? { cookie } : {}), ...(options.headers ?? {}) } })
  const text = await response.text()
  let body
  try { body = JSON.parse(text) } catch { body = text }
  return { status: response.status, body, response }
}
const requireStatus = (actual, expected, label) => {
  if (actual !== expected) throw new Error(`${label} returned ${actual}, expected ${expected}.`)
}

try {
  const [[identity]] = await db.query('SELECT DATABASE() AS db')
  const [grants] = await db.query('SHOW GRANTS FOR CURRENT_USER()')
  const grantText = grants.map((row) => Object.values(row)[0]).join('\n')
  if (identity.db !== 'conference_cms_php_test' || (grantText.match(/GRANT /g) ?? []).length !== 2
    || !grantText.includes('`conference_cms_php_test`.*')) throw new Error('Restricted test database grant check failed.')

  const login = await request('/api/auth/login', { method: 'POST', headers: { 'content-type': 'application/json' },
    body: JSON.stringify({ email: 'e2e-convenor@example.com', password: 'Str0ng!Pass1', role: 'convenor', conference: 'e2e-conf' }) })
  requireStatus(login.status, 200, 'PHP synthetic convenor login')
  cookie = login.response.headers.getSetCookie().map((value) => value.split(';')[0]).join('; ')
  const conference = await request('/api/conferences/e2e-conf')
  requireStatus(conference.status, 200, 'PHP synthetic conference lookup')
  conferenceId = conference.body.conference.id
  actorId = login.body.user.id

  const [existing] = await db.query('SELECT id FROM email_templates WHERE conference_id=? AND template_key=?', [conferenceId, key])
  if (existing.length) throw new Error('Refusing to overwrite a pre-existing synthetic email-template override.')
  const saveAuditBefore = Number((await db.query("SELECT COUNT(*) AS n FROM audit_logs WHERE actor_user_id=? AND conference_id=? AND action='email_template.save' AND entity_id=?", [actorId, conferenceId, key]))[0][0].n)
  const resetAuditBefore = Number((await db.query("SELECT COUNT(*) AS n FROM audit_logs WHERE actor_user_id=? AND conference_id=? AND action='email_template.reset' AND entity_id=?", [actorId, conferenceId, key]))[0][0].n)

  const route = `/api/conferences/${conferenceId}/email-templates/${key}`
  const saved = await request(route, { method: 'POST', headers: { 'content-type': 'application/json' },
    body: JSON.stringify({ subject, body_html: ' <p>Hello {{full_name}} <strong>reader</strong></p><script>bad()</script><a href="javascript:alert(1)">unsafe</a> ' }) })
  requireStatus(saved.status, 200, 'PHP template save')
  hasOverride = true
  const [rows] = await db.query('SELECT subject, body_html FROM email_templates WHERE conference_id=? AND template_key=?', [conferenceId, key])
  if (rows.length !== 1 || rows[0].subject !== subject
    || rows[0].body_html !== '<p>Hello {{full_name}} <strong>reader</strong></p><a>unsafe</a>') throw new Error('Sanitized template row did not match expected content.')
  const [saveAuditAfter] = await db.query("SELECT COUNT(*) AS n FROM audit_logs WHERE actor_user_id=? AND conference_id=? AND action='email_template.save' AND entity_id=?", [actorId, conferenceId, key])
  if (Number(saveAuditAfter[0].n) !== saveAuditBefore + 1) throw new Error('Template save did not create exactly one audit row.')

  const reset = await request(route + '/reset', { method: 'POST' })
  requireStatus(reset.status, 200, 'PHP template reset')
  const [remaining] = await db.query('SELECT id FROM email_templates WHERE conference_id=? AND template_key=?', [conferenceId, key])
  const [resetAuditAfter] = await db.query("SELECT COUNT(*) AS n FROM audit_logs WHERE actor_user_id=? AND conference_id=? AND action='email_template.reset' AND entity_id=?", [actorId, conferenceId, key])
  if (remaining.length !== 0 || Number(resetAuditAfter[0].n) !== resetAuditBefore + 1) throw new Error('Template reset did not remove the override and create exactly one audit row.')
  hasOverride = false
  const noop = await request(route + '/reset', { method: 'POST' })
  requireStatus(noop.status, 200, 'PHP template no-op reset')
  const [resetAuditFinal] = await db.query("SELECT COUNT(*) AS n FROM audit_logs WHERE actor_user_id=? AND conference_id=? AND action='email_template.reset' AND entity_id=?", [actorId, conferenceId, key])
  if (Number(resetAuditFinal[0].n) !== resetAuditBefore + 1) throw new Error('No-op reset unexpectedly wrote another audit row.')
  console.log('PHP email-template effects passed: scoped sanitized upsert, one save audit, scoped deletion, one reset audit, idempotent no-op reset.')
} finally {
  if (hasOverride && conferenceId && cookie) {
    await request(`/api/conferences/${conferenceId}/email-templates/${key}/reset`, { method: 'POST' }).catch(() => {})
  }
  await db.end()
}
