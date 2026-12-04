// Checks every email the browser tests produced (caught locally by smtp-sink): recipients, placeholders,
// link addresses, encoding and missing values. Usage: node check-mail.mjs <folder with .eml files>
import fs from 'node:fs'
import path from 'node:path'
const root = process.argv[2], problems = [], subjects = {}
const decode = (body, enc) => /base64/i.test(enc) ? Buffer.from(body.replace(/\s/g, ''), 'base64').toString() : /quoted/i.test(enc)
  ? Buffer.from(body.replace(/=\r?\n/g, '').replace(/=([0-9A-F]{2})/gi, (_, h) => String.fromCharCode(parseInt(h, 16))), 'latin1').toString() : body
const header = (head, name) => (head.match(new RegExp(String.raw`^${name}:\s*((?:.*)(?:\r?\n[ \t].*)*)`, 'im'))?.[1] ?? '').replace(/\r?\n[ \t]+/g, ' ')
const word = (s) => s.replace(/\?=\s+=\?/g, '?==?').replace(/=\?utf-8\?([bq])\?(.*?)\?=/gi, (_, e, t) => /b/i.test(e) ? Buffer.from(t, 'base64').toString() : decode(t.replace(/_/g, ' '), 'quoted'))
function parts(raw) {
  const i = raw.search(/\r?\n\r?\n/), head = raw.slice(0, i), body = raw.slice(i).replace(/^\r?\n\r?\n/, '')
  const b = header(head, 'Content-Type').match(/boundary="?([^";]+)/)?.[1]
  return b ? body.split(`--${b}`).slice(1, -1).flatMap((p) => parts(p.replace(/^\r?\n/, ''))) : [[header(head, 'Content-Type') || 'text/plain', /^text/i.test(header(head, 'Content-Type') || 'text') ? decode(body, header(head, 'Content-Transfer-Encoding')) : '']]
}
let n = 0
for (const f of fs.readdirSync(root, { recursive: true }).filter((x) => String(x).endsWith('.eml'))) {
  const raw = fs.readFileSync(path.join(root, f), 'utf8'), head = raw.slice(0, raw.search(/\r?\n\r?\n/)); n++
  const subject = word(header(head, 'Subject')), to = header(head, 'To'), text = parts(raw).map((p) => p[1]).join('\n')
  const bad = (why) => problems.push(`${f}: ${why} [${subject}]`)
  subjects[subject.replace(/\b[A-Z0-9-]*\d{3,}\w*\b/g, '#')] = (subjects[subject.replace(/\b[A-Z0-9-]*\d{3,}\w*\b/g, '#')] ?? 0) + 1
  if (!subject.trim()) bad('empty subject')
  if (!/@(example\.com|test\.local)/.test(to)) bad(`unexpected recipient ${to}`)
  if (!header(head, 'Message-ID')) bad('no Message-ID')
  if (text.trim().length < 40) bad('almost empty body')
  for (const [re, why] of [[/\{\{|\}\}/, 'unfilled placeholder'], [/\b(undefined|null|NaN)\b|\[object|Invalid Date/, 'missing value'], [/Ã.|â€/, 'broken characters']]) if (re.test(subject + text)) bad(`${why}: ${(subject + text).match(re)[0]}`)
  for (const u of text.matchAll(/https?:\/\/[^\s"'<>)]+/g)) if (!/^http:\/\/localhost:5273(\/|$)/.test(u[0])) bad(`link to another address: ${u[0]}`)
}
console.log(`${n} emails, ${problems.length} problems`)
for (const [s, c] of Object.entries(subjects)) console.log(`  ${c} x ${s}`)
for (const p of problems) console.log('PROBLEM ' + p)
process.exit(problems.length ? 1 : 0)
