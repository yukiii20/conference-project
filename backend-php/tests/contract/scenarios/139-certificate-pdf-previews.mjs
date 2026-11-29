const password = 'Str0ng!Pass1'
const slug = 'notif-$RUN-open'
const conf = '/api/conferences/{{conf}}'
const layout = { name: { y: 260, font_size: 48, color: '#1A1A1A' }, texts: { title: 'SYNTHETIC PREVIEW' }, show: { logo: false } }

export default [{ name: 'certificate template and unsaved preview PDFs', steps: [
  { path: '/api/conferences/' + slug, expectStatus: 200, save: { conf: 'conference.id' } },
  { method: 'POST', path: '/api/auth/login', as: 'convenor', body: { email: 'e2e-convenor@example.com', password, role: 'convenor', conference: slug }, expectStatus: 200 },
  { method: 'POST', path: conf + '/certificate-templates', as: 'convenor', body: { certificate_type: 'staff', name: 'Synthetic preview', layout, signatories: [], is_active: false }, expectStatus: 201, save: { templateId: 'id' } },
  { path: conf + '/certificate-templates/{{templateId}}/preview.pdf', as: 'convenor', expectStatus: 200, documentSummary: 'pdf', pdfLayout: true, expectDocumentSubset: { pages: 1 } },
  { method: 'POST', path: conf + '/certificate-templates/preview.pdf', as: 'convenor', body: { certificate_type: 'staff', template_id: '{{templateId}}', layout, signatories: [{ name: 'Synthetic Convenor', title: 'Convenor' }] }, expectStatus: 200, documentSummary: 'pdf', pdfLayout: true, expectDocumentSubset: { pages: 1 } },
]}]
