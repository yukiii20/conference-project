import fs from 'node:fs'
import path from 'node:path'
import { createRequire } from 'node:module'
import { fileURLToPath } from 'node:url'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..')
const require = createRequire(path.join(root, 'server/package.json'))
const mysql = require('mysql2/promise')
const { request } = require('@playwright/test')
const env = require('dotenv').parse(fs.readFileSync(path.join(root, 'backend-php/.env')))
const [nodeRun, phpRun] = process.argv.slice(2)
if (![nodeRun, phpRun].every((x) => /^zn[a-z0-9]{4,24}$|^zp[a-z0-9]{4,24}$/.test(x ?? '')) || !nodeRun.startsWith('zn') || !phpRun.startsWith('zp')) {
  throw new Error('Pass the paired synthetic Node and PHP run markers.')
}
if (env.DB_NAME !== 'conference_cms_php_test' || env.DB_USER !== 'cms_php_test' || !['127.0.0.1', 'localhost'].includes(env.DB_HOST)) {
  throw new Error('Refusing fixture lookup outside the isolated PHP test database.')
}
const db = await mysql.createConnection({ host: env.DB_HOST, port: Number(env.DB_PORT || 3306), user: env.DB_USER, password: env.DB_PASSWORD, database: env.DB_NAME })
const [[identity]] = await db.query('SELECT DATABASE() AS db')
const [grants] = await db.query('SHOW GRANTS FOR CURRENT_USER()')
if (identity.db !== 'conference_cms_php_test' || grants.length !== 2 || !Object.values(grants[1] ?? {})[0]?.includes('`conference_cms_php_test`.*')) {
  await db.end()
  throw new Error('Refusing fixture lookup because connection identity/grants are not isolated.')
}

for (const [base, marker] of [['http://127.0.0.1:4102', nodeRun], ['http://127.0.0.1:4237', phpRun]]) {
  const email = `admin-lifecycle-${marker}@example.com`
  const [[row]] = await db.query("SELECT rr.id FROM role_requests rr JOIN users u ON u.id=rr.user_id WHERE u.email=? AND rr.role_code='author' AND rr.status='pending' LIMIT 1", [email])
  if (!row) throw new Error('Expected the exact synthetic author role request before approval.')
  const ctx = await request.newContext({ baseURL: base, extraHTTPHeaders: { Origin: 'http://127.0.0.1:5276' } })
  const login = await ctx.post('/api/auth/login', { data: { email: 'e2e-convenor@example.com', password: 'Str0ng!Pass1', role: 'convenor', conference: 'e2e-conf' } })
  if (login.status() !== 200) throw new Error(`Convenor fixture login failed (${login.status()}).`)
  const approval = await ctx.post(`/api/role-requests/${row.id}/approve`)
  if (approval.status() !== 200) throw new Error(`Synthetic role approval failed (${approval.status()}).`)
  await ctx.dispose()
}
await db.end()
process.stdout.write('Approved only the two marker-owned synthetic author requests through the normal API.')
