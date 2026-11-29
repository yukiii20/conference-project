const password = 'Str0ng!Pass1'
const slug = 'e2e-conf'
const conf = '/api/conferences/{{conf}}'

export default [{
  name: 'audience feedback read scope and filters',
  steps: [
    { path: '/api/conferences/' + slug, expectStatus: 200, save: { conf: 'conference.id' } },
    { path: conf + '/audience-feedback', as: 'anonymous', expectStatus: 401 },
    { method: 'POST', path: '/api/auth/login', as: 'convenor', body: { email: 'e2e-convenor@example.com', password, role: 'convenor', conference: slug }, expectStatus: 200 },
    { path: conf + '/audience-feedback', as: 'convenor', expectStatus: 200, expectJson: { scope: 'all', 'conference.distribution.length': 5 } },
    { path: conf + '/audience-feedback?kind=session&status=visible&with_comment=1&q=session', as: 'convenor', expectStatus: 200, expectJson: { scope: 'all' } },
    { path: conf + '/audience-settings', as: 'convenor', expectStatus: 200, expectJson: { 'settings.qa_minutes_after_end': 30 } },
    { path: conf + '/audience-feedback/export.csv', as: 'anonymous', expectStatus: 401 },
    { path: conf + '/audience-feedback/export.csv', as: 'convenor', expectStatus: 200 },
    { path: conf + '/audience-feedback/export.csv?kind=session&with_comment=true', as: 'convenor', expectStatus: 200 },
    { path: '/api/conferences/00000000-0000-4000-8000-000000000000/audience-feedback', as: 'convenor', expectStatus: 403 },
    { method: 'POST', path: '/api/auth/login', as: 'author', body: { email: 'e2e-author@example.com', password, role: 'author', conference: slug }, expectStatus: 200 },
    { path: conf + '/audience-feedback', as: 'author', expectStatus: 403 },
    { path: conf + '/audience-settings', as: 'author', expectStatus: 403 },
    { method: 'POST', path: '/api/auth/login', as: 'chair', body: { email: 'e2e-chair@example.com', password, role: 'session_chair', conference: slug }, expectStatus: 200 },
    { path: conf + '/audience-feedback', as: 'chair', expectStatus: 200, expectJson: { scope: 'chair', conference: null } },
    { path: conf + '/audience-feedback?rating=1&kind=conference&with_comment=true', as: 'chair', expectStatus: 200, expectJson: { scope: 'chair', conference: null } },
    { path: conf + '/audience-feedback/export.csv?kind=session', as: 'chair', expectStatus: 200 },
  ],
}]
