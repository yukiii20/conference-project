// Contract test: runs the same scenarios against the Node backend (reference) and the PHP backend
// and diffs status, headers and JSON bodies after normalising the values that legitimately differ
// (generated ids, timestamps, tokens, per-run test data).
//
//   node tests/contract/run.mjs [scenario-file ...]      (default: every tests/contract/scenarios/*.mjs)
//   NODE_BASE=http://localhost:4100 PHP_BASE=http://127.0.0.1:4200
//
// Each backend gets its own cookie jars and its own RUN marker (written into emails / names the
// scenario creates), so both can run against the same seeded test database without colliding.
import fs from 'node:fs'
import path from 'node:path'
import { createRequire } from 'node:module'
import { fileURLToPath, pathToFileURL } from 'node:url'

const here = path.dirname(fileURLToPath(import.meta.url))
const NODE = process.env.NODE_BASE ?? 'http://localhost:4100'
const PHP = process.env.PHP_BASE ?? 'http://127.0.0.1:4200'
const requireServer = createRequire(new URL('../../../server/package.json', import.meta.url))
// Compression is configured at the Node/production proxy layer. The local Artisan
// server does not gzip, and fetch transparently decodes bodies while preserving headers.
const IGNORED_HEADERS = new Set(['date', 'connection', 'keep-alive', 'host', 'transfer-encoding', 'x-powered-by', 'content-encoding', 'content-length'])

const files = process.argv.slice(2).length
  ? process.argv.slice(2)
  : fs.readdirSync(path.join(here, 'scenarios')).filter((f) => f.endsWith('.mjs')).sort().map((f) => path.join(here, 'scenarios', f))

