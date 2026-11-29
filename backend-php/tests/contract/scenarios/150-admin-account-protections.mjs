const password = 'Str0ng!Pass1'
const slug = 'notif-$RUN-open'
const email = 'contract-attendee-confirmed-$RUN@example.com'
const admins = '/api/admin/admins'
const user = '/api/admin/users/{{target}}'

export default [{ name: 'synthetic administrator guards, role changes and account anonymization', steps: [
  { method: 'POST', path: admins, as: 'anonymous', body: { email }, expectStatus: 401 },
  { method: 'POST', path: '/api/auth/login', as: 'target',
    body: { email, password, role: 'attendee', conference: slug }, expectStatus: 200, save: { target: 'user.id' } },
  { method: 'POST', path: admins, as: 'target', body: { email }, expectStatus: 403 },
  { method: 'POST', path: user + '/reset-password', as: 'target', expectStatus: 403 },
  { method: 'POST', path: '/api/auth/admin-login', as: 'admin',
    body: { email: 'e2e-admin@example.com', password }, expectStatus: 200, save: { admin: 'user.id' } },
  { method: 'POST', path: '/api/admin/users/{{admin}}/suspend', as: 'admin', expectStatus: 400 },
  { method: 'POST', path: '/api/admin/users/{{admin}}/deactivate', as: 'admin', expectStatus: 400 },
  { method: 'POST', path: '/api/admin/users/{{admin}}/anonymize', as: 'admin', expectStatus: 400 },
  { method: 'DELETE', path: admins + '/{{admin}}', as: 'admin', expectStatus: 400 },
  { method: 'DELETE', path: admins + '/{{admin}}/super', as: 'admin', expectStatus: 400 },
  { method: 'POST', path: admins + '/{{target}}/super', as: 'admin', expectStatus: 400 },
  { method: 'POST', path: admins, as: 'admin', body: { email }, expectStatus: 200 },
  { method: 'POST', path: admins, as: 'admin', body: { email }, expectStatus: 200 },
  { method: 'POST', path: user + '/anonymize', as: 'admin', expectStatus: 400 },
  { method: 'DELETE', path: admins + '/{{target}}/super', as: 'admin', expectStatus: 404 },
  { method: 'DELETE', path: admins + '/{{target}}', as: 'admin', expectStatus: 200 },
  { method: 'DELETE', path: admins + '/{{target}}', as: 'admin', expectStatus: 404 },
  { method: 'POST', path: user + '/reset-password', as: 'admin', expectStatus: 200 },
  { method: 'POST', path: user + '/reset-password', as: 'admin', expectStatus: 200 },
  { method: 'POST', path: user + '/anonymize', as: 'admin', expectStatus: 200 },
  { method: 'POST', path: user + '/reset-password', as: 'admin', expectStatus: 400 },
  { path: '/api/auth/session', as: 'target', expectStatus: 200, expectJson: { user: null } },
] }]
