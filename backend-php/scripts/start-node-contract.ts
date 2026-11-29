import { createRequire } from 'node:module'
import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'

// Contract-test bootstrap for the authoritative Node app. It takes all database
// credentials from backend-php/.env and refuses any target except the isolated PHP DB.
const require = createRequire(new URL('../../server/package.json', import.meta.url))
const dotenv = require('dotenv') as { parse: (src: string) => Record<string, string> }
const mysql = require('mysql2/promise') as typeof import('mysql2/promise')
const phpEnv = dotenv.parse(readFileSync(new URL('../.env', import.meta.url)))
const contractPort = Number(process.env.MIGRATION_CONTRACT_PORT ?? 4100)
if (!Number.isInteger(contractPort) || contractPort < 1024 || contractPort > 65535) {
  throw new Error('MIGRATION_CONTRACT_PORT must be a valid unprivileged port.')
}
const dbName = phpEnv.DB_NAME ?? phpEnv.DB_DATABASE
const dbUser = phpEnv.DB_USER ?? phpEnv.DB_USERNAME
if (dbName !== 'conference_cms_php_test' || dbUser !== 'cms_php_test' || !['127.0.0.1', 'localhost'].includes(phpEnv.DB_HOST ?? '')) {
  throw new Error('Refusing to start the Node contract server unless backend-php/.env targets the isolated loopback PHP test database.')
}

const connection = await mysql.createConnection({
  host: phpEnv.DB_HOST,
  port: Number(phpEnv.DB_PORT ?? 3306),
  user: dbUser,
  password: phpEnv.DB_PASSWORD,
  database: dbName,
})
try {
  const [[identity]] = await connection.query('SELECT DATABASE() AS db') as [[{ db: string }], unknown]
  const [grantRows] = await connection.query('SHOW GRANTS FOR CURRENT_USER()') as [Array<Record<string, string>>, unknown]
  const grants = grantRows.map((row) => Object.values(row)[0] ?? '')
  if (identity.db !== 'conference_cms_php_test' || grants.length !== 2 || !grants.some((g) => g.includes('`conference_cms_php_test`.*'))) {
    throw new Error('Node contract database identity or restricted grant check failed.')
  }
} finally {
  await connection.end()
}

Object.assign(process.env, phpEnv, {
  DB_NAME: dbName,
  DB_USER: dbUser,
  DB_DATABASE: dbName,
  DB_USERNAME: dbUser,
  NODE_ENV: 'test',
  EMAIL_MODE: 'console',
  STORAGE_DRIVER: 'local',
  STORAGE_DIR: fileURLToPath(new URL('../storage-node-contract/', import.meta.url)),
  ...(process.env.MIGRATION_TEST_WEBHOOK_SECRET ? { BREVO_WEBHOOK_SECRET: process.env.MIGRATION_TEST_WEBHOOK_SECRET } : {}),
  CLIENT_ORIGIN: process.env.CLIENT_ORIGIN || phpEnv.CLIENT_ORIGIN || 'http://localhost:5273',
  PORT: String(contractPort),
})

const { createApp } = await import('../../server/src/app.ts')
const { setMailProviderForTesting } = await import('../../server/src/email/provider.ts')
// Keep console mode's acknowledgement and DB effects without logging one-time links.
setMailProviderForTesting({ async sendMail() { return {} } })
const server = createApp().listen(contractPort, '127.0.0.1', () => {
  process.stdout.write(`Node contract server listening on loopback port ${contractPort}; database target verified as conference_cms_php_test.\n`)
})
const stop = () => server.close(() => process.exit(0))
process.on('SIGINT', stop)
process.on('SIGTERM', stop)
