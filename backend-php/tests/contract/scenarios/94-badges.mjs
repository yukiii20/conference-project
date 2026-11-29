const password = 'Str0ng!Pass1'
const conf = '/api/conferences/{{conferenceId}}/registrations/badges'
export default [{
  name: 'badge candidate filters, permission boundary and empty PDF failure',
  steps: [
    { path: '/api/conferences/e2e-conf', expectStatus: 200, save: { conferenceId: 'conference.id' } },
    { path: conf, as: 'anonymous', expectStatus: 401 },
    { method: 'POST', path: '/api/auth/login', as: 'convenor', body: { email: 'e2e-convenor@example.com', password, role: 'convenor', conference: 'e2e-conf' }, expectStatus: 200 },
    { path: conf, as: 'convenor', expectStatus: 200 },
    { path: conf + '?role=author', as: 'convenor', expectStatus: 200 },
    { path: conf + '?role=invalid', as: 'convenor', expectStatus: 400 },
    { path: conf + '?ids=not-a-uuid', as: 'convenor', expectStatus: 400 },
    { path: conf + '.pdf?ids=00000000-0000-0000-0000-000000000001', as: 'convenor', expectStatus: 400 },
    { path: '/api/conferences/{{conferenceId}}/registrations/00000000-0000-0000-0000-000000000001/badge.pdf', as: 'convenor', expectStatus: 404 },
  ],
}, {
  name: 'badge PDF generation success path on an isolated synthetic registration',
  steps: [
    { path: '/api/conferences/notif-$RUN-open', expectStatus: 200, save: { conferenceId: 'conference.id' } },
    { method: 'POST', path: '/api/auth/login', as: 'convenor', body: { email: 'e2e-convenor@example.com', password, role: 'convenor', conference: 'notif-$RUN-open' }, expectStatus: 200 },
    { path: conf, as: 'convenor', expectStatus: 200, expectJson: { 'candidates.length': 1, 'candidates.0.printed': false }, save: { registrationId: 'candidates.0.registration_id' } },
    { path: conf + '.pdf', as: 'convenor', expectStatus: 200, documentSummary: 'pdf', pdfLayout: true, expectDocumentSubset: { pages: 1 } },
    { path: '/api/conferences/{{conferenceId}}/registrations/{{registrationId}}/badge.pdf', as: 'convenor', expectStatus: 200, documentSummary: 'pdf', pdfLayout: true, expectDocumentSubset: { pages: 1 } },
    { path: conf, as: 'convenor', expectStatus: 200, expectJson: { 'candidates.0.printed': true } },
  ],
}]
