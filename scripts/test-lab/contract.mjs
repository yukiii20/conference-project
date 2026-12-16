// Runs the Node/PHP comparison scenarios one at a time, each on a freshly restored lab database with
// the fixtures it needs. Started by lab.sh (which starts the servers). Finished scenarios are recorded
// in contract-passed.txt, so an interrupted run continues where it stopped.
import fs from 'node:fs'
import { spawnSync } from 'node:child_process'

const LAB = process.env.LAB_WIN, B = `${LAB}/cms/backend-php`, DIR = `${B}/tests/contract/scenarios`
const PASSED = `${LAB}/contract-passed.txt`, RESULTS = `${LAB}/contract-results.txt`
const DB = 'conference_cms_php_test'
const root = (input) => {
  const r = spawnSync(process.env.MYSQL_EXE, ['--no-defaults', '-uroot', '--skip-password', '-h127.0.0.1', '-P3399', '--default-character-set=utf8mb4', DB], { input })
  if (r.status) throw new Error(String(r.stderr))
}
const dump = fs.readFileSync(`${LAB}/test.sql`)
// Optional reviewed schema changes applied after every restore (same variable as lab.sh restore_db).
const changes = (process.env.LAB_SCHEMA_CHANGES ?? '').split(/\s+/).filter(Boolean)
  .map((c) => fs.readFileSync(new URL(`../../database-schema/changes/${c}.sql`, import.meta.url)))
if (changes.length) changes.unshift(fs.readFileSync(new URL('./feature-drop-new.sql', import.meta.url)))
const run = (cmd, args, env = {}) => spawnSync(cmd, args, { cwd: B, encoding: 'utf8', env: { ...process.env, ...env } })
const errors = []
const seed = (script, ...args) => {
  const r = run(script.endsWith('.mjs') ? 'node' : 'php', [`scripts/${script}`, ...args])
  if (r.status) errors.push(`${script}: ${(r.stderr + r.stdout).replace(/\s+/g, ' ').slice(0, 220)}`)
}

const ALL = ['--manager', '--chair', '--paper', '--attendee', '--attendee-login', '--fixture-qr-token']
const dep = (...flags) => ({ P }) => P.forEach((m) => seed('seed-notification-dependencies-contract.php', m, ...flags))
const each = (P, sql) => P.forEach((m) => root(sql.replaceAll('$CONF', `(SELECT id FROM conferences WHERE slug='notif-${m}-open')`).replaceAll('$M', m)))
const user = (email) => `(SELECT id FROM users WHERE email='${email}')`
const e2eConf = `(SELECT id FROM conferences WHERE slug='e2e-conf')`
// A live session in e2e-conf, chaired by the seeded chair.
const liveSession = () => root(`SET @s=UUID(), @r=UUID();
  INSERT INTO rooms (id,conference_id,name) VALUES (@r,${e2eConf},'Contract Hall');
  INSERT INTO conference_sessions (id,conference_id,room_id,title,starts_at,ends_at,status) VALUES (@s,${e2eConf},@r,'Contract session',UTC_TIMESTAMP(3),DATE_ADD(UTC_TIMESTAMP(3), INTERVAL 1 HOUR),'published');
  INSERT INTO session_chairs (session_id,user_id) VALUES (@s,${user('e2e-chair@example.com')});`)
// The seeded e2e-conf has fixed dates (2026-12-11..14); scenarios that post as a participant need it running today.
// Yesterday..tomorrow (UTC dates) contains "today" in every conference time zone, whatever the current date.
const ongoingE2eConf = () => root(`UPDATE conferences SET start_date=DATE_SUB(UTC_DATE(), INTERVAL 1 DAY), end_date=DATE_ADD(UTC_DATE(), INTERVAL 1 DAY) WHERE slug='e2e-conf';`)
const preview = ({ P }) => seed('seed-certificate-preview-contract.php', ...P)
const readCert = ({ P }) => seed('seed-certificate-read-contract.php', ...P)
const speaker = ({ P }) => each(P, `INSERT INTO conference_speakers (conference_id,user_id,full_name) VALUES ($CONF,${user('e2e-chair@example.com')},'E2E Chair');`)
// Chair login as staff also needs the approved role request that the real invitation flow would create.
const staffRole = ({ P }) => each(P, `INSERT IGNORE INTO role_requests (user_id,conference_id,role_code,status,reviewed_by,reviewed_at) VALUES (${user('e2e-chair@example.com')},$CONF,'staff','approved',${user('e2e-convenor@example.com')},NOW(3));`)
const M = (script) => (c) => seed(script, c.M)
const S = (script, ...a) => (c) => seed(script, c.stamp, ...a)
// Scenarios that continue from another scenario's result, on the same conference.
const after = (file) => (c) => {
  const r = run('node', ['tests/contract/run.mjs', `tests/contract/scenarios/${file}`], c.env)
  if (!/(\d+)\/\1 steps identical/.test(r.stdout)) errors.push(`prerequisite ${file}: ${r.stdout.trim().split('\n').pop()}`)
}
const owner = [(c) => c.P.forEach((m) => seed('seed-me-notifications-contract.php', m, '--read-fixtures'))]
const certBase = [dep(), preview, staffRole, speaker]

