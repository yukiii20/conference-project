import fs from 'node:fs'
import path from 'node:path'
import { createRequire } from 'node:module'
import { fileURLToPath } from 'node:url'

const here = path.dirname(fileURLToPath(import.meta.url))
const root = path.resolve(here, '../..')
const require = createRequire(path.join(root, 'server/package.json'))
const mysql = require('mysql2/promise')
const env = require('dotenv').parse(fs.readFileSync(path.join(root, 'backend-php/.env')))
const [nodeMarker, phpMarker] = process.argv.slice(2)
if (![nodeMarker, phpMarker].every((x) => /^zn[a-z0-9]{4,24}$|^zp[a-z0-9]{4,24}$/.test(x ?? '')) || !nodeMarker.startsWith('zn') || !phpMarker.startsWith('zp')) {
  throw new Error('Pass the paired Node and PHP synthetic conference markers.')
}
if (env.DB_NAME !== 'conference_cms_php_test' || env.DB_USER !== 'cms_php_test' || !['127.0.0.1', 'localhost'].includes(env.DB_HOST)) {
  throw new Error('Refusing database verification outside conference_cms_php_test as cms_php_test.')
}
const db = await mysql.createConnection({ host: env.DB_HOST, port: Number(env.DB_PORT || 3306), user: env.DB_USER, password: env.DB_PASSWORD, database: env.DB_NAME })
const [[identity]] = await db.query('SELECT DATABASE() AS db')
const [grants] = await db.query('SHOW GRANTS FOR CURRENT_USER()')
if (identity.db !== 'conference_cms_php_test' || grants.length !== 2 || !Object.values(grants[1] ?? {})[0]?.includes('`conference_cms_php_test`.*')) {
  await db.end()
  throw new Error('Refusing verification because the connected identity/grants are not isolated.')
}

const result = []
for (const [backend, marker] of [['node', nodeMarker], ['php', phpMarker]]) {
  const slug = `notif-${marker}-open`
  const [[row]] = await db.query(`
    SELECT c.code, rec.id AS recipient_id, issuer.id AS issuer_id, cc.current_value,
      cert.id, cert.certificate_number, cert.file_path, cert.status, cert.template_id,
      COUNT(DISTINCT a.id) AS issue_audits,
      COUNT(DISTINCT n.id) AS notifications,
      COUNT(DISTINCT e.id) AS ready_emails,
      EXISTS(SELECT 1 FROM conference_deadlines d WHERE d.conference_id=c.id AND d.deadline_type='certificate_release' AND d.opens_at<=NOW(3)) AS released
    FROM conferences c
    JOIN users rec ON rec.email='e2e-chair@example.com'
    JOIN certificates cert ON cert.conference_id=c.id AND cert.recipient_user_id=rec.id AND cert.certificate_type='staff'
    JOIN users issuer ON issuer.email='e2e-convenor@example.com'
    LEFT JOIN conference_counters cc ON cc.conference_id=c.id AND cc.counter_key='certificate'
    LEFT JOIN audit_logs a ON a.entity_id=cert.id AND a.action='certificate.issue' AND a.actor_user_id=issuer.id
    LEFT JOIN notifications n ON n.entity_type='certificates' AND n.entity_id=cert.id
    LEFT JOIN email_logs e ON e.entity_type='certificates' AND e.entity_id=cert.id AND e.template_key='certificate_available'
    WHERE c.slug=?
    GROUP BY c.id, c.code, rec.id, issuer.id, cc.current_value, cert.id, cert.certificate_number, cert.file_path, cert.status, cert.template_id`, [slug])
  if (!row || row.status !== 'issued' || row.template_id !== null || row.certificate_number !== `${row.code}-C0002` || Number(row.current_value) !== 4 || Number(row.issue_audits) !== 1 || Number(row.notifications) !== 0 || Number(row.ready_emails) !== 0 || Number(row.released) !== 0) {
    throw new Error(`Unexpected isolated certificate state for ${backend}.`)
  }
  const storageRoot = backend === 'node' ? path.join(root, 'server/storage') : path.join(root, 'backend-php/storage-files')
  const pdf = fs.readFileSync(path.join(storageRoot, 'private', row.file_path))
  if (pdf.subarray(0, 5).toString() !== '%PDF-' || pdf.length < 5000) throw new Error(`Stored PDF check failed for ${backend}.`)
  result.push({ backend, certificateNumber: row.certificate_number, issuedAuditCount: Number(row.issue_audits), counterAfterDuplicateRetries: Number(row.current_value), privatePdf: true, pdfBytes: pdf.length, unreleasedHasNoNotificationOrEmail: true })
}
const [[shape]] = await db.query('SELECT COUNT(*) AS tables_count FROM information_schema.tables WHERE table_schema=DATABASE()')
if (Number(shape.tables_count) !== 71) throw new Error('Unexpected isolated test schema table count.')
process.stdout.write(JSON.stringify(result))
await db.end()
