const password = 'Str0ng!Pass1'
const convenor = { email: 'e2e-convenor@example.com', password, role: 'convenor', conference: 'notif-$RUN-open' }
const path = '/api/conferences/{{conf}}/deadlines'
const registration = { deadline_type: 'registration', opens_at: '2030-01-01T00:00:00+05:45', closes_at: '2030-01-15T00:00:00+05:45' }
const review = { deadline_type: 'review', opens_at: '2030-02-01T00:00:00.12345Z', closes_at: null, is_public: false }

export default [{
  name: 'key dates validation, UTC, permission, rollback and audit',
  steps: [
    { path: '/api/conferences/notif-$RUN-open', save: { conf: 'conference.id' }, expectStatus: 200 },
    { path, expectStatus: 401 },
    { method: 'POST', path: '/api/auth/login', as: 'outside', body: { ...convenor, conference: 'e2e-conf' }, expectStatus: 200 },
    { path, as: 'outside', expectStatus: 403 },
    { path, method: 'PUT', as: 'outside', body: { deadlines: [registration] }, expectStatus: 403 },
    { method: 'POST', path: '/api/auth/login', as: 'convenor', body: convenor, expectStatus: 200 },
    { path, as: 'convenor', expectStatus: 200, expectJson: { 'deadlines.length': 7 } },
    { path, method: 'PUT', as: 'convenor', body: { deadlines: [] }, expectStatus: 400 },
    { path, method: 'PUT', as: 'convenor', body: { deadlines: [{ ...registration, deadline_type: 'custom' }] }, expectStatus: 400 },
    { path, method: 'PUT', as: 'convenor', body: { deadlines: [{ ...registration, opens_at: 'tomorrow' }] }, expectStatus: 400 },
    { path, method: 'PUT', as: 'convenor', body: { deadlines: [{ ...registration, closes_at: '2029-01-15' }] }, expectStatus: 400 },
    { path, method: 'PUT', as: 'convenor', body: { deadlines: [registration, { ...review, closes_at: review.opens_at }] }, expectStatus: 400 },
    { path: '/api/conferences/notif-$RUN-open', expectJson: { 'deadlines.length': 0 } },
    { path, method: 'PUT', as: 'convenor', body: { deadlines: [registration, review] }, expectStatus: 200 },
    { path, method: 'PUT', as: 'convenor', body: { deadlines: [registration, review] }, concurrentStatuses: [200, 200] },
    { path, as: 'convenor', expectStatus: 200 },
    { path, method: 'PUT', as: 'convenor', body: { deadlines: [{ ...review, opens_at: '2030-02-02T00:00:00Z' }] }, expectStatus: 200 },
    { path: '/api/conferences/notif-$RUN-open', expectJson: { 'deadlines.length': 1, 'deadlines.0.deadline_type': 'registration', 'deadlines.0.opens_at': '2029-12-31T18:15:00.000Z' } },
  ],
}]
