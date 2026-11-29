import fs from 'node:fs/promises'
import path from 'node:path'
import { createRequire } from 'node:module'
import { fileURLToPath } from 'node:url'
const root=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'../..')
const env=Object.fromEntries((await fs.readFile(path.join(root,'backend-php/.env'),'utf8')).split(/\r?\n/).filter(x=>/^\w+=/.test(x)).map(x=>{const i=x.indexOf('=');return[x.slice(0,i),x.slice(i+1).replace(/^['"]|['"]$/g,'')]}))
if(env.DB_NAME!=='conference_cms_php_test'||env.DB_USER!=='cms_php_test'||!['127.0.0.1','localhost'].includes(env.DB_HOST))throw new Error('Refusing non-approved database.')
const mysql=createRequire(path.join(root,'server/package.json'))('mysql2/promise');const db=await mysql.createConnection({host:env.DB_HOST,port:Number(env.DB_PORT||3306),user:env.DB_USER,password:env.DB_PASSWORD,database:env.DB_NAME})
try{
  const [[identity]]=await db.query('SELECT DATABASE() db');const [grants]=await db.query('SHOW GRANTS FOR CURRENT_USER()');if(identity.db!=='conference_cms_php_test'||grants.length!==2||!grants.map(x=>Object.values(x)[0]).join('\n').includes('`conference_cms_php_test`.*'))throw new Error('Restricted database identity/grants check failed.')
  const [summary]=await db.query("SELECT status,COUNT(*) n,MAX(queued_at) last_queued FROM email_logs WHERE template_key='new_suggestion' AND queued_at>=UTC_DATE() GROUP BY status")
  const [recent]=await db.query("SELECT status,queued_at,template_data FROM email_logs WHERE template_key='new_suggestion' AND queued_at>=UTC_DATE() ORDER BY queued_at DESC LIMIT 5")
  const [[settings]]=await db.query("SELECT JSON_EXTRACT(setting_value,'$.notify_admins_of_suggestions') notify_admins FROM platform_settings WHERE setting_key='platform'")
  const [[clock]]=await db.query("SELECT DATE_FORMAT(NOW(3),'%Y-%m-%d %H:%i:%s.%f') local_now,DATE_FORMAT(UTC_TIMESTAMP(3),'%Y-%m-%d %H:%i:%s.%f') utc_now,DATE_FORMAT(UTC_DATE(),'%Y-%m-%d') utc_day")
  const [[latestSuggestion]]=await db.query("SELECT DATE_FORMAT(MAX(created_at),'%Y-%m-%d %H:%i:%s.%f') latest_created FROM suggestions")
  console.log(JSON.stringify({database:identity.db,clock,latestSuggestion,notifyAdmins:settings?.notify_admins??'default',summary,recentDigests:recent.map(x=>({status:x.status,queued_at:x.queued_at,count:x.template_data?.count}))},null,2))
}finally{await db.end()}
