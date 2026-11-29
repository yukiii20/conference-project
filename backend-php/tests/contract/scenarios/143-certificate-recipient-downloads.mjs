const password = 'Str0ng!Pass1'
const slug = 'notif-$RUN-open'
const conf = '/api/conferences/{{conferenceId}}'

export default [{ name: 'released certificate ownership, public verification and PDF downloads', steps: [
  { path: '/api/conferences/' + slug, expectStatus: 200, save: { conferenceId: 'conference.id' } },
  { method: 'POST', path: '/api/auth/login', as: 'recipient', body: { email: 'e2e-chair@example.com', password, role: 'staff', conference: slug }, expectStatus: 200 },
  { path: conf + '/my-certificates', as: 'recipient', expectStatus: 200, expectJson: { 'certificates.length': 2 }, save: { certificateId: 'certificates.0.id', verificationToken: 'certificates.0.verification_token' } },
  { path: '/api/verify/{{verificationToken}}', expectStatus: 200, expectJson: { 'result.valid': true, 'result.status': 'issued', 'result.downloadable': true } },
  { path: conf + '/certificates/{{certificateId}}/download', as: 'recipient', expectStatus: 200, documentSummary: 'pdf', pdfLayout: true, expectDocumentSubset: { pages: 1 } },
  { path: '/api/verify/{{verificationToken}}/pdf', expectStatus: 200, documentSummary: 'pdf', pdfLayout: true, expectDocumentSubset: { pages: 1 } },
]}]
