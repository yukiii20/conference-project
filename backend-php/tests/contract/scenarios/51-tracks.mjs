const password = 'Str0ng!Pass1'
const convenor = { email: 'e2e-convenor@example.com', password, role: 'convenor', conference: 'notif-$RUN-open' }
const tracks = '/api/conferences/{{conf}}/tracks'

export default [{
  name: 'conference track CRUD and visibility',
  steps: [
    { path: '/api/conferences/notif-$RUN-open', save: { conf: 'conference.id' }, expectStatus: 200 },
    { path: tracks, expectStatus: 401 },
    { method: 'POST', path: '/api/auth/login', as: 'outside', body: { ...convenor, conference: 'e2e-conf' }, expectStatus: 200 },
    { path: tracks, as: 'outside', expectStatus: 403 },
    { method: 'POST', path: tracks, as: 'outside', body: { name: 'Wrong conference' }, expectStatus: 403 },
    { method: 'POST', path: '/api/auth/login', as: 'convenor', body: convenor, expectStatus: 200 },
    { method: 'POST', path: tracks, as: 'convenor', body: { name: ' ' }, expectStatus: 400 },
    { method: 'POST', path: tracks, as: 'convenor', body: { name: '  First track  ', code: ' FIRST ' }, expectStatus: 201, save: { first: 'id' } },
    { method: 'POST', path: tracks, as: 'convenor', body: { name: 'Second track', description: 'Description' }, expectStatus: 201, save: { second: 'id' } },
    { method: 'POST', path: tracks, as: 'convenor', body: { name: 'First track' }, expectStatus: 409 },
    { path: tracks, as: 'convenor', expectStatus: 200, expectJson: { 'tracks.length': 2, 'tracks.0.name': 'First track', 'tracks.0.code': 'FIRST', 'tracks.1.code': null } },
    { method: 'PATCH', path: tracks + '/{{first}}', as: 'convenor', body: { name: 'Edited first track' }, concurrentStatuses: [200, 200] },
    { method: 'POST', path: tracks + '/reorder', as: 'convenor', body: { track_ids: ['not-a-uuid'] }, expectStatus: 400 },
    { method: 'POST', path: tracks + '/reorder', as: 'convenor', body: { track_ids: ['00000000-0000-4000-8000-000000000000', '{{first}}'] }, expectStatus: 404 },
    { method: 'POST', path: tracks + '/reorder', as: 'convenor', body: { track_ids: ['{{second}}', '{{first}}'] }, expectStatus: 200 },
    { method: 'PATCH', path: tracks + '/{{first}}/deactivate', as: 'convenor', body: { is_active: 'false' }, expectStatus: 400 },
    { method: 'PATCH', path: tracks + '/{{first}}/deactivate', as: 'convenor', body: { is_active: false }, expectStatus: 200 },
    { path: tracks, as: 'convenor', expectStatus: 200, expectJson: { 'tracks.0.name': 'Second track', 'tracks.1.name': 'Edited first track', 'tracks.1.code': null, 'tracks.1.is_active': 0 } },
    { path: '/api/conferences/notif-$RUN-open', expectStatus: 200, expectJson: { 'tracks.length': 1, 'tracks.0.name': 'Second track' } },
  ],
}]
