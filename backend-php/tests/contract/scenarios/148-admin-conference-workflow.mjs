const password = 'Str0ng!Pass1'
const route = '/api/admin/conferences'
const created = route + '/{{conference}}'
const future = new Date(Date.now() + 2 * 86400000).toISOString().slice(0, 10)
const data = {
  name: 'Synthetic migration conference $RUN', short_name: 'CMS $RUN', code: 'AC$RUN', slug: 'admin-conf-$RUN',
  start_date: future, end_date: future, city: null, country: 'np', timezone: 'Asia/Kathmandu',
}
const invite = { email: 'migration-convenor-$RUN@example.com', full_name: 'Migration Convenor', phone: '9811122334' }
export default [{ name: 'platform conference creation, publication and convenor appointments', steps: [
  { method: 'POST', path: route, as: 'anonymous', body: data, expectStatus: 401 },
  { method: 'POST', path: '/api/auth/admin-login', as: 'admin',
    body: { email: 'e2e-admin@example.com', password }, expectStatus: 200 },
  { method: 'POST', path: route, as: 'admin', body: { ...data, start_date: '2020-01-01' }, expectStatus: 400 },
  { method: 'POST', path: route, as: 'admin', body: data, expectStatus: 201, save: { conference: 'id' } },
  { path: created + '/stats', as: 'admin', expectStatus: 200 },
  { method: 'POST', path: created + '/convenor', as: 'admin', body: { email: invite.email }, expectStatus: 404 },
  { method: 'POST', path: created + '/convenor-invite', as: 'admin', body: invite,
    expectStatus: 200, expectJson: { invited: true, appointed: true } },
  { method: 'POST', path: created + '/convenor-invite', as: 'admin', body: invite,
    expectStatus: 200, expectJson: { invited: false, appointed: true } },
  { method: 'POST', path: created + '/convenor', as: 'admin', body: { email: invite.email }, expectStatus: 200 },
  { method: 'POST', path: created + '/publish', as: 'admin', expectStatus: 200 },
  { method: 'POST', path: created + '/publish', as: 'admin', expectStatus: 200 },
  { path: '/api/conferences/admin-conf-$RUN', expectStatus: 200, expectJson: { 'conference.status': 'submission_open' } },
  { method: 'POST', path: created + '/unpublish', as: 'admin', expectStatus: 200 },
  { method: 'POST', path: created + '/unpublish', as: 'admin', expectStatus: 200 },
  { path: '/api/conferences/admin-conf-$RUN', as: 'anonymous', expectStatus: 404 },
] }]
