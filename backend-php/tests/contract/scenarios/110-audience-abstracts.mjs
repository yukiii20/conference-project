const password = 'Str0ng!Pass1'
const conf = '/api/conferences/{{conf}}'

export default [{
  name: 'accepted abstracts audience and public visibility boundaries',
  steps: [
    { path: '/api/conferences/abstract-$RUN', expectStatus: 200, save: { conf: 'conference.id', slug: 'conference.slug' } },
    { path: '/api/conferences/e2e-conf/abstracts/public', expectStatus: 404 },
    { path: conf + '/abstracts/public', expectStatus: 200, save: { track: 'tracks.0.id' }, expectJson: { 'abstracts.length': 1, 'abstracts.0.presentation_preference': 'oral' } },
    { path: conf + '/abstracts/public?q=Synthetic%20Person', expectStatus: 200, expectJson: { 'abstracts.length': 1 } },
    { path: conf + '/abstracts/public?track_id={{track}}', expectStatus: 200, expectJson: { 'abstracts.length': 1 } },
    { path: conf + '/audience/abstracts', as: 'anonymous', expectStatus: 401 },
    { method: 'POST', path: '/api/auth/login', as: 'author', body: { email: 'e2e-author@example.com', password, role: 'author', conference: 'e2e-conf' }, expectStatus: 200 },
    { path: '/api/conferences/e2e-conf/audience/abstracts', as: 'author', expectStatus: 403 },
    { path: conf + '/audience/abstracts', as: 'author', expectStatus: 403 },
    { method: 'POST', path: '/api/auth/admin-login', as: 'admin', body: { email: 'e2e-admin@example.com', password }, expectStatus: 200 },
    { path: conf + '/audience/abstracts', as: 'admin', expectStatus: 200, expectJson: { 'abstracts.length': 1 } },
    { path: conf + '/audience/abstracts?q=%25_%5C&track_id=invalid', as: 'admin', expectStatus: 200, expectJson: { 'abstracts.length': 0 } },
  ],
}]
