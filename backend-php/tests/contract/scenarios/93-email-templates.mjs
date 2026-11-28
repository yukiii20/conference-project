const password = 'Str0ng!Pass1'
const conference = 'e2e-conf'
const base = `/api/conferences/{{id}}/email-templates`

export default [{
  name: 'conference email template list, preview, save, validation, reset, and permission boundaries',
  steps: [
    { path: `/api/conferences/${conference}`, expectStatus: 200, save: { id: 'conference.id' } },
    { path: base, expectStatus: 401 },
    { method: 'POST', path: '/api/auth/login', body: { email: 'e2e-convenor@example.com', password, role: 'convenor', conference }, as: 'convenor', expectStatus: 200 },
    { path: base, as: 'convenor', expectStatus: 200 },
    { path: base + '/account_created/preview', as: 'convenor', expectStatus: 200 },
    { method: 'POST', path: base + '/account_created', as: 'convenor', body: { subject: '  Updated $RUN subject  ', body_html: ' <p>Hello {{full_name}} <strong>reader</strong></p><script>bad()</script><a href="javascript:alert(1)">unsafe</a> ' }, expectStatus: 200 },
    { method: 'POST', path: base + '/account_created', as: 'convenor', body: { subject: 'no', body_html: ' ' }, expectStatus: 400 },
    { method: 'POST', path: base + '/missing-template', as: 'convenor', body: { subject: 'Valid subject', body_html: '<p>body</p>' }, expectStatus: 404 },
    { method: 'POST', path: base + '/account_created/reset', as: 'convenor', expectStatus: 200 },
    { method: 'POST', path: base + '/account_created/reset', as: 'convenor', expectStatus: 200 },
    { path: base, as: 'convenor', expectStatus: 200, expectJson: { 'templates.0.is_customized': false } },
    { path: '/api/conferences/00000000-0000-4000-8000-000000000000/email-templates', as: 'convenor', expectStatus: 403 },
  ],
}]
