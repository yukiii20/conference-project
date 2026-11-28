import fs from 'node:fs'
import path from 'node:path'
import { createRequire } from 'node:module'
import { fileURLToPath } from 'node:url'

const root=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'../..')
const env=Object.fromEntries(fs.readFileSync(path.join(root,'backend-php/.env'),'utf8').split(/\r?\n/).filter(x=>/^\w+=/.test(x)).map(x=>{const i=x.indexOf('=');return[x.slice(0,i),x.slice(i+1).replace(/^["']|["']$/g,'')]}))
if(env.DB_NAME!=='conference_cms_php_test'||env.DB_USER!=='cms_php_test'||!['127.0.0.1','localhost'].includes(env.DB_HOST))throw new Error('Refusing non-approved database.')
const marker=process.argv[2];if(!marker||!/^[a-z0-9_-]{6,50}$/i.test(marker))throw new Error('Provide the seeder marker.')
const mysql=createRequire(path.join(root,'server/package.json'))('mysql2/promise')
const db=await mysql.createConnection({host:env.DB_HOST,port:Number(env.DB_PORT||3306),user:env.DB_USER,password:env.DB_PASSWORD,database:env.DB_NAME})
try{
  const [[identity]]=await db.query('SELECT DATABASE() AS db');const [grantsRows]=await db.query('SHOW GRANTS FOR CURRENT_USER()');const grants=grantsRows.map(x=>Object.values(x)[0]).join('\n')
  if(identity.db!=='conference_cms_php_test'||(grants.match(/GRANT /g)||[]).length!==2||!grants.includes('`conference_cms_php_test`.*'))throw new Error('Restricted DB grant check failed.')
  for(const backend of ['zn','zp']){
    const [rows]=await db.query('SELECT provider_message_id,status,error_message,recipient_email FROM email_logs WHERE provider_message_id LIKE ?', [`brevo-contract-${backend}${marker}-%`])
    const byKind=Object.fromEntries(rows.map(r=>[r.provider_message_id.endsWith('-delivered')?'delivered':'bounced',r]))
    if(rows.length!==2||byKind.delivered?.status!=='delivered'||byKind.delivered.error_message!==null||byKind.bounced?.status!=='bounced'||byKind.bounced.error_message!=='Brevo: hard bounce'||byKind.delivered.recipient_email!=='synthetic@example.invalid')throw new Error(`${backend} webhook database effects differ: ${JSON.stringify(rows)}.`)
    console.log(`${backend}: delivered and final bounced status transitions verified`)
  }
}finally{await db.end()}
