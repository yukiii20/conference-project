import { createRequire } from 'node:module'

const requireServer = createRequire(new URL('../../../../server/package.json', import.meta.url))
const { PDFDocument } = requireServer('pdf-lib')
const JSZip = requireServer('jszip')

const pdf = await PDFDocument.create()
pdf.addPage([612, 792])
pdf.setAuthor('Private Synthetic Author')
pdf.setCreator('Synthetic Creator')
pdf.setProducer('Synthetic Producer')
pdf.setSubject('Identity must be removed')
pdf.setKeywords(['synthetic'])
const pdfBytes = Buffer.from(await pdf.save())

const docx = new JSZip()
docx.file('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>')
docx.file('_rels/.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>')
docx.file('word/document.xml', '<?xml version="1.0"?><w:document xmlns:w="urn:word"><w:body><w:ins w:author="Private Synthetic Author" w:date="2026-01-01T00:00:00Z"><w:r><w:t>Visible document text</w:t></w:r></w:ins></w:body></w:document>')
docx.file('docProps/core.xml', '<?xml version="1.0"?><cp:coreProperties xmlns:cp="urn:core" xmlns:dc="urn:dc"><dc:creator>Private Synthetic Author</dc:creator><cp:lastModifiedBy>Private Synthetic Author</cp:lastModifiedBy></cp:coreProperties>')
const docxBytes = await docx.generateAsync({ type: 'nodebuffer', compression: 'DEFLATE' })

const password = 'Str0ng!Pass1'
const conference = 'notif-$RUN-open'
const slug = '/api/conferences/notif-$RUN-open'
const conf = '/api/conferences/{{conf}}'
const submission = '/api/submissions/{{submission}}'
const author = { as: 'author' }
const fixtureEmail = 'submissionfiles-$RUN@example.test'
const draft = { track_id: '{{track}}', title: 'Private file contract', abstract: 'Synthetic PDF and Word file verification.' }

export default [{
  name: 'private submission files, versions, authorization and anonymization',
  steps: [
    { path: slug, save: { conf: 'conference.id' }, expectStatus: 200 },
    { method: 'POST', path: '/api/auth/login', as: 'convenor', body: { email: 'e2e-convenor@example.com', password, role: 'convenor', conference }, expectStatus: 200 },
    { method: 'POST', path: conf + '/tracks', as: 'convenor', body: { name: 'Private file track' }, expectStatus: 201, save: { track: 'id' } },
    { method: 'POST', path: '/api/auth/register', body: { full_name: 'Submission Files Author', email: fixtureEmail, password, phone: '9877777777', requested_role: 'author', conference_id: '{{conf}}' }, expectStatus: 201 },
    { path: conf + '/role-requests?status=pending', as: 'convenor', expectStatus: 200, save: { roleRequest: 'requests.0.id' } },
    { method: 'POST', path: '/api/role-requests/{{roleRequest}}/approve', as: 'convenor', expectStatus: 200 },
    { method: 'POST', path: '/api/auth/login', ...author, body: { email: fixtureEmail, password, role: 'author', conference }, expectStatus: 200 },
    { method: 'POST', path: conf + '/submissions', ...author, body: draft, expectStatus: 201, save: { submission: 'id' } },
    { method: 'POST', path: submission + '/files/abstract', ...author, file: { base64: pdfBytes.toString('base64'), type: 'application/pdf', name: 'private/../Sharma_private.pdf' }, expectStatus: 201, save: { firstFile: 'id' }, expectJson: { version: 1, original_filename: 'Sharma_private.pdf', mime_type: 'application/pdf' } },
    { method: 'POST', path: submission + '/files/abstract', ...author, file: { base64: pdfBytes.toString('base64'), type: 'application/pdf', name: 'Second version.pdf' }, expectStatus: 201, save: { secondFile: 'id' }, expectJson: { version: 2, original_filename: 'Second version.pdf' } },
    { method: 'POST', path: submission + '/files/abstract', ...author, file: { base64: pdfBytes.toString('base64'), type: 'application/pdf', name: 'Concurrent version.pdf' }, concurrentStatuses: [201, 201] },
    { path: submission + '/files/{{firstFile}}/download', as: 'author', documentSummary: 'pdf', expectStatus: 200, expectDocument: { pages: 1, pageSize: { width: 612, height: 792 }, author: '', creator: '', producer: '', subject: '', hasXmp: false } },
    { path: submission + '/files/{{secondFile}}/download', as: 'author', documentSummary: 'pdf', expectStatus: 200, expectDocument: { pages: 1, pageSize: { width: 612, height: 792 }, author: '', creator: '', producer: '', subject: '', hasXmp: false } },
    { method: 'POST', path: submission + '/files/abstract', ...author, file: { base64: docxBytes.toString('base64'), type: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', name: 'Word file.docx' }, expectStatus: 201, save: { wordFile: 'id' }, expectJson: { version: 3, mime_type: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' } },
    { path: submission + '/files/{{wordFile}}/download', as: 'author', documentSummary: 'docx', expectStatus: 200, expectDocument: { core: '<?xml version="1.0"?><cp:coreProperties xmlns:cp="urn:core" xmlns:dc="urn:dc"><dc:creator></dc:creator><cp:lastModifiedBy></cp:lastModifiedBy></cp:coreProperties>', content: '<?xml version="1.0"?><w:document xmlns:w="urn:word"><w:body><w:ins w:author="Author" w:date="2026-01-01T00:00:00Z"><w:r><w:t>Visible document text</w:t></w:r></w:ins></w:body></w:document>' } },
    { method: 'POST', path: submission + '/files/abstract', ...author, file: { base64: Buffer.from('not a PDF document').toString('base64'), type: 'application/pdf', name: 'invalid.pdf' }, expectStatus: 400 },
    { method: 'POST', path: submission + '/files/full_paper', ...author, file: { base64: Buffer.from('not a PDF document').toString('base64'), type: 'application/pdf', name: 'invalid.pdf' }, expectStatus: 400 },
    { method: 'POST', path: submission + '/files/unknown', ...author, file: { base64: pdfBytes.toString('base64'), type: 'application/pdf', name: 'paper.pdf' }, expectStatus: 400 },
    { path: submission + '/files/{{secondFile}}/download', expectStatus: 401 },
    { method: 'POST', path: '/api/auth/login', as: 'outside', body: { email: 'e2e-convenor@example.com', password, role: 'convenor', conference: 'e2e-conf' }, expectStatus: 200 },
    { path: submission + '/files/{{secondFile}}/download', as: 'outside', expectStatus: 403 },
    { path: submission + '/files/00000000-0000-4000-8000-000000000000/download', ...author, expectStatus: 404 },
  ],
}]
