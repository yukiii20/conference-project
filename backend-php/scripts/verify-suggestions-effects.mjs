import fs from 'node:fs'
import path from 'node:path'
import { createRequire } from 'node:module'
import { fileURLToPath } from 'node:url'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..')
const env = Object.fromEntries(fs.readFileSync(path.join(root, 'backend-php/.env'), 'utf8').split(/\r?\n/)
  .filter((line) => /^\w+=/.test(line)).map((line) => { const i = line.indexOf('='); return [line.slice(0, i), line.slice(i + 1).replace(/^["']|["']$/g, '')] }))
if (env.DB_NAME !== 'conference_cms_php_test' || env.DB_USER !== 'cms_php_test' || !['127.0.0.1', 'localhost'].includes(env.DB_HOST)) throw new Error('Refusing non-approved database.')
const marker = process.argv[2]
if (!marker || !/^[a-z0-9_-]{6,60}$/i.test(marker)) throw new Error('Provide the STAMP used for the isolated contract scenario.')
const mysql = createRequire(path.join(root, 'server/package.json'))('mysql2/promise')
const db = await mysql.createConnection({ host: env.DB_HOST, port: Number(env.DB_PORT || 3306), user: env.DB_USER, password: env.DB_PASSWORD, database: env.DB_NAME, timezone: 'Z' })
try {
  const [[identity]] = await db.query('SELECT DATABASE() AS db')
  const [grantRows] = await db.query('SHOW GRANTS FOR CURRENT_USER()')
  const grants = grantRows.map((row) => Object.values(row)[0]).join('\n')
  if (identity.db !== 'conference_cms_php_test' || (grants.match(/GRANT /g) ?? []).length !== 2 || !grants.includes('`conference_cms_php_test`.*')) throw new Error('Restricted test DB grant check failed.')
  const [digests] = await db.query("SELECT status,template_data,queued_at FROM email_logs WHERE template_key='new_suggestion' AND queued_at>=UTC_TIMESTAMP()-INTERVAL 15 MINUTE ORDER BY queued_at DESC")
  if (digests.length !== 1 || digests[0].status !== 'queued' || Number(digests[0].template_data?.count) !== 2) throw new Error('Expected one queued digest covering the Node and PHP synthetic suggestions in the shared test database.')
  const [[admin]] = await db.query("SELECT id FROM users WHERE email='e2e-admin@example.com' AND status='active' LIMIT 1")
  if (!admin) throw new Error('Synthetic admin fixture unavailable.')
  for (const prefix of ['zn', 'zp']) {
    const [rows] = await db.query('SELECT id FROM suggestions WHERE message=?', [`Contract suggestion ${prefix}${marker}0 contains safe text.`])
    if (rows.length !== 0) throw new Error(`${prefix} deleted synthetic suggestion remains in the database.`)
    const [deleteAudits] = await db.query("SELECT entity_id,actor_user_id,action FROM audit_logs WHERE entity_type='suggestions' AND action='suggestion.delete' AND user_agent=?", [`migration-suggestions-delete-${prefix}${marker}0`])
    if (deleteAudits.length !== 1 || deleteAudits[0].action !== 'suggestion.delete') throw new Error(`${prefix} expected one scoped delete audit record.`)
    const [readUpdateAudits] = await db.query("SELECT action,actor_user_id,old_values,new_values FROM audit_logs WHERE entity_type='suggestions' AND entity_id=? ORDER BY occurred_at,id", [deleteAudits[0].entity_id])
    if (JSON.stringify(readUpdateAudits.map((x) => x.action)) !== JSON.stringify(['suggestion.read','suggestion.update','suggestion.delete'])||readUpdateAudits.some((x)=>x.actor_user_id!==admin.id)||deleteAudits[0].actor_user_id!==admin.id||readUpdateAudits[0].new_values?.status!=='read'||readUpdateAudits[1].new_values?.status!=='resolved'||readUpdateAudits[1].new_values?.admin_note!=='Reviewed') throw new Error(`${prefix} read/update/delete audit data or actor attribution differs.`)
    const [bots] = await db.query('SELECT id FROM suggestions WHERE message LIKE ?', [`%Ignored honeypot ${prefix}${marker}0%`])
    if (bots.length) throw new Error(`${prefix} honeypot submission persisted.`)
    console.log(`${prefix}: sanitized suggestion, deletion/audit, honeypot non-persistence and shared one-email digest verified`)
  }
} finally { await db.end() }
