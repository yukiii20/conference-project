import fs from 'node:fs'
import path from 'node:path'
import { createRequire } from 'node:module'
import { fileURLToPath } from 'node:url'

const root=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'../..')
const env=Object.fromEntries(fs.readFileSync(path.join(root,'backend-php/.env'),'utf8').split(/\r?\n/).filter(x=>/^\w+=/.test(x)).map(x=>{const i=x.indexOf('=');return[x.slice(0,i),x.slice(i+1).replace(/^["']|["']$/g,'')]}))
if(env.DB_NAME!=='conference_cms_php_test'||env.DB_USER!=='cms_php_test'||!['127.0.0.1','localhost'].includes(env.DB_HOST))throw new Error('Refusing non-approved database.')
const marker=process.argv[2];if(!marker||!/^[a-z0-9_-]{6,35}$/i.test(marker))throw new Error('Provide the exact synthetic fixture marker.')
const mysql=createRequire(path.join(root,'server/package.json'))('mysql2/promise')
const db=await mysql.createConnection({host:env.DB_HOST,port:Number(env.DB_PORT||3306),user:env.DB_USER,password:env.DB_PASSWORD,database:env.DB_NAME})
try{
  const [[identity]]=await db.query('SELECT DATABASE() AS db');const [grantsRows]=await db.query('SHOW GRANTS FOR CURRENT_USER()');const grants=grantsRows.map(x=>Object.values(x)[0]).join('\n')
  if(identity.db!=='conference_cms_php_test'||(grants.match(/GRANT /g)||[]).length!==2||!grants.includes('`conference_cms_php_test`.*'))throw new Error('Restricted DB grant check failed.')
  for(const backend of ['zn','zp']){
    const [[conf]]=await db.query('SELECT id FROM conferences WHERE slug=?',[`pub-${backend}${marker}`]);if(!conf)throw new Error(`${backend} conference fixture missing.`)
    const [rows]=await db.query("SELECT s.status,sp.is_published,sp.updated_by FROM submissions s LEFT JOIN submission_publications sp ON sp.submission_id=s.id WHERE s.conference_id=? ORDER BY s.status",[conf.id])
    const eligible=rows.filter(x=>['final_approved','presented'].includes(x.status));const excluded=rows.filter(x=>['under_review','rejected'].includes(x.status))
    const [audits]=await db.query("SELECT action,entity_id,actor_user_id FROM audit_logs WHERE conference_id=? AND action='paper_publication.bulk_publish'",[conf.id])
    if(rows.length!==4||eligible.length!==2||eligible.some(x=>Number(x.is_published)!==1||!x.updated_by)||excluded.some(x=>x.is_published!==null)||audits.length!==2||audits.some(a=>!a.entity_id||!a.actor_user_id))throw new Error(`${backend} concurrent publication effects differ.`)
    console.log(`${backend}: exactly two eligible rows were published once with two actor-attributed bulk audits`)
  }
}finally{await db.end()}
