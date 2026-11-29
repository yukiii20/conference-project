const password = 'Str0ng!Pass1'
const slug = 'notif-$RUN-open'
const conf = '/api/conferences/{{conf}}'

export default [{ name: 'certificate issuance, idempotency and private PDF output', steps: [
  { path: '/api/conferences/' + slug, expectStatus: 200, save: { conf: 'conference.id' } },
  { method: 'POST', path: '/api/auth/login', as: 'convenor', body: { email: 'e2e-convenor@example.com', password, role: 'convenor', conference: slug }, expectStatus: 200 },
  { method: 'POST', path: '/api/auth/login', as: 'chair', body: { email: 'e2e-chair@example.com', password, role: 'staff', conference: slug }, expectStatus: 200 },
  { method: 'POST', path: conf + '/certificates/generate', as: 'unauthenticated', body: { certificate_type: 'staff' }, expectStatus: 401 },
  { method: 'POST', path: conf + '/certificates/generate', as: 'chair', body: { certificate_type: 'staff' }, expectStatus: 403 },
  { method: 'POST', path: conf + '/certificates/generate', as: 'convenor', body: { certificate_type: 'bad' }, expectStatus: 400 },
  { method: 'POST', path: '/api/conferences/notif-$RUN-draft/certificates/generate', as: 'convenor', body: { certificate_type: 'staff' }, expectStatus: 403 },
  { method: 'POST', path: conf + '/certificates/generate', as: 'convenor', body: { certificate_type: 'staff' }, expectStatus: 200, expectJson: { issued: 1, skipped: 1 } },
  { method: 'POST', path: conf + '/certificates/generate', as: 'convenor', body: { certificate_type: 'staff' }, expectStatus: 200, expectJson: { issued: 0, skipped: 2 } },
  { path: conf + '/certificates', as: 'convenor', expectStatus: 200, expectJson: { 'certificates.length': 2 }, save: { certificateId: 'certificates.0.id' } },
  { path: conf + '/certificates/{{certificateId}}/download', as: 'convenor', expectStatus: 200, documentSummary: 'pdf', pdfLayout: true, expectDocumentSubset: { pages: 1 } },
]}]
