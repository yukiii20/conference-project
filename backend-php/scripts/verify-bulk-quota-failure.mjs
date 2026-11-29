import fs from 'node:fs/promises'
import path from 'node:path'
import { createRequire } from 'node:module'
import { fileURLToPath } from 'node:url'
const root=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'../..')
const env=Object.fromEntries((await fs.readFile(path.join(root,'backend-php/.env'),'utf8')).split(/\r?\n/).filter(x=>/^\w+=/.test(x)).map(x=>{const i=x.indexOf('=');return[x.slice(0,i),x.slice(i+1).replace(/^['"]|['"]$/g,'')]}))
if(env.DB_NAME!=='conference_cms_php_test'||env.DB_USER!=='cms_php_test'||!['127.0.0.1','localhost'].includes(env.DB_HOST))throw new Error('Refusing non-approved database.')
const marker=process.argv[2];if(!marker||!/^[a-z0-9_-]{6,24}$/i.test(marker))throw new Error('Supply the unique synthetic marker.')
const mysql=createRequire(path.join(root,'server/package.json'))('mysql2/promise');const db=await mysql.createConnection({host:env.DB_HOST,port:Number(env.DB_PORT||3306),user:env.DB_USER,password:env.DB_PASSWORD,database:env.DB_NAME})
try{
  const [[identity]]=await db.query('SELECT DATABASE() db');const [grants]=await db.query('SHOW GRANTS FOR CURRENT_USER()');if(identity.db!=='conference_cms_php_test'||grants.length!==2||!grants.map(x=>Object.values(x)[0]).join('\n').includes('`conference_cms_php_test`.*'))throw new Error('Restricted database identity/grants check failed.')
  const result=[]
  for(const backend of ['zn','zp']){
    const slug=`bulk-quota-${backend}${marker}`;const [[conf]]=await db.query('SELECT id FROM conferences WHERE slug=?',[slug]);if(!conf)throw new Error(`${backend}: quota fixture conference missing`)
    const [[people]]=await db.query('SELECT COUNT(*) n FROM submission_authors sa JOIN submissions s ON s.id=sa.submission_id WHERE s.conference_id=?',[conf.id]);const [drafts]=await db.query('SELECT id,status,recipient_count FROM bulk_emails WHERE conference_id=?',[conf.id]);if(Number(people.n)!==350||drafts.length!==1||drafts[0].status!=='draft'||Number(drafts[0].recipient_count)!==0)throw new Error(`${backend}: quota scenario fixture/draft state invalid`)
    const [recipients]=await db.query('SELECT id FROM bulk_email_recipients WHERE bulk_email_id=?',[drafts[0].id]);const [logs]=await db.query("SELECT id FROM email_logs WHERE entity_type='bulk_emails' AND entity_id=?",[drafts[0].id]);const [audits]=await db.query("SELECT action FROM audit_logs WHERE entity_type='bulk_emails' AND entity_id=? ORDER BY id",[drafts[0].id]);if(recipients.length||logs.length||JSON.stringify(audits.map(x=>x.action))!==JSON.stringify(['bulk_email.draft_save']))throw new Error(`${backend}: quota rejection persisted send effects`)
    result.push({backend,eligibleSyntheticRecipients:Number(people.n),sendStateUnchanged:true,recipientRows:0,sendLogs:0,audits:audits.map(x=>x.action)})
  }
  console.log(JSON.stringify(result,null,2))
}finally{await db.end()}
