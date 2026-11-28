const password = 'Str0ng!Pass1'
const convenor = { email: 'e2e-convenor@example.com', password, role: 'convenor', conference: 'notif-$RUN-open' }
const requests = '/api/conferences/{{conf}}/role-requests'
const reject = '/api/role-requests/{{request}}/reject'
const reason = '  Synthetic eligibility reason  '

export default [{
  name: 'role rejection validation, scope and single review',
  steps: [
    { path: '/api/conferences/notif-$RUN-open', expectStatus: 200, save: { conf: 'conference.id' } },
    { method: 'POST', path: '/api/auth/register', body: { full_name: 'Rejection Contract Author', email: 'rejection-$RUN@example.test', phone: '9877777777', password, requested_role: 'author', conference_id: '{{conf}}' }, expectStatus: 201 },
    { method: 'POST', path: '/api/auth/login', as: 'convenor', body: convenor, expectStatus: 200 },
    { method: 'POST', path: '/api/auth/login', as: 'outside', body: { ...convenor, conference: 'e2e-conf' }, expectStatus: 200 },
    { path: requests + '?status=pending', as: 'convenor', expectStatus: 200, save: { request: 'requests.0.id' } },
    { method: 'POST', path: reject, body: { reason }, expectStatus: 401 },
    { method: 'POST', path: reject, as: 'outside', body: { reason }, expectStatus: 403 },
    { method: 'POST', path: reject, as: 'convenor', body: { reason: 'ab' }, expectStatus: 400 },
    { method: 'POST', path: reject, as: 'convenor', body: { reason: 'a'.repeat(501) }, expectStatus: 400 },
    { method: 'POST', path: '/api/role-requests/00000000-0000-4000-8000-000000000000/reject', as: 'convenor', body: { reason }, expectStatus: 404 },
    { method: 'POST', path: reject, as: 'convenor', body: { reason }, concurrentStatuses: [200, 400] },
    { method: 'POST', path: '/api/role-requests/{{request}}/approve', as: 'convenor', expectStatus: 400 },
    { path: requests + '?status=rejected', as: 'convenor', expectJson: { 'requests.length': 1, 'requests.0.reject_reason': reason.trim() } },
    { path: '/api/conferences/{{conf}}/email-log?status=queued', as: 'convenor', generatedIds: 'entries', expectJson: { 'entries.0.template_key': 'role_request_rejected' } },
  ],
}]
