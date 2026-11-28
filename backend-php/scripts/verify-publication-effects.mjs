import fs from 'node:fs'
import path from 'node:path'
import { createRequire } from 'node:module'
import { fileURLToPath } from 'node:url'

const root=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'../..')
const env=Object.fromEntries(fs.readFileSync(path.join(root,'backend-php/.env'),'utf8').split(/\r?\n/).filter(x=>/^\w+=/.test(x)).map(x=>{const i=x.indexOf('=');return[x.slice(0,i),x.slice(i+1).replace(/^["']|["']$/g,'')]}))
if(env.DB_NAME!=='conference_cms_php_test'||env.DB_USER!=='cms_php_test'||!['127.0.0.1','localhost'].includes(env.DB_HOST))throw new Error('Refusing non-approved database.')
const marker=process.argv[2];if(!marker||!/^[a-z0-9_-]{6,35}$/i.test(marker))throw new Error('Provide the exact seeder marker.')
const mysql=createRequire(path.join(root,'server/package.json'))('mysql2/promise')
const db=await mysql.createConnection({host:env.DB_HOST,port:Number(env.DB_PORT||3306),user:env.DB_USER,password:env.DB_PASSWORD,database:env.DB_NAME})
try{
  const [[identity]]=await db.query('SELECT DATABASE() AS db');const [grantsRows]=await db.query('SHOW GRANTS FOR CURRENT_USER()');const grants=grantsRows.map(x=>Object.values(x)[0]).join('\n')
  if(identity.db!=='conference_cms_php_test'||(grants.match(/GRANT /g)||[]).length!==2||!grants.includes('`conference_cms_php_test`.*'))throw new Error('Restricted DB grant check failed.')
  const [[admin]]=await db.query("SELECT id FROM users WHERE email='e2e-admin@example.com' LIMIT 1")
  for(const backend of ['zn','zp']){
    const [[conf]]=await db.query('SELECT id,slug FROM conferences WHERE slug=?',[`pub-${backend}${marker}`]);if(!conf)throw new Error(`${backend} publication fixture missing.`)
    const [papers]=await db.query("SELECT s.id,s.status,s.submission_code,sp.is_published,sp.published_in,sp.doi_or_link,DATE_FORMAT(sp.publication_date,'%Y-%m-%d') AS publication_date,sp.updated_by FROM submissions s LEFT JOIN submission_publications sp ON sp.submission_id=s.id WHERE s.conference_id=? ORDER BY s.status",[conf.id])
    if(papers.length!==4)throw new Error(`${backend} expected four synthetic submissions.`)
    const final=papers.find(x=>x.status==='final_approved');const presented=papers.find(x=>x.status==='presented');const review=papers.find(x=>x.status==='under_review');const rejected=papers.find(x=>x.status==='rejected')
    if(Number(final?.is_published)!==1||final.published_in!=='Special Issue'||final.doi_or_link!=='10.5555/pub.123'||String(final.publication_date).slice(0,10)!=='2027-02-04'||final.updated_by!==admin.id)throw new Error(`${backend} explicit paper publication differs: ${JSON.stringify(final)}.`)
    if(Number(presented?.is_published)!==1||presented.published_in!==`Proceedings ${backend}${marker}`||String(presented.publication_date).slice(0,10)!=='2027-02-03')throw new Error(`${backend} bulk publication defaults differ.`)
    if(review?.is_published!==null||rejected?.is_published!==null)throw new Error(`${backend} non-publishable submissions were changed.`)
    const [audits]=await db.query("SELECT action,entity_id,actor_user_id FROM audit_logs WHERE conference_id=? AND action IN ('publication_info.update','paper_publication.update','paper_publication.bulk_publish') ORDER BY action,entity_id",[conf.id])
    const count=Object.fromEntries(['publication_info.update','paper_publication.update','paper_publication.bulk_publish'].map(action=>[action,audits.filter(x=>x.action===action).length]))
    if(count['publication_info.update']!==1||count['paper_publication.update']!==1||count['paper_publication.bulk_publish']!==1||audits.some(a=>a.actor_user_id!==admin.id))throw new Error(`${backend} expected three actor-attributed publication audit effects.`)
    console.log(`${backend}: scoped publication settings, paper state, eligibility, and 3 audit entries verified`)
  }
}finally{await db.end()}
