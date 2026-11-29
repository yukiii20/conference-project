const password = 'Str0ng!Pass1'
const conf = '/api/conferences/{{conf}}'

export default [{
  name: 'checked-in registered audience member is eligible before certificate release',
  steps: [
    { path: '/api/conferences/cert-zpcert29zq0', expectStatus: 200, save: { conf: 'conference.id' } },
    { method: 'POST', path: '/api/auth/admin-login', as: 'admin', body: { email: 'e2e-admin@example.com', password }, expectStatus: 200 },
    { path: conf + '/audience/certificate-progress', as: 'admin', expectStatus: 200, expectJson: { registered: true, checked_in: true, sessions_attended: 0, min_sessions: 0, released: false, eligible: true, certificate: null } },
  ],
}]
