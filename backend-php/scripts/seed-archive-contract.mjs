import fs from 'node:fs/promises'
import path from 'node:path'
import { createRequire } from 'node:module'
import { fileURLToPath } from 'node:url'

const root=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'../..')
const env=Object.fromEntries((await fs.readFile(path.join(root,'backend-php/.env'),'utf8')).split(/\r?\n/).filter(x=>/^\w+=/.test(x)).map(x=>{const i=x.indexOf('=');return[x.slice(0,i),x.slice(i+1).replace(/^['"]|['"]$/g,'')]}))
if(env.DB_NAME!=='conference_cms_php_test'||env.DB_USER!=='cms_php_test'||!['127.0.0.1','localhost'].includes(env.DB_HOST))throw new Error('Refusing non-approved database.')
const marker=process.argv[2];if(!marker||!/^[a-z0-9_-]{6,24}$/i.test(marker))throw new Error('Use a unique synthetic marker.')
const mysql=createRequire(path.join(root,'server/package.json'))('mysql2/promise')
const db=await mysql.createConnection({host:env.DB_HOST,port:Number(env.DB_PORT||3306),user:env.DB_USER,password:env.DB_PASSWORD,database:env.DB_NAME})
const pdf=Buffer.from('%PDF-1.4\n1 0 obj <<>> endobj\ntrailer <<>>\n%%EOF\n')
try{
  const [[identity]]=await db.query('SELECT DATABASE() AS db');const [grantRows]=await db.query('SHOW GRANTS FOR CURRENT_USER()');const grants=grantRows.map(x=>Object.values(x)[0]).join('\n')
  if(identity.db!=='conference_cms_php_test'||(grants.match(/GRANT /g)||[]).length!==2||!grants.includes('`conference_cms_php_test`.*'))throw new Error('Restricted DB grant check failed.')
  const [[admin]]=await db.query("SELECT id FROM users WHERE email='e2e-admin@example.com' AND status='active' LIMIT 1");const [[author]]=await db.query("SELECT id FROM users WHERE email='e2e-author@example.com' AND status='active' LIMIT 1");if(!admin||!author)throw new Error('Synthetic E2E fixtures unavailable.')
  for(const runPrefix of ['zn','zp']) for(const routePrefix of ['zn','zp']){
    const liveSlug=`arc-live${runPrefix}${marker}`
    if(routePrefix==='zn'){
      const [[liveExists]]=await db.query('SELECT id FROM conferences WHERE slug=?',[liveSlug]);if(liveExists)throw new Error('Marker already exists; choose a fresh one.')
      await db.query("INSERT INTO conferences(slug,code,name,start_date,end_date,status,created_by) VALUES(?,?,?, '2026-01-01','2030-01-02','published',?)",[liveSlug,`L${runPrefix}${marker}`.toUpperCase(),`Synthetic live archive ${runPrefix}${marker}`,admin.id])
    }
    const slug=`arc-${routePrefix}${runPrefix}${marker}`;const [[exists]]=await db.query('SELECT id FROM conferences WHERE slug=?',[slug]);if(exists)throw new Error('Marker already exists; choose a fresh one.')
    await db.query("INSERT INTO conferences(slug,code,name,start_date,end_date,status,created_by) VALUES(?,?,?, '2020-01-01','2020-01-02','published',?)",[slug,`${routePrefix}${runPrefix}${marker}`.toUpperCase(),`Synthetic archive ${routePrefix} ${runPrefix}${marker}`,admin.id])
    if(routePrefix!=='zn')continue
    const [[conf]]=await db.query('SELECT id FROM conferences WHERE slug=?',[slug]);const confId=conf.id
    await db.query("INSERT INTO conference_members(conference_id,user_id,role_code,status,added_by) VALUES(?,?,'author','active',?)",[confId,author.id,admin.id])
    await db.query('INSERT INTO conference_tracks(conference_id,name) VALUES(?,?)',[confId,`Synthetic archive track ${runPrefix}${marker}`]);const [[track]]=await db.query('SELECT id FROM conference_tracks WHERE conference_id=? AND name=?',[confId,`Synthetic archive track ${runPrefix}${marker}`])
    const [[uuid]]=await db.query('SELECT UUID() AS id');const sid=uuid.id
    await db.query("INSERT INTO submissions(id,conference_id,track_id,submission_code,title,abstract,keywords,status,created_by,submitted_at) VALUES(?,?,?,?,?,?,JSON_ARRAY(),'final_approved',?,UTC_TIMESTAMP(3))",[sid,confId,track.id,`A${runPrefix}${marker}`.toUpperCase(),`Synthetic archive paper ${runPrefix}${marker}`,`Public abstract fixture ${marker}.`,admin.id])
    await db.query('INSERT INTO submission_authors(submission_id,author_order,full_name,email) VALUES(?,1,?,?)',[sid,`Synthetic Presenter ${runPrefix}${marker}`,`archive-${runPrefix}-${marker}@example.invalid`])
    await db.query('INSERT INTO submission_publications(submission_id,conference_id,is_published,published_in,doi_or_link,publication_date,updated_by) VALUES(?,?,TRUE,?,?,?,?)',[sid,confId,`Synthetic Proceedings ${marker}`,`10.1234/${runPrefix}${marker}`,'2026-01-01',admin.id])
    const key=`submissions/${sid}/archive-paper.pdf`;await db.query("INSERT INTO submission_files(submission_id,file_kind,version,storage_path,original_filename,mime_type,size_bytes,is_final,uploaded_by) VALUES(?,'camera_ready',1,?,'archive paper.pdf','application/pdf',?,TRUE,?)",[sid,key,pdf.length,admin.id])
    for(const dir of ['storage-node-contract','storage-files']){const full=path.join(root,'backend-php',dir,'private',...key.split('/'));await fs.mkdir(path.dirname(full),{recursive:true});await fs.writeFile(full,pdf)}
  }
  console.log('Seeded two isolated synthetic ended conferences, published papers and private PDF fixtures in conference_cms_php_test.')
}finally{await db.end()}
