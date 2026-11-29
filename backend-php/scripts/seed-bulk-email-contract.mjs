import fs from 'node:fs/promises'
import path from 'node:path'
import { createRequire } from 'node:module'
import { fileURLToPath } from 'node:url'
const root=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'../..')
const env=Object.fromEntries((await fs.readFile(path.join(root,'backend-php/.env'),'utf8')).split(/\r?\n/).filter(x=>/^\w+=/.test(x)).map(x=>{const i=x.indexOf('=');return[x.slice(0,i),x.slice(i+1).replace(/^['"]|['"]$/g,'')]}))
if(env.DB_NAME!=='conference_cms_php_test'||env.DB_USER!=='cms_php_test'||!['127.0.0.1','localhost'].includes(env.DB_HOST))throw new Error('Refusing non-approved database.')
const marker=process.argv[2];if(!marker||!/^[a-z0-9_-]{6,24}$/i.test(marker))throw new Error('Use a unique synthetic marker.')
const requireServer=createRequire(path.join(root,'server/package.json'));const mysql=requireServer('mysql2/promise');const bcrypt=requireServer('bcryptjs')
const db=await mysql.createConnection({host:env.DB_HOST,port:Number(env.DB_PORT||3306),user:env.DB_USER,password:env.DB_PASSWORD,database:env.DB_NAME})
try{
  const [[identity]]=await db.query('SELECT DATABASE() db');const [grants]=await db.query('SHOW GRANTS FOR CURRENT_USER()');if(identity.db!=='conference_cms_php_test'||grants.length!==2||!grants.map(x=>Object.values(x)[0]).join('\n').includes('`conference_cms_php_test`.*'))throw new Error('Restricted DB grant check failed.')
  const pass='SyntheticBulk!2026';const hash=await bcrypt.hash(pass,10)
  const [[author]]=await db.query("SELECT id FROM users WHERE email='e2e-author@example.com' AND status='active' LIMIT 1");if(!author)throw new Error('Synthetic author fixture unavailable.')
  for(const run of ['zn','zp']){
    const email=`bulk-${run}${marker}@example.invalid`;const [[existing]]=await db.query('SELECT id FROM users WHERE email=?',[email]);if(existing)throw new Error('Marker already exists; choose a fresh marker.')
    await db.query("INSERT INTO users(email,password_hash,full_name,status) VALUES(?,?,'Synthetic Bulk Convenor','active')",[email,hash]);const [[owner]]=await db.query('SELECT id FROM users WHERE email=?',[email])
    const slug=`bulk-${run}${marker}`;const [[taken]]=await db.query('SELECT id FROM conferences WHERE slug=?',[slug]);if(taken)throw new Error('Marker already exists; choose a fresh marker.')
    await db.query("INSERT INTO conferences(slug,code,name,start_date,end_date,status,created_by) VALUES(?,?,?,'2027-01-01','2027-01-02','published',?)",[slug,`B${run}${marker}`.toUpperCase(),`Synthetic Bulk Conference ${marker}`,owner.id]);const [[conf]]=await db.query('SELECT id FROM conferences WHERE slug=?',[slug])
    await db.query("INSERT INTO conference_members(conference_id,user_id,role_code,status,added_by) VALUES(?,?,'convenor','active',?)",[conf.id,owner.id,owner.id])
    const otherSlug=`bulk-other-${run}${marker}`;const [[otherTaken]]=await db.query('SELECT id FROM conferences WHERE slug=?',[otherSlug]);if(otherTaken)throw new Error('Secondary marker already exists; choose a fresh marker.')
    await db.query("INSERT INTO conferences(slug,code,name,start_date,end_date,status,created_by) VALUES(?,?,?,'2027-01-01','2027-01-02','published',?)",[otherSlug,`BO${run}${marker}`.toUpperCase(),`Synthetic Other Bulk Conference ${marker}`,owner.id]);const [[otherConf]]=await db.query('SELECT id FROM conferences WHERE slug=?',[otherSlug])
    await db.query("INSERT INTO conference_members(conference_id,user_id,role_code,status,added_by) VALUES(?,?,'convenor','active',?)",[otherConf.id,owner.id,owner.id])
    const quotaSlug=`bulk-quota-${run}${marker}`;const [[quotaTaken]]=await db.query('SELECT id FROM conferences WHERE slug=?',[quotaSlug]);if(quotaTaken)throw new Error('Quota fixture marker already exists; choose a fresh marker.')
    await db.query("INSERT INTO conferences(slug,code,name,start_date,end_date,status,created_by) VALUES(?,?,?,'2027-01-01','2027-01-02','published',?)",[quotaSlug,`BQ${run}${marker}`.toUpperCase(),`Synthetic Bulk Quota Conference ${marker}`,owner.id]);const [[quotaConf]]=await db.query('SELECT id FROM conferences WHERE slug=?',[quotaSlug])
    await db.query("INSERT INTO conference_members(conference_id,user_id,role_code,status,added_by) VALUES(?,?,'convenor','active',?)",[quotaConf.id,owner.id,owner.id])
    await db.query('INSERT INTO conference_tracks(conference_id,name) VALUES(?,?)',[quotaConf.id,`Synthetic Quota Track ${marker}`]);const [[quotaTrack]]=await db.query('SELECT id FROM conference_tracks WHERE conference_id=? AND name=?',[quotaConf.id,`Synthetic Quota Track ${marker}`])
    for(let n=0;n<350;n++){
      const number=n+1;const [[sub]]=await db.query('SELECT UUID() id');const submissionId=sub.id;const code=`Q${run}${marker}${number}`.toUpperCase()
      await db.query("INSERT INTO submissions(id,conference_id,track_id,submission_code,title,abstract,keywords,status,created_by,submitted_at) VALUES(?,?,?,?,?,?,JSON_ARRAY(),'accepted',?,UTC_TIMESTAMP(3))",[submissionId,quotaConf.id,quotaTrack.id,code,`Synthetic quota paper ${number}`,`Quota verification fixture ${marker}.`,owner.id])
      await db.query('INSERT INTO submission_authors(submission_id,author_order,full_name,email) VALUES(?,1,?,?)',[submissionId,`Synthetic Quota Recipient ${number}`,`bulk-quota-${run}${marker}-${number}@example.invalid`])
    }
    const [[quotaCount]]=await db.query('SELECT COUNT(*) recipients FROM submission_authors sa JOIN submissions s ON s.id=sa.submission_id WHERE s.conference_id=?',[quotaConf.id]);if(Number(quotaCount.recipients)!==350)throw new Error(`${run}: quota fixture recipient count mismatch.`)
    await db.query("INSERT INTO conference_members(conference_id,user_id,role_code,status,added_by) VALUES(?,?,'author','active',?)",[conf.id,author.id,owner.id])
    await db.query('INSERT INTO conference_tracks(conference_id,name) VALUES(?,?)',[conf.id,`Synthetic Bulk Track ${marker}`]);const [[track]]=await db.query('SELECT id FROM conference_tracks WHERE conference_id=? AND name=?',[conf.id,`Synthetic Bulk Track ${marker}`]);const [[uuid]]=await db.query('SELECT UUID() id')
    await db.query("INSERT INTO submissions(id,conference_id,track_id,submission_code,title,abstract,keywords,status,created_by,submitted_at) VALUES(?,?,?,?,?,?,JSON_ARRAY(),'accepted',?,UTC_TIMESTAMP(3))",[uuid.id,conf.id,track.id,`B${run}${marker}`.toUpperCase(),`Synthetic Bulk Paper ${marker}`,`Fixture for recipient previews ${marker}.`,owner.id])
    await db.query('INSERT INTO submission_authors(submission_id,author_order,full_name,email) VALUES(?,1,?,?)',[uuid.id,'Synthetic Bulk Recipient',`bulk-recipient-${marker}@example.invalid`])
  }
  console.log('Seeded isolated synthetic BulkEmail conferences, cross-conference access and 350 quota recipients per backend in conference_cms_php_test. Synthetic login credentials remain local to the scenario.')
}finally{await db.end()}