const recipes = {
  '10-': [() => seed('seed-auth-contract.php')],
  '20-': [() => seed('seed-auth-contract.php'), S('seed-public-invitations-contract.php')],
  '35-': [() => seed('seed-me-notifications-contract.php', 'mestamp01', '--read-fixtures')],
  '30-': owner, '31-': owner, '32-': owner, '33-': owner,
  // Its second scenario (index 1) needs the conference with one confirmed registration.
  '94-': [dep(...ALL), ({ stamp }) => dep(...ALL)({ P: [`zn${stamp}1`, `zp${stamp}1`] })],
  '92-': [(c) => c.P.forEach((m) => seed('seed-programme-pdf-contract.php', m))],
  '97-': [M('seed-email-webhook-fixtures.mjs')],
  '98-': [M('seed-publication-fixtures.mjs')],
  '99-archive': [M('seed-archive-contract.mjs')],
  '99-bulk': [M('seed-bulk-email-contract.mjs')],
  '104-': [M('seed-feedback-contract.php')],
  '105-': [M('seed-registration-badges-contract.php')],
  '107-': [liveSession],
  '110-': [S('seed-audience-abstracts-contract.php')],
  '112-': [() => seed('seed-audience-certificate-progress.php', 'cert29zq')],
  '115-': [ongoingE2eConf, liveSession, () => seed('seed-audience-questions-read.php')],
  '116-': [S('seed-audience-questions-contract.php')],
  '117-': [M('seed-archive-contract.mjs'), (c) => ['zn', 'zp'].forEach((b) => {
    const key = `conference-reports/${b}${c.M}.pdf`
    root(`INSERT INTO conference_reports (conference_id,body_text,pdf_path,pdf_original_name) SELECT id,'Synthetic','${key}','report.pdf' FROM conferences WHERE slug='arc-zn${b}${c.M}' ON DUPLICATE KEY UPDATE pdf_path=VALUES(pdf_path),pdf_original_name=VALUES(pdf_original_name);`)
    for (const d of ['storage-files', 'storage-node-contract']) { fs.mkdirSync(`${B}/${d}/private/conference-reports`, { recursive: true }); fs.writeFileSync(`${B}/${d}/private/${key}`, '%PDF-1.4\n1 0 obj <<>> endobj\ntrailer <<>>\n%%EOF\n') }
  })],
  '119-': [dep(...ALL, '--registration-free'), ({ P }) => each(P, `UPDATE registration_categories SET code='general' WHERE conference_id=$CONF;`)],
  '128-': [dep('--paper', '--attendee', '--attendee-login'), ({ P }) => seed('mark-post-conference-contract-fixtures-ended.php', ...P)],
  '130-': [dep(), preview], '139-': [dep(), preview],
  '132-': [dep(), readCert], '133-': [dep(), readCert],
  '137-': [after('136-admin-user-lifecycle.mjs'), ({ P }) => P.forEach((m) => root(`
    INSERT IGNORE INTO conference_members (conference_id,user_id,role_code) VALUES (${e2eConf},${user(`admin-lifecycle-${m}@example.com`)},'author');
    UPDATE role_requests SET status='approved',reviewed_by=${user('e2e-convenor@example.com')},reviewed_at=NOW(3) WHERE user_id=${user(`admin-lifecycle-${m}@example.com`)};`))],
  '138-': certBase,
  '140-': [dep(), readCert, after('133-certificate-release.mjs')],
  '141-': [dep(), speaker, ({ P }) => each(P, `SET @t=UUID(), @s=UUID();
    INSERT INTO conference_tracks (id,conference_id,name) VALUES (@t,$CONF,'Contract track');
    INSERT INTO submissions (id,conference_id,track_id,title,abstract,status,created_by) VALUES (@s,$CONF,@t,'Review portal paper','Synthetic.','accepted',${user('e2e-author@example.com')});
    INSERT INTO submission_authors (submission_id,user_id,author_order,full_name,email,is_corresponding) VALUES (@s,${user('e2e-author@example.com')},1,'E2E Author','e2e-author@example.com',TRUE);`)],
  '142-': [...certBase, after('138-certificate-issuance.mjs')],
  '143-': [...certBase, after('138-certificate-issuance.mjs'), after('142-certificate-release-notifications.mjs')],
  '144-': [dep(...ALL)], '145-': [dep()], '146-': [dep(...ALL)], '147-': [dep(...ALL)],
  '149-': [dep(...ALL, '--session-attendance')], '150-': [dep(...ALL)], '151-': [dep(...ALL)],
  '152-': [dep(...ALL, '--consented-files')], '153-': [S('seed-email-log-retry-contract.php')],
}
const extra = { 'cert-': 'seed-audience-certificate-progress.php' }
// Without a recipe, try the fixture sets the dependency seeder offers until one fits.
const variants = [[], ALL, ['--manager'], ['--paper'], ['--manager', '--attendee', '--attendee-login', '--fixture-qr-token'], [...ALL, '--registration-free'],
  ['--paper', '--attendee', '--attendee-login'], ['--paper', '--attendee', '--attendee-login', '--registration-free']]

