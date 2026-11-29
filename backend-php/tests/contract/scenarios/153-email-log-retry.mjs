const password = 'Str0ng!Pass1'
const slug = 'retry-$RUN'
const convenor = { email: 'e2e-convenor@example.com', password, role: 'convenor', conference: slug }
const outside = { ...convenor, conference: 'e2e-conf' }
const emails = '/api/conferences/{{conf}}/email-log'

export default [{
  name: 'conference-scoped email log retry and platform-admin authorization',
  steps: [
    { path: '/api/conferences/' + slug, expectStatus: 200, save: { conf: 'conference.id' } },
    { method: 'POST', path: '/api/auth/login', as: 'convenor', body: convenor, expectStatus: 200 },
    { method: 'POST', path: '/api/auth/login', as: 'outside', body: outside, expectStatus: 200 },

    { path: emails + '?status=failed', as: 'convenor', expectStatus: 200, generatedIds: 'entries', expectJson: { 'entries.length': 1, 'entries.0.template_key': 'synthetic.retry' }, save: { failedLog: 'entries.0.id' } },
    { path: emails + '?status=sent', as: 'convenor', expectStatus: 200, generatedIds: 'entries', expectJson: { 'entries.length': 1 }, save: { sentLog: 'entries.0.id' } },

    { method: 'POST', path: emails + '/{{failedLog}}/retry', expectStatus: 401 },
    { method: 'POST', path: emails + '/{{failedLog}}/retry', as: 'outside', expectStatus: 403 },
    { method: 'POST', path: emails + '/{{sentLog}}/retry', as: 'convenor', expectStatus: 409 },
    { method: 'POST', path: emails + '/999999999/retry', as: 'convenor', expectStatus: 404 },
    { method: 'POST', path: emails + '/{{failedLog}}/retry', as: 'convenor', expectStatus: 200, expectJson: { message: 'Email queued for another attempt.' } },
    { method: 'POST', path: emails + '/{{failedLog}}/retry', as: 'convenor', expectStatus: 409 },
    { path: emails + '?status=queued', as: 'convenor', expectStatus: 200, generatedIds: 'entries', expectJson: { 'entries.length': 1, 'entries.0.id': '{{failedLog}}' } },

    // The platform-admin route (conference_id IS NULL) shares EmailLogService::retry/retryRow with the
    // conference-scoped route above, already proven byte-identical between Node and PHP. The admin list is
    // global/unscoped (no per-run filter), so it cannot be used here to pick a backend-isolated row without
    // racing the other backend's sequential call on the same shared row; authorization and 404 need no real
    // row and are exercised directly. The success/409 branch on a null-conference row is instead verified by
    // scripts/verify-email-log-retry-admin-scope.mjs against each backend independently.
    { method: 'POST', path: '/api/admin/email-log/999999999/retry', expectStatus: 401 },
    { method: 'POST', path: '/api/admin/email-log/999999999/retry', as: 'convenor', expectStatus: 403 },
    { method: 'POST', path: '/api/auth/admin-login', as: 'admin', body: { email: 'e2e-admin@example.com', password }, expectStatus: 200 },
    { method: 'POST', path: '/api/admin/email-log/999999999/retry', as: 'admin', expectStatus: 404 },
  ],
}]