function makeClient(base, run) {
  const jars = {}
  const vars = {}
  return {
    run,
    vars,
    async send(step, target = base) {
      const jar = (jars[step.as ?? 'default'] ??= {})
      const sub = (v) => (typeof v === 'string' ? v.replaceAll('$RUN', run).replace(/\{\{(\w+)\}\}/g, (_, k) => vars[k] ?? '').replace(/\[\[template:(\w+)\]\]/g, (_, k) => String.fromCharCode(123, 123) + k + String.fromCharCode(125, 125)) : v)
      const deep = (v) => (Array.isArray(v) ? v.map(deep) : v && typeof v === 'object' ? Object.fromEntries(Object.entries(v).map(([k, x]) => [k, deep(x)])) : sub(v))
      const headers = { ...(step.headers ? deep(step.headers) : {}) }
      const cookie = Object.entries(jar).map(([k, v]) => `${k}=${v}`).join('; ')
      if (cookie) headers.cookie = cookie
      let body
      if (step.file) {
        body = new FormData()
        if (step.fields) for (const [key, value] of Object.entries(deep(step.fields))) body.append(key, String(value))
        const bytes = Buffer.from(step.file.base64, 'base64')
        body.append(step.file.field ?? 'file', new Blob([bytes], { type: step.file.type }), step.file.name ?? 'fixture.png')
      } else if (step.raw !== undefined) body = step.raw
      else if (step.body !== undefined) {
        body = JSON.stringify(deep(step.body))
        headers['content-type'] ??= 'application/json'
      }
      const path = sub(step.path)
      const requestUrl = /^https?:\/\//i.test(path) ? target + new URL(path).pathname : target + path
      const res = await fetch(requestUrl, { method: step.method ?? 'GET', headers, body, redirect: 'manual' })
      for (const c of res.headers.getSetCookie()) {
        const [pair] = c.split(';')
        const i = pair.indexOf('=')
        const name = pair.slice(0, i)
        const value = pair.slice(i + 1)
        if (value === '') delete jar[name]
        else jar[name] = value
      }
      const buf = Buffer.from(await res.arrayBuffer())
      // Node fetch transparently decodes gzip/deflate/br response bodies while retaining
      // Content-Encoding in the header map. Do not decompress the already decoded bytes again.
      const text = buf.toString('utf8')
      let json
      try {
        json = JSON.parse(text)
      } catch {
        json = undefined
      }
      if (step.save && json) for (const [k, p] of Object.entries(step.save)) vars[k] = p.split('.').reduce((o, key) => o?.[key], json)
      let image
      if (step.imageSummary) {
        const contentType = res.headers.get('content-type')
        const metadata = contentType?.startsWith('image/') ? await requireServer('sharp')(buf).metadata() : null
        image = { contentType, width: metadata?.width ?? null, height: metadata?.height ?? null }
        if (step.checkExif) image.hasExif = Boolean(metadata?.exif)
        if (step.expectQrPath) {
          const { BinaryBitmap, HybridBinarizer, QRCodeReader, RGBLuminanceSource } = requireServer('@zxing/library')
          const { data, info } = await requireServer('sharp')(buf).removeAlpha().toColourspace('b-w')
            .raw().toBuffer({ resolveWithObject: true })
          const bitmap = new BinaryBitmap(new HybridBinarizer(
            new RGBLuminanceSource(new Uint8ClampedArray(data), info.width, info.height),
          ))
          const decoded = new QRCodeReader().decode(bitmap).getText()
          if (new URL(decoded).pathname !== sub(step.expectQrPath)) throw new Error('QR did not encode the expected fixture path.')
        }
      }
      let document
      if (step.documentSummary === 'pdf' && res.ok) {
        const pdf = await requireServer('pdf-lib').PDFDocument.load(buf, { updateMetadata: false })
        document = {
          pages: pdf.getPageCount(),
          pageSize: pdf.getPage(0).getSize(),
          author: pdf.getAuthor() ?? '',
          creator: pdf.getCreator() ?? '',
          producer: pdf.getProducer() ?? '',
          subject: pdf.getSubject() ?? '',
          hasXmp: pdf.catalog.has(requireServer('pdf-lib').PDFName.of('Metadata')),
        }
      } else if (step.documentSummary === 'docx' && res.ok) {
        const zip = await requireServer('jszip').loadAsync(buf)
        const core = await zip.file('docProps/core.xml').async('string')
        const content = await zip.file('word/document.xml').async('string')
        document = { core, content }
      } else if (step.documentSummary === 'xlsx' && res.ok) {
        const ExcelJS = requireServer('exceljs')
        const workbook = new ExcelJS.Workbook()
        await workbook.xlsx.load(buf)
        const sheet = workbook.worksheets[0]
        const summarizeSheet = (current) => ({
          sheetName: current?.name ?? '',
          rowCount: current?.actualRowCount ?? 0,
          columnCount: current?.actualColumnCount ?? 0,
          rows: current ? Array.from({ length: current.actualRowCount }, (_, i) => Array.from(
            { length: current.actualColumnCount }, (_, j) => current.getRow(i + 1).getCell(j + 1).value ?? '',
          )) : [],
          widths: current ? current.columns.map((column) => column.width ?? null) : [],
          headerBold: current?.getCell(1, 1).font?.bold ?? false,
        })
        document = {
          sheetName: sheet?.name ?? '',
          rowCount: sheet?.actualRowCount ?? 0,
          columnCount: sheet?.actualColumnCount ?? 0,
          rows: sheet ? Array.from({ length: sheet.actualRowCount }, (_, i) => sheet.getRow(i + 1).values.slice(1)) : [],
          widths: sheet ? sheet.columns.map((column) => column.width ?? null) : [],
          headerBold: sheet?.getCell(1, 1).font?.bold ?? false,
        }
        if (step.allSheets) {
          const sheets = workbook.worksheets.map(summarizeSheet)
          document = { ...sheets[0], sheetNames: workbook.worksheets.map((current) => current.name), sheets }
        }
      }
      const hdrs = {}
      res.headers.forEach((v, k) => {
        if (!IGNORED_HEADERS.has(k)) hdrs[k] = k === 'set-cookie' ? res.headers.getSetCookie() : v
      })
      return { status: res.status, headers: hdrs, text, json, image, document }
    },
  }
}

const UUID = /[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/gi
const UUID_KEY = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i
const ISO = /\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{3})?Z/g

