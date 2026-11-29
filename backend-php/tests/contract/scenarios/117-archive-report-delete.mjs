const password = 'Str0ng!Pass1'
const slug = 'arc-zn$RUN'
const conf = '/api/conferences/{{conferenceId}}'

export default [{
  name: 'conference report PDF deletion, authorization and repeat behavior',
  steps: [
    { path: '/api/conferences/' + slug, expectStatus: 200, save: { conferenceId: 'conference.id', conferenceSlug: 'conference.slug' } },
    { method: 'POST', path: '/api/auth/login', as: 'author', body: { email: 'e2e-author@example.com', password, role: 'author', conference: '{{conferenceSlug}}' }, expectStatus: 200 },
    { path: conf + '/conference-report', as: 'author', expectStatus: 403 },
    { method: 'DELETE', path: conf + '/conference-report/pdf', as: 'anonymous', expectStatus: 401 },
    { method: 'DELETE', path: conf + '/conference-report/pdf', as: 'author', expectStatus: 403 },
    { method: 'POST', path: '/api/auth/admin-login', as: 'admin', body: { email: 'e2e-admin@example.com', password }, expectStatus: 200 },
    { path: conf + '/conference-report/pdf', as: 'admin', expectStatus: 200 },
    { method: 'DELETE', path: conf + '/conference-report/pdf', as: 'admin', expectStatus: 200 },
    { path: conf + '/conference-report', as: 'admin', expectStatus: 200, expectJson: { 'report.has_pdf': false, 'report.pdf_original_name': null } },
    { path: conf + '/conference-report/pdf', as: 'admin', expectStatus: 404 },
    { path: conf + '/archive/report.pdf', expectStatus: 404 },
    { method: 'DELETE', path: conf + '/conference-report/pdf', as: 'admin', expectStatus: 404 },
  ],
}]
