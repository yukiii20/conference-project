const slug = 'notif-$RUN-open'
const path = '/api/admin/conferences/{{conference}}'
const audit = '/api/admin/audit-log'
const password = 'Str0ng!Pass1'

export default [{ name: 'synthetic conference archive, restore and audit export', steps: [
  { path: '/api/conferences/' + slug, expectStatus: 200, save: { conference: 'conference.id' } },
  { path: audit, as: 'anonymous', expectStatus: 401 },
  { method: 'POST', path: path + '/archive', as: 'anonymous', expectStatus: 401 },
  { method: 'POST', path: '/api/auth/login', as: 'convenor',
    body: { email: 'e2e-convenor@example.com', password, role: 'convenor', conference: slug }, expectStatus: 200 },
  { path: audit + '/export.csv', as: 'convenor', expectStatus: 403 },
  { method: 'POST', path: path + '/archive', as: 'convenor', expectStatus: 403 },
  { method: 'POST', path: path + '/restore', as: 'convenor', expectStatus: 403 },
  { method: 'POST', path: '/api/auth/admin-login', as: 'admin',
    body: { email: 'e2e-admin@example.com', password }, expectStatus: 200 },
  { path: audit + '?conference=invalid&page=0', as: 'admin', expectStatus: 400 },
  { path: audit + '?conference={{conference}}&action=conference.archive&page=2', as: 'admin', expectStatus: 200,
    expectJson: { page: 2, 'entries.length': 0 } },
  { method: 'POST', path: path + '/restore', as: 'admin', expectStatus: 404 },
  { method: 'POST', path: path + '/archive', as: 'admin', expectStatus: 200, expectJson: { message: 'Conference archived.' } },
  { method: 'POST', path: path + '/archive', as: 'admin', expectStatus: 404 },
  { path: '/api/conferences/' + slug, as: 'anonymous', expectStatus: 404 },
  { path: audit + '/export.csv?conference={{conference}}&action=conference.archive', as: 'admin', expectStatus: 200 },
  { method: 'POST', path: path + '/restore', as: 'admin', expectStatus: 200, expectJson: { message: 'Conference restored.' } },
  { method: 'POST', path: path + '/restore', as: 'admin', expectStatus: 404 },
  { path: '/api/conferences/' + slug, as: 'anonymous', expectStatus: 200 },
  { path: audit + '/export.csv?conference={{conference}}&action=conference.restore', as: 'admin', expectStatus: 200 },
] }]
