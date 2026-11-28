import fs from 'node:fs'
import path from 'node:path'
import { createRequire } from 'node:module'
import { fileURLToPath } from 'node:url'

const root=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'../..')
const env=Object.fromEntries(fs.readFileSync(path.join(root,'backend-php/.env'),'utf8').split(/\r?\n/).filter(x=>/^\w+=/.test(x)).map(x=>{const i=x.indexOf('=');return[x.slice(0,i),x.slice(i+1).replace(/^["']|["']$/g,'')]}))
if(env.DB_NAME!=='conference_cms_php_test'||env.DB_USER!=='cms_php_test'||!['127.0.0.1','localhost'].includes(env.DB_HOST))throw new Error('Refusing non-approved database.')
const marker=process.argv[2];if(!marker||!/^[a-z0-9_-]{6,50}$/i.test(marker))throw new Error('Use a unique synthetic marker.')
const mysql=createRequire(path.join(root,'server/package.json'))('mysql2/promise')
const db=await mysql.createConnection({host:env.DB_HOST,port:Number(env.DB_PORT||3306),user:env.DB_USER,password:env.DB_PASSWORD,database:env.DB_NAME})
try{
  const [[identity]]=await db.query('SELECT DATABASE() AS db');const [grantsRows]=await db.query('SHOW GRANTS FOR CURRENT_USER()');const grants=grantsRows.map(x=>Object.values(x)[0]).join('\n')
  if(identity.db!=='conference_cms_php_test'||(grants.match(/GRANT /g)||[]).length!==2||!grants.includes('`conference_cms_php_test`.*'))throw new Error('Restricted DB grant check failed.')
  for(const backend of ['zn','zp'])for(const kind of ['delivered','bounced']){
    const id=`brevo-contract-${backend}${marker}-${kind}`
    const [existing]=await db.query('SELECT id FROM email_logs WHERE provider_message_id=?',[id]);if(existing.length)throw new Error(`Synthetic provider id already exists; choose a new marker.`)
    await db.query("INSERT INTO email_logs (recipient_email,template_key,subject,template_data,status,provider_message_id,sent_at) VALUES (?, 'webhook_contract', ?, JSON_OBJECT(), 'sent', ?, UTC_TIMESTAMP(3))",['synthetic@example.invalid',`Synthetic webhook ${kind}`,id])
  }
  console.log('Seeded four synthetic sent email-log rows in conference_cms_php_test.')
}finally{await db.end()}
