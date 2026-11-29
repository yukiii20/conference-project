const password = 'Str0ng!Pass1'
const conference = 'notif-$RUN-open'
const conf = '/api/conferences/{{conf}}'
const from = '2020-01-01T00:00:00.000Z'
const to = '2099-12-31T23:59:59.999Z'

export default [{
  name: 'activity log authorization, filters, order and pagination',
  steps: [
    { path: '/api/conferences/notif-$RUN-open', expectStatus: 200, save: { conf: 'conference.id' } },
    { path: conf + '/activity-log?page=1', as: 'anonymous', expectStatus: 401 },
    { method: 'POST', path: '/api/auth/login', as: 'convenor', body: { email: 'e2e-convenor@example.com', password, role: 'convenor', conference }, expectStatus: 200, save: { actor: 'user.id' } },
    { path: conf + '/activity-log?page=0', as: 'convenor', expectStatus: 400 },
    { path: conf + '/activity-log?actor=not-a-uuid', as: 'convenor', expectStatus: 400 },
    { path: '/api/conferences/notif-$RUN-draft/activity-log?page=1', as: 'convenor', expectStatus: 403 },
    { method: 'POST', path: conf + '/announcements', as: 'convenor', body: { title: 'Activity log fixture', body: 'Synthetic audit event.', audience: ['authors'], status: 'draft' }, expectStatus: 201 },
    { path: conf + '/activity-log?page=1', as: 'convenor', generatedIds: 'entries', expectStatus: 200, expectJson: { 'entries.0.action': 'announcement.create', 'entries.0.actor_user_id': '{{actor}}', page: 1 } },
    { path: conf + '/activity-log?actor={{actor}}&action=announcement.create&from=' + from + '&to=' + to + '&page=1', as: 'convenor', generatedIds: 'entries', expectStatus: 200, expectJson: { 'entries.length': 1, 'entries.0.action': 'announcement.create', 'entries.0.actor_user_id': '{{actor}}', page: 1 } },
    { path: conf + '/activity-log?action=not-a-real-action&page=1', as: 'convenor', expectStatus: 200, expectJson: { 'entries.length': 0, page: 1 } },
    { path: conf + '/activity-log?from=2099-01-01T00%3A00%3A00.000Z&page=1', as: 'convenor', expectStatus: 200, expectJson: { 'entries.length': 0, page: 1 } },
    { path: conf + '/activity-log?to=2000-01-01T00%3A00%3A00.000Z&page=1', as: 'convenor', expectStatus: 200, expectJson: { 'entries.length': 0, page: 1 } },
    { path: conf + '/activity-log?page=2', as: 'convenor', expectStatus: 200, expectJson: { page: 2 } },
    { method: 'POST', path: '/api/auth/login', as: 'author', body: { email: 'contract-author-$RUN@example.com', password, role: 'author', conference }, expectStatus: 200 },
    { path: conf + '/activity-log?page=1', as: 'author', expectStatus: 403 },
  ],
}]
