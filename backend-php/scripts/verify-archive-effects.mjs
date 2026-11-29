import fs from 'node:fs/promises'
import path from 'node:path'
import { createHash } from 'node:crypto'
import { createRequire } from 'node:module'
import { fileURLToPath } from 'node:url'

const root=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'../..')
const env=Object.fromEntries((await fs.readFile(path.join(root,'backend-php/.env'),'utf8')).split(/\r?\n/).filter(x=>/^\w+=/.test(x)).map(x=>{const i=x.indexOf('=');return[x.slice(0,i),x.slice(i+1).replace(/^['"]|['"]$/g,'')]}))
if(env.DB_NAME!=='conference_cms_php_test'||env.DB_USER!=='cms_php_test'||!['127.0.0.1','localhost'].includes(env.DB_HOST))throw new Error('Refusing non-approved database.')
const marker=process.argv[2];if(!marker||!/^[a-z0-9_-]{6,24}$/i.test(marker))throw new Error('Supply the unique synthetic archive marker.')
const mysql=createRequire(path.join(root,'server/package.json'))('mysql2/promise')
const db=await mysql.createConnection({host:env.DB_HOST,port:Number(env.DB_PORT||3306),user:env.DB_USER,password:env.DB_PASSWORD,database:env.DB_NAME})
try{
  const [[identity]]=await db.query('SELECT DATABASE() AS db');const [grants]=await db.query('SHOW GRANTS FOR CURRENT_USER()')
  if(identity.db!=='conference_cms_php_test'||grants.length!==2||!grants.map(x=>Object.values(x)[0]).join('\n').includes('`conference_cms_php_test`.*'))throw new Error('Restricted DB identity/grants check failed.')
  const reports=[]
  for(const [backend,runPrefix] of [['node','zn'],['php','zp']]){
    const slug=`arc-zn${runPrefix}${marker}`;const [[conf]]=await db.query('SELECT id FROM conferences WHERE slug=?',[slug]);if(!conf)throw new Error(`${backend}: synthetic conference missing`)
    const [[report]]=await db.query('SELECT body_text,pdf_path,pdf_original_name,is_published,published_by,updated_by FROM conference_reports WHERE conference_id=?',[conf.id])
    if(!report||report.body_text!=='Thank you x all.'||!report.pdf_path||report.pdf_original_name!=='synthetic report.pdf'||Number(report.is_published)!==0||!report.published_by||!report.updated_by)throw new Error(`${backend}: report row differs from expected post-unpublish state`)
    const [audit]=await db.query("SELECT action FROM audit_logs WHERE conference_id=? AND entity_type='conference_reports' AND entity_id=? ORDER BY id",[conf.id,conf.id])
    const actions=audit.map(x=>x.action);const expected=['conference_report.save','conference_report.upload_pdf','conference_report.publish','conference_report.unpublish']
    if(JSON.stringify(actions)!==JSON.stringify(expected))throw new Error(`${backend}: report audit sequence differs`)
    const storageRoot=path.join(root,'backend-php',backend==='node'?'storage-node-contract':'storage-files','private')
    const full=path.join(storageRoot,...report.pdf_path.split('/'))
    const bytes=await fs.readFile(full);if(!bytes.subarray(0,8).equals(Buffer.from('%PDF-1.4')))throw new Error(`${backend}: stored PDF signature mismatch`)
    reports.push({backend,body_text:report.body_text,pdf_original_name:report.pdf_original_name,is_published:Number(report.is_published),audit:actions,bytes:bytes.length,sha256:createHash('sha256').update(bytes).digest('hex')})
  }
  if(reports[0].body_text!==reports[1].body_text||reports[0].pdf_original_name!==reports[1].pdf_original_name||reports[0].is_published!==reports[1].is_published||JSON.stringify(reports[0].audit)!==JSON.stringify(reports[1].audit)||reports[0].bytes!==reports[1].bytes||reports[0].sha256!==reports[1].sha256)throw new Error('Node/PHP report database or file effects differ.')
  console.log(JSON.stringify(reports,null,2))
}finally{await db.end()}
