const password = 'Str0ng!Pass1'
const slug = 'e2e-conf'
const conf = '/api/conferences/{{conf}}'

export default [{
  name: 'accepted abstracts audience and public visibility boundaries',
  steps: [
    { path: '/api/conferences/' + slug, expectStatus: 200, save: { conf: 'conference.id' } },
    { path: conf + '/audience/abstracts', as: 'anonymous', expectStatus: 401 },
    { method: 'POST', path: '/api/auth/login', as: 'author', body: { email: 'e2e-author@example.com', password, role: 'author', conference: slug }, expectStatus: 200 },
    { path: conf + '/audience/abstracts', as: 'author', expectStatus: 403 },
    { method: 'POST', path: '/api/auth/admin-login', as: 'admin', body: { email: 'e2e-admin@example.com', password }, expectStatus: 200 },
    { path: conf + '/audience/abstracts', as: 'admin', expectStatus: 200 },
    { path: conf + '/audience/abstracts?q=%25_%5C&track_id=invalid', as: 'admin', expectStatus: 200 },
  ],
}]