function normalizeString(s, run) {
  return s
    .replaceAll(run, '<RUN>')
    .replaceAll(run.toUpperCase(), '<RUN>')
    .replace(UUID, '<uuid>')
    .replace(ISO, '<ts>')
    .replace(/DTSTAMP:\d{8}T\d{6}Z/g, 'DTSTAMP:<timestamp>')
    .replace(/token=[A-Za-z0-9_-]{20,}/g, 'token=<token>')
    .replace(/(\/archive\/papers\/[^/?]+\/file\?expires=)\d+(&sig=)[A-Za-z0-9_-]+/g, '$1<expiry>$2<signature>')
    .replace(/\/calendar\/[a-f0-9]{64}\.ics/gi, '/calendar/<token>.ics')
}

function normalize(v, run) {
  if (typeof v === 'string') return normalizeString(v, run)
  if (Array.isArray(v)) return v.map((x) => normalize(x, run))
  if (v && typeof v === 'object') {
    const out = {}
    for (const k of Object.keys(v)) {
      // Certificate verification links are generated independently by each backend.
      // Preserve the field and test the token through the follow-up verification requests.
      // Covers both the 32-hex deterministic contract-fixture tokens and the real
      // 32-char url-safe base64 tokens issued by Crypto::generateUrlSafeToken(32).
      if (k === 'verification_token' && typeof v[k] === 'string' && /^[0-9A-Za-z_-]{32}$/.test(v[k])) {
        out[k] = '<verification-token>'
        continue
      }
      // Feedback validation maps question UUIDs to field errors. The question
      // identities are independently generated in the Node/PHP fixture pair;
      // retain and compare each message while removing only those key values.
      if (k === 'fields' && v[k] && typeof v[k] === 'object' && !Array.isArray(v[k]) && Object.keys(v[k]).every((key) => UUID_KEY.test(key))) {
        out[k] = Object.values(v[k]).sort()
        continue
      }
      out[k] = ['uptime_seconds', 'latency_ms'].includes(k) && typeof v[k] === 'number' ? '<n>' : normalize(v[k], run)
    }
    return out
  }
  return v
}

// Intentional PHP-only additions to the email log (2026-12-06, PARITY_REPORT.md): extra fields for the email page
// and three derived status filters; the email outcome in convenor-invite answers. The frozen Node reference has none
// of them; everything else is compared.
function withoutPhpEmailLogAdditions(body, step) {
  // Convenor invitations are sent at once in PHP (2026-12-06), and the answer says what happened to the email.
  if (/\/convenor-invite$/.test(step.path ?? '') && step.method === 'POST' && body && typeof body === 'object') delete body.email
  if (/\/email-log(\?|$)/.test(step.path ?? '') && (step.method ?? 'GET') === 'GET' && body && typeof body === 'object') {
    delete body.page_size
    delete body.total
    for (const row of Array.isArray(body.entries) ? body.entries : []) {
      delete row.updated_at
      delete row.next_attempt_at
      delete row.held
    }
    const field = body.error?.fields
    if (field && typeof field.status === 'string') field.status = field.status.replace('|"retrying"|"failed_final"|"waiting"', '')
  }
  return body
}

function normalizeBody(response, step, run) {
  if (step.imageSummary) return response.image
  if (step.documentSummary && response.document !== undefined) {
    if (step.pdfLayout && step.documentSummary === 'pdf') return {
      pages: response.document.pages,
      // PDF libraries serialize standard page formats at slightly different float precision
      // (for example 595.28 pt versus 595.276 pt for A4 landscape). Compare to 0.01 pt.
      pageSize: Object.fromEntries(Object.entries(response.document.pageSize).map(([key, value]) => [key, Math.round(value * 100) / 100])),
    }
    if (step.documentSummary === 'xlsx' && response.document?.rows) {
      // XLSX stores omitted cells and explicit empty-string cells identically
      // for consumers; normalize those parser representations only.
      const normalizeRows = (document) => document.rows.map((row) => Array.from(
        { length: Math.max(row.length, document.columnCount ?? 0) }, (_, index) => normalize(row[index] ?? '', run),
      ))
      return { ...response.document, rows: normalizeRows(response.document), ...(response.document.sheets
        ? { sheets: response.document.sheets.map((document) => ({ ...document, rows: normalizeRows(document) })) }
        : {}) }
    }
    return response.document
  }
  if (response.json === undefined) return normalizeString(response.text, run)
  const body = normalize(response.json, run)
  if (step.generatedRegistrationNumber && typeof body.registration_number === 'string') {
    const match = body.registration_number.match(/-R(\d{4})$/)
    body.registration_number = match ? `<conference>-R${match[1]}` : '<invalid-registration-number>'
  }
  if (step.globalQuota && body?.quota) {
    body.quota.usedToday = '<ambient-global-usage>'
    body.quota.remainingToday = '<ambient-global-usage>'
  }
  withoutPhpEmailLogAdditions(body, step)
  if (step.generatedIds && Array.isArray(body[step.generatedIds])) {
    for (const row of body[step.generatedIds]) {
      if (Number.isSafeInteger(row.id) && row.id > 0) row.id = '<id>'
    }
  }
  return body
}

