// Verifies the platform-admin email-log retry route (POST /api/admin/email-log/:id/retry) against each
// backend independently and compares outcomes. This route is unscoped (conference_id IS NULL rows), so it
// cannot be safely exercised through the paired node-vs-php diff harness (run.mjs) without both sequential
// calls racing the same shared global list; see the comment in tests/contract/scenarios/153-email-log-retry.mjs.
// The conference-scoped sibling route, which shares the exact same EmailLogService::retry/retryRow code path,
// is already contract-verified byte-for-byte there. This script independently confirms the admin-only branch
// (conference_id filter omitted) behaves identically on each backend: success, message, DB status transition,
// and the 409 idempotency re-check.
import fs from 'node:fs'
import path from 'node:path'
import { createRequire } from 'node:module'
import { fileURLToPath } from 'node:url'

const here = path.dirname(fileURLToPath(import.meta.url))
const root = path.resolve(here, '../..')
const require = createRequire(path.join(root, 'server/package.json'))
const mysql = require('mysql2/promise')
const env = require('dotenv').parse(fs.readFileSync(path.join(root, 'backend-php/.env')))
const marker = process.argv[2]
if (!/^[a-z0-9]{6,12}$/i.test(marker ?? '')) throw new Error('Pass the bare synthetic fixture marker used with seed-email-log-retry-contract.php.')
if (env.DB_NAME !== 'conference_cms_php_test' || env.DB_USER !== 'cms_php_test' || !['127.0.0.1', 'localhost'].includes(env.DB_HOST)) {
  throw new Error('Refusing database verification outside conference_cms_php_test as cms_php_test.')
}
const db = await mysql.createConnection({ host: env.DB_HOST, port: Number(env.DB_PORT || 3306), user: env.DB_USER, password: env.DB_PASSWORD, database: env.DB_NAME })
const [grants] = await db.query('SHOW GRANTS FOR CURRENT_USER()')
if (grants.length !== 2 || !Object.values(grants[1] ?? {})[0]?.includes('`conference_cms_php_test`.*')) {
  await db.end()
  throw new Error('Refusing verification because the connected identity/grants are not isolated.')
}

const NODE = process.env.NODE_BASE ?? 'http://localhost:4350'
const PHP = process.env.PHP_BASE ?? 'http://127.0.0.1:4450'
const password = 'Str0ng!Pass1'

async function login(base) {
  const res = await fetch(base + '/api/auth/admin-login', {
    method: 'POST', headers: { 'content-type': 'application/json' },
    body: JSON.stringify({ email: 'e2e-admin@example.com', password }),
  })
  if (!res.ok) throw new Error(`admin-login failed against ${base}: ${res.status}`)
  const cookie = res.headers.getSetCookie().map((c) => c.split(';')[0]).join('; ')
  return cookie
}

async function retry(base, cookie, id) {
  const res = await fetch(`${base}/api/admin/email-log/${id}/retry`, { method: 'POST', headers: { cookie } })
  return { status: res.status, json: await res.json().catch(() => null) }
}

const results = {}
for (const [backend, base, recipientPrefix] of [['node', NODE, 'zn'], ['php', PHP, 'zp']]) {
  const recipient = `retry-platform-${backend === 'node' ? 'zn' : 'zp'}${marker}0@example.com`
  const [[row]] = await db.query(
    "SELECT id, status FROM email_logs WHERE recipient_email = ? AND conference_id IS NULL LIMIT 1",
    [recipient],
  )
  if (!row) throw new Error(`Fixture row missing for ${backend} (${recipient}). Seed first with scripts/seed-email-log-retry-contract.php.`)
  if (row.status !== 'failed') throw new Error(`Fixture row for ${backend} was not in 'failed' status (got ${row.status}).`)

  const cookie = await login(base)
  const first = await retry(base, cookie, row.id)
  const [[afterFirst]] = await db.query('SELECT status FROM email_logs WHERE id = ?', [row.id])
  const second = await retry(base, cookie, row.id)
  const bogus = await retry(base, cookie, 999999999)
  results[backend] = { first, afterFirstStatus: afterFirst.status, second, bogus }
}
await db.end()

const a = results.node
const b = results.php
const mismatches = []
if (a.first.status !== 200 || b.first.status !== 200) mismatches.push(`first retry status: node=${a.first.status} php=${b.first.status}`)
if (a.first.json?.message !== b.first.json?.message || a.first.json?.message !== 'Email queued for another attempt.') mismatches.push('first retry message differs')
if (a.afterFirstStatus !== 'queued' || b.afterFirstStatus !== 'queued') mismatches.push(`post-retry DB status: node=${a.afterFirstStatus} php=${b.afterFirstStatus}`)
if (a.second.status !== 409 || b.second.status !== 409) mismatches.push(`second retry status: node=${a.second.status} php=${b.second.status}`)
if (a.second.json?.error?.message !== b.second.json?.error?.message || a.second.json?.error?.message !== 'Only a failed email can be retried.') mismatches.push('second retry error message differs')
if (a.bogus.status !== 404 || b.bogus.status !== 404) mismatches.push(`bogus id status: node=${a.bogus.status} php=${b.bogus.status}`)

if (mismatches.length) {
  console.log('MISMATCH:\n' + mismatches.join('\n'))
  process.exit(1)
}
console.log('Platform-admin email-log retry: Node and PHP identical (200 success + DB transition, 409 idempotency, 404 bogus id).')
