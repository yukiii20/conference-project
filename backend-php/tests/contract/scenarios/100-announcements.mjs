const password = 'Str0ng!Pass1'
const conference = 'notif-$RUN-open'
const conf = '/api/conferences/{{conf}}'
const future = new Date(Date.now() + 86400000).toISOString()

export default [{
  name: 'announcement drafts, scheduled state, publication, archive, authorization and audience fanout',
  steps: [
    { path: '/api/announcements/public?limit=1', expectStatus: 200 },
    { path: '/api/conferences/notif-$RUN-open', expectStatus: 200, save: { conf: 'conference.id' } },
    { path: conf + '/announcements', as: 'anonymous', expectStatus: 401 },
    { method: 'POST', path: '/api/auth/login', as: 'convenor', body: { email: 'e2e-convenor@example.com', password, role: 'convenor', conference }, expectStatus: 200 },
    { path: '/api/conferences/notif-$RUN-draft/announcements', as: 'convenor', expectStatus: 403 },
    { path: conf + '/announcements', as: 'convenor', expectStatus: 200, expectJson: { 'announcements.length': 0 } },
    { method: 'POST', path: conf + '/announcements', as: 'convenor', body: { title: 'x', body: '', audience: [], status: 'scheduled' }, expectStatus: 400 },
    { method: 'POST', path: conf + '/announcements', as: 'convenor', body: { title: 'Future notice', body: 'A future synthetic notice.', audience: ['authors'], status: 'scheduled', publish_at: future }, expectStatus: 201, save: { scheduled: 'id' } },
    { method: 'PATCH', path: conf + '/announcements/{{scheduled}}', as: 'convenor', body: { title: 'Updated future notice', publish_at: future }, expectStatus: 200 },
    { path: conf + '/announcements', as: 'convenor', expectStatus: 200, expectJson: { 'announcements.0.title': 'Updated future notice', 'announcements.0.status': 'scheduled', 'announcements.0.send_email': 0 } },
    { method: 'PATCH', path: conf + '/announcements/{{scheduled}}', as: 'convenor', body: { status: 'draft' }, expectStatus: 200 },
    { method: 'DELETE', path: conf + '/announcements/{{scheduled}}', as: 'convenor', expectStatus: 200 },
    { method: 'PATCH', path: conf + '/announcements/{{scheduled}}', as: 'convenor', body: { title: 'No longer present' }, expectStatus: 404 },
    { method: 'POST', path: conf + '/announcements', as: 'convenor', body: { title: 'Published author notice', body: 'This notice reaches the active author.', audience: ['authors'], status: 'published', send_email: true }, expectStatus: 201, save: { published: 'id' } },
    { path: conf + '/announcements', as: 'convenor', expectStatus: 200, expectJson: { 'announcements.0.title': 'Published author notice', 'announcements.0.status': 'published' } },
    { method: 'POST', path: conf + '/announcements/{{published}}/publish', as: 'convenor', expectStatus: 400 },
    { method: 'PATCH', path: conf + '/announcements/{{published}}', as: 'convenor', body: { title: 'Immutable after publish' }, expectStatus: 400 },
    { method: 'DELETE', path: conf + '/announcements/{{published}}', as: 'convenor', expectStatus: 400 },
    { method: 'POST', path: conf + '/announcements/{{published}}/archive', as: 'convenor', expectStatus: 200 },
    { method: 'POST', path: conf + '/announcements', as: 'convenor', body: { title: 'Publish action notice', body: 'Published through the explicit action.', audience: ['authors'] }, expectStatus: 201, save: { toPublish: 'id' } },
    { method: 'POST', path: conf + '/announcements/{{toPublish}}/publish', as: 'convenor', expectStatus: 200 },
    { path: conf + '/announcements', as: 'convenor', expectStatus: 200, expectJson: { 'announcements.0.title': 'Publish action notice', 'announcements.0.status': 'published' } },
    { method: 'POST', path: conf + '/announcements', as: 'convenor', body: { title: 'Concurrent publish notice', body: 'Only one request can publish this draft.', audience: ['authors'] }, expectStatus: 201, save: { concurrent: 'id' } },
    { method: 'POST', path: conf + '/announcements/{{concurrent}}/publish', as: 'convenor', concurrentStatuses: [200, 400] },
    { path: conf + '/announcements', as: 'convenor', expectStatus: 200, expectJson: { 'announcements.0.title': 'Concurrent publish notice', 'announcements.0.status': 'published' } },
    { method: 'POST', path: '/api/auth/login', as: 'author', body: { email: 'contract-author-$RUN@example.com', password, role: 'author', conference }, expectStatus: 200 },
    { path: conf + '/announcements', as: 'author', expectStatus: 403 },
  ],
}]