// Resolve scenario variables in expected JSON assertions as well as in
// requests. Keep a whole-value variable in its original JSON type so numeric
// and boolean assertions remain strict.
function resolveExpected(value, client) {
  if (typeof value === 'string') {
    const exact = value.match(/^\{\{(\w+)\}\}$/)
    if (exact && Object.hasOwn(client.vars, exact[1])) return client.vars[exact[1]]
    return value.replaceAll('$RUN', client.run).replace(/\{\{(\w+)\}\}/g, (_, key) => String(client.vars[key] ?? ''))
  }
  if (Array.isArray(value)) return value.map((item) => resolveExpected(item, client))
  if (value && typeof value === 'object') return Object.fromEntries(Object.entries(value).map(([key, item]) => [key, resolveExpected(item, client)]))
  return value
}

function isSubset(expected, actual) {
  if (expected && actual && typeof expected === 'object' && typeof actual === 'object') {
    return Object.entries(expected).every(([key, value]) => isSubset(value, actual[key]))
  }
  return JSON.stringify(expected) === JSON.stringify(actual)
}

function normalizeHeaders(h, run, rawBodiesEqual) {
  const out = {}
  for (const [k, v] of Object.entries(h)) {
    if (k === 'etag' && !rawBodiesEqual) out[k] = '<etag>'
    else if (k === 'content-length' && !rawBodiesEqual) out[k] = '<len>'
    else if (k === 'last-modified') out[k] = '<date>'
    else if (k === 'vary') out[k] = String(v).split(',').map((x) => x.trim()).filter((x) => x.toLowerCase() !== 'accept-encoding').sort().join(', ')
    else if (k === 'set-cookie')
      out[k] = v.map((c) => c.replace(/^(\w+)=[^;]+/, '$1=<value>').replace(/Expires=[^;]+/, 'Expires=<date>'))
    else if (k === 'ratelimit-reset' || k === 'retry-after') out[k] = '<s>'
    else out[k] = normalizeString(String(v), run)
  }
  return out
}

function diff(a, b, p = '') {
  if (JSON.stringify(a) === JSON.stringify(b)) return []
  if (a && b && typeof a === 'object' && typeof b === 'object' && Array.isArray(a) === Array.isArray(b)) {
    const keys = [...new Set([...Object.keys(a), ...Object.keys(b)])]
    const keyOrder = Array.isArray(a) || JSON.stringify(Object.keys(a)) === JSON.stringify(Object.keys(b)) ? [] : [`${p || '.'}: key order ${JSON.stringify(Object.keys(a))} vs ${JSON.stringify(Object.keys(b))}`]
    return [...keyOrder, ...keys.flatMap((k) => diff(a[k], b[k], `${p}.${k}`))]
  }
  return [`${p || '.'}: node=${JSON.stringify(a)} php=${JSON.stringify(b)}`]
}

// These scenarios create accounts and change data: refuse any server without the seeded test conference.
for (const base of [NODE, PHP]) {
  const seeded = await fetch(base + '/api/conferences/e2e-conf').then((r) => r.status === 200, () => false)
  if (!seeded) {
    throw new Error('Refusing to run: ' + base + ' is not a seeded contract server (no e2e-conf conference).')
  }
}

