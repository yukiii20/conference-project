const password = 'Str0ng!Pass1'
const slug = 'e2e-conf'
const conf = '/api/conferences/{{conf}}'

export default [{
  name: 'audience certificate progress reads own eligibility only',
  steps: [
    { path: '/api/conferences/' + slug, expectStatus: 200, save: { conf: 'conference.id' } },
    { path: conf + '/audience/certificate-progress', as: 'anonymous', expectStatus: 401 },
    { method: 'POST', path: '/api/auth/login', as: 'author', body: { email: 'e2e-author@example.com', password, role: 'author', conference: slug }, expectStatus: 200 },
    { path: conf + '/audience/certificate-progress', as: 'author', expectStatus: 403 },
    { method: 'POST', path: '/api/auth/admin-login', as: 'admin', body: { email: 'e2e-admin@example.com', password }, expectStatus: 200 },
    { path: conf + '/audience/certificate-progress', as: 'admin', expectStatus: 200, expectJson: { sessions_attended: 0, 'sessions_by_method.qr': 0 } },
    { path: '/api/conferences/00000000-0000-4000-8000-000000000000/audience/certificate-progress', as: 'author', expectStatus: 403 },
  ],
}]
