import fs from 'node:fs/promises'
import path from 'node:path'
import { createRequire } from 'node:module'
import { spawnSync } from 'node:child_process'
import { fileURLToPath } from 'node:url'
const root=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'../..')
const envPath=path.join(root,'backend-php/.env')
const parsed=Object.fromEntries((await fs.readFile(envPath,'utf8')).split(/\r?\n/).filter(x=>/^\w+=/.test(x)).map(x=>{const i=x.indexOf('=');return[x.slice(0,i),x.slice(i+1).replace(/^['"]|['"]$/g,'')]}))
if(parsed.DB_NAME!=='conference_cms_php_test'||parsed.DB_USER!=='cms_php_test'||!['127.0.0.1','localhost'].includes(parsed.DB_HOST))throw new Error('Refusing non-approved database.')
const mysql=createRequire(path.join(root,'server/package.json'))('mysql2/promise')
const db=await mysql.createConnection({host:parsed.DB_HOST,port:Number(parsed.DB_PORT||3306),user:parsed.DB_USER,password:parsed.DB_PASSWORD,database:parsed.DB_NAME})
const [[identity]]=await db.query('SELECT DATABASE() db,UTC_DATE() utc_day');const [grants]=await db.query('SHOW GRANTS FOR CURRENT_USER()');if(identity.db!=='conference_cms_php_test'||grants.length!==2||!grants.map(x=>Object.values(x)[0]).join('\n').includes('`conference_cms_php_test`.*'))throw new Error('Restricted database identity/grants check failed.')
console.log(`Waiting for natural UTC quota rollover from ${String(identity.utc_day).slice(0,10)}; no database values will be changed.`)
let current=identity.utc_day
try{
  while(true){await new Promise(resolve=>setTimeout(resolve,30000));const [[row]]=await db.query('SELECT UTC_DATE() utc_day');if(String(row.utc_day)!==String(current)){console.log(`UTC quota window changed to ${String(row.utc_day).slice(0,10)}.`);break}}
}finally{await db.end()}
const marker=`be${Date.now().toString(36)}`;const fixtureMarker=`${marker}0`
const run=(args,env={})=>{const r=spawnSync(process.execPath,args,{cwd:path.join(root,'backend-php'),encoding:'utf8',env:{...process.env,...env}});if(r.stdout)process.stdout.write(r.stdout);if(r.stderr)process.stderr.write(r.stderr);if(r.status!==0)throw new Error(`Verification command failed (${args.join(' ')}), status ${r.status}`)}
run(['scripts/seed-bulk-email-contract.mjs',fixtureMarker])
const contractEnv={NODE_BASE:'http://127.0.0.1:4104',PHP_BASE:'http://127.0.0.1:4229',PHP_PEER_BASE:'http://127.0.0.1:4230',STAMP:marker}
run(['tests/contract/run.mjs','tests/contract/scenarios/99-bulk-email.mjs'],contractEnv)
run(['scripts/verify-bulk-email-effects.mjs',fixtureMarker])
const playwrightCli=path.join(root,'node_modules','@playwright','test','cli.js')
const browser=spawnSync(process.execPath,[playwrightCli,'test','e2e/bulkEmail.spec.ts','--config','.migration-suggestions.playwright.config.mjs'],{cwd:root,encoding:'utf8',env:{...process.env,NODE_ENV:'test'}})
if(browser.stdout)process.stdout.write(browser.stdout);if(browser.stderr)process.stderr.write(browser.stderr);if(browser.status!==0)throw new Error(`Original BulkEmail Playwright test failed, status ${browser.status}`)
console.log(`BulkEmail UTC-rollover verification completed for synthetic marker ${fixtureMarker}.`)