const want = process.argv.slice(2)
const done = new Set(fs.existsSync(PASSED) ? fs.readFileSync(PASSED, 'utf8').split(/\r?\n/) : [])
let n = 0
for (const f of fs.readdirSync(DIR).filter((x) => x.endsWith('.mjs') && (want.length ? want.some((w) => x.startsWith(w)) : !done.has(x))).sort()) {
  const src = fs.readFileSync(`${DIR}/${f}`, 'utf8')
  const key = Object.keys(recipes).find((k) => f.startsWith(k))
  const tries = key ? [recipes[key]] : src.includes('notif-') ? variants.map((v) => [dep(...v)]) : [[]]
  // Some seeders pad tokens to a fixed length, so the marker length has to match the scenario.
  const pad = src.match(/\/verify\/\$RUN(x+)/)?.[1].length
  let best = null
  for (const steps of tries) {
    root(dump); for (const c of changes) root(c); errors.length = 0
    let stamp = 'k' + Date.now().toString(36).slice(-4) + (n++ % 36).toString(36)
    if (pad) stamp = stamp.padEnd(32 - pad - 3, 'q')
    const c = { stamp, M: `${stamp}0`, P: [`zn${stamp}0`, `zp${stamp}0`] }
    c.env = { STAMP: stamp, NODE_BASE: process.env.REFERENCE ?? 'http://127.0.0.1:4100', PHP_BASE: 'http://127.0.0.1:4200', PHP_PEER_BASE: 'http://127.0.0.1:4201', PHP_ME_BROWSER_STAMP: 'mestamp01' }
    for (const s of steps) s(c)
    for (const [k, s] of Object.entries(extra)) if (!key && src.includes(`${k}$RUN`)) seed(s, stamp)
    const r = run('node', ['tests/contract/run.mjs', `tests/contract/scenarios/${f}`], c.env)
    const m = r.stdout.match(/(\d+)\/(\d+) steps identical/)
    const res = { ok: m ? +m[1] : 0, total: m ? +m[2] : -1, errors: [...errors], out: r.stdout + r.stderr }
    if (!best || res.ok > best.ok) best = res
    if (m && m[1] === m[2]) break
  }
  const pass = best.ok === best.total
  if (pass && !process.env.REFERENCE && !done.has(f)) { fs.appendFileSync(PASSED, f + '\n'); done.add(f) }
  const line = `${pass ? 'PASS' : 'FAIL'} ${f} ${best.ok}/${best.total}${best.errors.length ? ' | ' + best.errors.join(' | ') : ''}`
  console.log(line); fs.appendFileSync(RESULTS, line + '\n')
  if (!pass) fs.writeFileSync(`${LAB}/logs/contract-${f}.log`, best.out)
}
console.log(`${done.size - (done.has('') ? 1 : 0)} scenarios passed so far`)
