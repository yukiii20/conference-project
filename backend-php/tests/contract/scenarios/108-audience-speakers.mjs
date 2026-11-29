const password = 'Str0ng!Pass1'
const slug = 'e2e-conf'
const conf = '/api/conferences/{{conf}}'

export default [{
  name: 'public audience speaker directory read and authorization',
  steps: [
    { path: '/api/conferences/' + slug, expectStatus: 200, save: { conf: 'conference.id' } },
    { path: conf + '/audience/speakers', as: 'anonymous', expectStatus: 401 },
    { method: 'POST', path: '/api/auth/login', as: 'convenor', body: { email: 'e2e-convenor@example.com', password, role: 'convenor', conference: slug }, expectStatus: 200 },
    { path: conf + '/audience/speakers', as: 'convenor', expectStatus: 403 },
    { method: 'POST', path: '/api/auth/admin-login', as: 'admin', body: { email: 'e2e-admin@example.com', password }, expectStatus: 200 },
    { path: conf + '/audience/speakers', as: 'admin', expectStatus: 200 },
    { method: 'POST', path: '/api/auth/login', as: 'author', body: { email: 'e2e-author@example.com', password, role: 'author', conference: slug }, expectStatus: 200 },
    { path: conf + '/audience/speakers', as: 'author', expectStatus: 403 },
    { path: '/api/conferences/00000000-0000-4000-8000-000000000000/audience/speakers', as: 'convenor', expectStatus: 403 },
  ],
}]