let failures = 0
let total = 0
for (const file of files) {
  const { default: scenarios } = await import(pathToFileURL(path.resolve(file)).href)
  for (const scenario of scenarios) {
    const stamp = process.env.STAMP ? `${process.env.STAMP}${scenarios.indexOf(scenario)}` : Date.now().toString(36)
    const node = makeClient(NODE, `zn${stamp}`)
    const php = makeClient(PHP, `zp${stamp}`)
    for (const [i, step] of scenario.steps.entries()) {
      total++
      const label = `${path.basename(file)} > ${scenario.name} > #${i + 1} ${step.method ?? 'GET'} ${step.path}`
      if (step.concurrentStatuses) {
        if (!process.env.PHP_PEER_BASE) throw new Error('PHP_PEER_BASE must point to a second isolated PHP server.')
        const runBoth = async (client, peer) => (await Promise.all([client.send(step), client.send(step, peer)]))
          .sort((a, b) => a.status - b.status)
          .map((response) => ({ status: response.status, body: normalizeBody(response, step, client.run) }))
        const nodeResults = await runBoth(node, NODE)
        const phpResults = await runBoth(php, process.env.PHP_PEER_BASE)
        const problems = [
          ...diff(step.concurrentStatuses, nodeResults.map(({ status }) => status), 'expected concurrent statuses'),
          ...diff(nodeResults, phpResults, 'concurrent results'),
        ]
        if (problems.length) {
          failures++
          console.log(`FAIL ${label}\n   ${problems.join('\n   ')}`)
        }
        continue
      }
      const [a, b] = [await node.send(step), await php.send(step)]
      const rawEqual = (step.method ?? 'GET') !== 'HEAD' && a.text === b.text
      const left = { status: a.status, headers: normalizeHeaders(a.headers, node.run, rawEqual), body: step.sharedState ? withoutPhpEmailLogAdditions(a.json, step) : normalizeBody(a, step, node.run) }
      const right = { status: b.status, headers: normalizeHeaders(b.headers, php.run, rawEqual), body: step.sharedState ? withoutPhpEmailLogAdditions(b.json, step) : normalizeBody(b, step, php.run) }
      const problems = diff(left, right)
      if (step.imageSummary) problems.push(...diff(a.image, b.image, 'image'))
      if (step.expectImage) problems.push(...diff(step.expectImage, a.image, 'expected image'))
      if (step.expectDocument) problems.push(...diff(step.expectDocument, a.document, 'expected document'))
      if (step.expectDocumentSubset && !isSubset(step.expectDocumentSubset, a.document)) problems.push('Node document did not contain the expected summary fields')
      if (step.globalQuota) {
        for (const [label, response] of [['Node', a], ['PHP', b]]) {
          const quota = response.json?.quota
          if (!quota || quota.dailyLimit !== 300 || quota.usedToday + quota.remainingToday !== quota.dailyLimit) problems.push(`${label} global quota response was internally inconsistent`)
        }
      }
      if (step.generatedRegistrationNumber) {
        for (const [label, response] of [['Node', a], ['PHP', b]]) {
          if (!/^[A-Z0-9]+-R0001$/.test(response.json?.registration_number ?? '')) problems.push(`${label} registration number did not use the first conference sequence`)
        }
      }
      if (step.expectStatus && a.status !== step.expectStatus) problems.unshift(`node returned ${a.status}, scenario expects ${step.expectStatus}`)
      if (step.expectJson) {
        for (const [jsonPath, expected] of Object.entries(step.expectJson)) {
          const actual = jsonPath.split('.').reduce((value, key) => value?.[key], a.json)
          const resolvedExpected = resolveExpected(expected, node)
          if (JSON.stringify(actual) !== JSON.stringify(resolvedExpected)) problems.unshift(`Node JSON assertion failed at ${jsonPath}`)
        }
      }
      if (problems.length) {
        failures++
        console.log(`FAIL ${label}`)
        for (const line of problems.slice(0, 15)) console.log(`   ${line}`)
      } else if (process.env.VERBOSE) console.log(`ok   ${label}`)
    }
  }
}
console.log(`\n${total - failures}/${total} steps identical`)
process.exit(failures ? 1 : 0)
