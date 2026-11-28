const password = 'Str0ng!Pass1'
const conference = 'notif-$RUN-open'
const convenor = { email: 'e2e-convenor@example.com', password, role: 'convenor', conference }
const outside = { ...convenor, conference: 'e2e-conf' }
const author = 'approval-$RUN@example.test'
const requests = '/api/conferences/{{conf}}/role-requests'
const emails = '/api/conferences/{{conf}}/email-log'
const approve = '/api/role-requests/{{request}}/approve'

export default [{
  name: 'conference signup, role approval, notification and email logs',
  steps: [
    { path: '/api/conferences/public', expectStatus: 200, sharedState: true },
    { path: '/api/conferences/notif-$RUN-draft', expectStatus: 404 },
    { path: '/api/conferences/no-such-notification-fixture', expectStatus: 404 },
    { path: '/api/conferences/notif-$RUN-open', expectStatus: 200, save: { conf: 'conference.id' }, expectJson: { public_abstracts_enabled: true } },
    { path: requests, expectStatus: 401 },
    { path: emails, expectStatus: 401 },
    { path: '/api/admin/email-log', expectStatus: 401 },
    { method: 'POST', path: '/api/auth/register', body: { full_name: 'Approval Contract Author', email: author, phone: '9877777777', password, requested_role: 'author', conference_id: '{{conf}}' }, expectStatus: 201 },
    { method: 'POST', path: '/api/auth/login', as: 'convenor', body: convenor, expectStatus: 200 },
    { method: 'POST', path: '/api/auth/login', as: 'outside', body: outside, expectStatus: 200 },
    { path: requests, as: 'outside', expectStatus: 403 },
    { path: emails, as: 'outside', expectStatus: 403 },
    { path: '/api/admin/email-log', as: 'convenor', expectStatus: 403 },
    { path: requests + '?status=unknown', as: 'convenor', expectStatus: 400 },
    { path: emails + '?page=0', as: 'convenor', expectStatus: 400 },
    { path: requests + '?status=pending', as: 'convenor', expectStatus: 200, save: { request: 'requests.0.id' }, expectJson: { 'requests.length': 1 } },
    { method: 'POST', path: approve, expectStatus: 401 },
    { method: 'POST', path: approve, as: 'outside', expectStatus: 403 },
    { method: 'POST', path: '/api/role-requests/00000000-0000-4000-8000-000000000000/approve', as: 'convenor', expectStatus: 404 },
    { method: 'POST', path: approve, as: 'convenor', concurrentStatuses: [200, 400] },
    { method: 'POST', path: approve, as: 'convenor', expectStatus: 400 },
    { path: requests + '?status=pending', as: 'convenor', expectStatus: 200, expectJson: { 'requests.length': 0 } },
    { path: emails + '?status=queued', as: 'convenor', expectStatus: 200, generatedIds: 'entries', expectJson: { 'entries.0.template_key': 'role_request_approved', page: 1 } },
    { path: emails + '?page=2', as: 'convenor', expectStatus: 200, expectJson: { 'entries.length': 0, page: 2 } },
    { method: 'POST', path: '/api/auth/login', as: 'author', body: { email: author, password, role: 'author', conference }, expectStatus: 200 },
    { path: requests, as: 'author', expectStatus: 403 },
    { path: emails, as: 'author', expectStatus: 403 },
    { path: '/api/me/notifications?unread=true', as: 'author', expectStatus: 200, expectJson: { 'notifications.0.title': 'Role request approved' } },
    { method: 'POST', path: '/api/auth/admin-login', as: 'admin', body: { email: 'e2e-admin@example.com', password }, expectStatus: 200 },
    { path: '/api/admin/email-log?status=invalid', as: 'admin', expectStatus: 400 },
    { path: '/api/admin/email-log?status=queued', as: 'admin', expectStatus: 200, sharedState: true },
  ],
}]
