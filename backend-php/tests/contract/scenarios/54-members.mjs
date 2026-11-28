const password = 'Str0ng!Pass1'
const convenor = { email: 'e2e-convenor@example.com', password, role: 'convenor', conference: 'notif-$RUN-open' }
const members = '/api/conferences/{{conf}}/members'
const membership = members + '/{{membership}}'
const reviewerTracks = members + '/{{person}}/reviewer-tracks'

export default [{
  name: 'member filters, role and review load, scoped reviewer tracks, and removal',
  steps: [
    { path: '/api/conferences/notif-$RUN-open', expectStatus: 200, save: { conf: 'conference.id' } },
    { path: members, expectStatus: 401 },
    { method: 'POST', path: '/api/auth/login', as: 'outside', body: { ...convenor, conference: 'e2e-conf' }, expectStatus: 200 },
    { path: members, as: 'outside', expectStatus: 403 },
    { method: 'POST', path: '/api/auth/login', as: 'convenor', body: convenor, expectStatus: 200 },
    { path: members + '?role=admin', as: 'convenor', expectStatus: 400 },
    { path: members + '?q=%25', as: 'convenor', expectStatus: 200, expectJson: { 'members.length': 0 } },
    { path: members + '?role=convenor', as: 'convenor', expectStatus: 200, save: { convenor: 'members.0.id' } },
    { path: members + '?q=%20staff%20&role=manager', as: 'convenor', expectStatus: 200, save: { membership: 'members.0.id', person: 'members.0.user_id' }, expectJson: { 'members.length': 1 } },
    { method: 'PATCH', path: membership + '/role', as: 'outside', body: { role_code: 'reviewer' }, expectStatus: 403 },
    { method: 'PATCH', path: members + '/{{convenor}}/role', as: 'convenor', body: { role_code: 'reviewer' }, expectStatus: 400 },
    { method: 'PATCH', path: membership + '/role', as: 'convenor', body: { role_code: 'convenor' }, expectStatus: 400 },
    { method: 'PATCH', path: membership + '/role', as: 'convenor', body: { role_code: 'reviewer' }, concurrentStatuses: [200, 200] },
    { method: 'PATCH', path: membership + '/max-review-load', as: 'convenor', body: { max_review_load: 0 }, expectStatus: 400 },
    { method: 'PATCH', path: membership + '/max-review-load', as: 'convenor', body: { max_review_load: 4 }, expectStatus: 200 },
    { method: 'POST', path: '/api/conferences/{{conf}}/tracks', as: 'convenor', body: { name: 'Reviewer track' }, expectStatus: 201, save: { track: 'id' } },
    { path: reviewerTracks, as: 'convenor', expectStatus: 200, expectJson: { track_ids: [] } },
    { method: 'PUT', path: reviewerTracks, as: 'convenor', body: { track_ids: ['bad-id'] }, expectStatus: 400 },
    { method: 'PUT', path: reviewerTracks, as: 'convenor', body: { track_ids: ['00000000-0000-4000-8000-000000000000'] }, expectStatus: 400 },
    { method: 'PUT', path: reviewerTracks, as: 'convenor', body: { track_ids: ['{{track}}'] }, expectStatus: 200 },
    { method: 'PUT', path: reviewerTracks, as: 'convenor', body: { track_ids: ['{{track}}', '{{track}}'] }, expectStatus: 409 },
    { path: reviewerTracks, as: 'convenor', expectStatus: 200, expectJson: { 'track_ids.length': 1 } },
    { method: 'DELETE', path: members + '/{{convenor}}', as: 'convenor', expectStatus: 400 },
    { method: 'DELETE', path: membership, as: 'convenor', concurrentStatuses: [200, 200] },
    { path: members + '?role=reviewer', as: 'convenor', expectStatus: 200, expectJson: { 'members.0.status': 'removed', 'members.0.max_review_load': 4 } },
  ],
}]
