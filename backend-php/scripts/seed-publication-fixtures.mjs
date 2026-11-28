import fs from 'node:fs'
import path from 'node:path'
import { createRequire } from 'node:module'
import { fileURLToPath } from 'node:url'

const root=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'../..')
const env=Object.fromEntries(fs.readFileSync(path.join(root,'backend-php/.env'),'utf8').split(/\r?\n/).filter(x=>/^\w+=/.test(x)).map(x=>{const i=x.indexOf('=');return[x.slice(0,i),x.slice(i+1).replace(/^["']|["']$/g,'')]}))
if(env.DB_NAME!=='conference_cms_php_test'||env.DB_USER!=='cms_php_test'||!['127.0.0.1','localhost'].includes(env.DB_HOST))throw new Error('Refusing non-approved database.')
const marker=process.argv[2];if(!marker||!/^[a-z0-9_-]{6,35}$/i.test(marker))throw new Error('Use a unique synthetic marker.')
const mysql=createRequire(path.join(root,'server/package.json'))('mysql2/promise')
const db=await mysql.createConnection({host:env.DB_HOST,port:Number(env.DB_PORT||3306),user:env.DB_USER,password:env.DB_PASSWORD,database:env.DB_NAME})
try{
  const [[identity]]=await db.query('SELECT DATABASE() AS db');const [grantsRows]=await db.query('SHOW GRANTS FOR CURRENT_USER()');const grants=grantsRows.map(x=>Object.values(x)[0]).join('\n')
  if(identity.db!=='conference_cms_php_test'||(grants.match(/GRANT /g)||[]).length!==2||!grants.includes('`conference_cms_php_test`.*'))throw new Error('Restricted DB grant check failed.')
  const [[admin]]=await db.query("SELECT id FROM users WHERE email='e2e-admin@example.com' AND status='active' LIMIT 1")
  const [[author]]=await db.query("SELECT id FROM users WHERE email='e2e-author@example.com' AND status='active' LIMIT 1")
  if(!admin||!author)throw new Error('Expected synthetic E2E users are unavailable.')
  for(const backend of ['zn','zp'])for(const cross of [false,true]){
    const slug=`pub-${cross?'cross-':''}${backend}${marker}`;const [[found]]=await db.query('SELECT id FROM conferences WHERE slug=?',[slug]);if(found)throw new Error('Fixture marker already exists; choose a new one.')
    const [c]=await db.query("INSERT INTO conferences (slug,code,name,start_date,end_date,status,created_by) VALUES (?,?,?, '2027-01-01','2027-01-02','published',?)",[slug,`${(cross?'X':'P')}${backend}${marker}`.replace(/[^A-Z0-9]/gi,'').toUpperCase().slice(0,20),`Synthetic publication ${cross?'cross':''} ${marker}`,admin.id])
    const conferenceId=String(c.insertId||'')
    const [[conf]]=await db.query('SELECT id FROM conferences WHERE slug=?',[slug]);if(!conf)throw new Error('Synthetic conference insert failed.')
    const confId=conf.id
    if(cross)continue
    const [t]=await db.query('INSERT INTO conference_tracks (conference_id,name) VALUES (?,?)',[confId,`Publication fixture ${marker}`]);const [[track]]=await db.query('SELECT id FROM conference_tracks WHERE conference_id=? AND name=?',[confId,`Publication fixture ${marker}`])
    await db.query('INSERT INTO conference_members (conference_id,user_id,role_code,status,added_by) VALUES (?,? ,\'author\',\'active\',?)',[confId,author.id,admin.id])
    for(const [kind,status] of [['final','final_approved'],['presented','presented'],['review','under_review'],['rejected','rejected']]){
      const id=`p-${backend}${marker}-${kind}`
      await db.query('INSERT INTO submissions (id,conference_id,track_id,submission_code,title,abstract,keywords,status,created_by,submitted_at) VALUES (?,?,?,?,?, ?,JSON_ARRAY(),?,?,UTC_TIMESTAMP(3))',[id,confId,track.id,`P${backend}${marker}${kind}`.toUpperCase().slice(0,40),`Publication ${kind} fixture ${marker}`,`Synthetic publication fixture in ${status}.`,status,admin.id])
    }
  }
  console.log('Seeded six isolated synthetic conferences, author memberships, and eight synthetic submissions in conference_cms_php_test.')
}finally{await db.end()}
