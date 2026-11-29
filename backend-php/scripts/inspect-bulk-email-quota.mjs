import fs from 'node:fs/promises'
import path from 'node:path'
import { createRequire } from 'node:module'
import { fileURLToPath } from 'node:url'
const root=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'../..')
const env=Object.fromEntries((await fs.readFile(path.join(root,'backend-php/.env'),'utf8')).split(/\r?\n/).filter(x=>/^\w+=/.test(x)).map(x=>{const i=x.indexOf('=');return[x.slice(0,i),x.slice(i+1).replace(/^['"]|['"]$/g,'')]}))
if(env.DB_NAME!=='conference_cms_php_test'||env.DB_USER!=='cms_php_test'||!['127.0.0.1','localhost'].includes(env.DB_HOST))throw new Error('Refusing non-approved database.')
const mysql=createRequire(path.join(root,'server/package.json'))('mysql2/promise')
const db=await mysql.createConnection({host:env.DB_HOST,port:Number(env.DB_PORT||3306),user:env.DB_USER,password:env.DB_PASSWORD,database:env.DB_NAME})
try{
  const [[identity]]=await db.query('SELECT DATABASE() db');const [grants]=await db.query('SHOW GRANTS FOR CURRENT_USER()')
  if(identity.db!=='conference_cms_php_test'||grants.length!==2||!grants.map(x=>Object.values(x)[0]).join('\n').includes('`conference_cms_php_test`.*'))throw new Error('Restricted database identity/grants check failed.')
  const [groups]=await db.query("SELECT template_key,entity_type,status,recipient_email LIKE '%.invalid' synthetic_recipient,COUNT(*) records FROM email_logs WHERE status IN ('queued','sending','sent') AND queued_at>=UTC_DATE() GROUP BY template_key,entity_type,status,synthetic_recipient ORDER BY records DESC")
  const [domains]=await db.query("SELECT SUBSTRING_INDEX(recipient_email,'@',-1) domain,template_key,status,COUNT(*) records FROM email_logs WHERE status IN ('queued','sending','sent') AND queued_at>=UTC_DATE() GROUP BY domain,template_key,status ORDER BY records DESC")
  const [bulk]=await db.query("SELECT DATE_FORMAT(queued_at,'%Y-%m-%d %H') utc_hour,COUNT(*) records FROM email_logs WHERE status IN ('queued','sending','sent') AND queued_at>=UTC_DATE() AND entity_type='bulk_emails' GROUP BY utc_hour ORDER BY utc_hour")
  const [[total]]=await db.query("SELECT COUNT(*) records FROM email_logs WHERE status IN ('queued','sending','sent') AND queued_at>=UTC_DATE()")
  console.log(JSON.stringify({database:identity.db,used:Number(total.records),breakdown:groups,recipientDomains:domains,bulkByHour:bulk},null,2))
}finally{await db.end()}
