const password = 'Str0ng!Pass1'
const conference = 'notif-$RUN-open'
const conf = '/api/conferences/{{conf}}'
const startsAt = new Date(Date.now() + 2 * 60 * 60 * 1000).toISOString()
const endsAt = new Date(Date.now() + 3 * 60 * 60 * 1000).toISOString()

export default [{
  name: 'session timer route authorization and scoped settings',
  steps: [
    { path: '/api/conferences/notif-$RUN-open', expectStatus: 200, save: { conf: 'conference.id' } },
    { path: conf + '/timer-defaults', as: 'anonymous', expectStatus: 401 },
    { method: 'POST', path: '/api/auth/login', as: 'convenor', body: { email: 'e2e-convenor@example.com', password, role: 'convenor', conference }, expectStatus: 200 },
    { method: 'POST', path: conf + '/rooms', as: 'convenor', body: { name: 'Timer Authorization Room', equipment: [] }, expectStatus: 201, save: { room: 'id' } },
    { method: 'POST', path: conf + '/sessions', as: 'convenor', body: { title: 'Timer Authorization Session', session_type: 'paper', track_id: null, room_id: '{{room}}', starts_at: startsAt, ends_at: endsAt, status: 'draft' }, expectStatus: 201, save: { session: 'id' } },
    { path: conf + '/sessions/{{session}}/timer', as: 'anonymous', expectStatus: 401 },
    { path: '/api/conferences/notif-$RUN-draft/sessions/{{session}}/timer', as: 'convenor', expectStatus: 403 },
    { method: 'POST', path: '/api/auth/login', as: 'author', body: { email: 'contract-author-$RUN@example.com', password, role: 'author', conference }, expectStatus: 200 },
    { path: conf + '/sessions/{{session}}/timer', as: 'author', expectStatus: 403 },
    { path: conf + '/timer-defaults', as: 'author', expectStatus: 403 },
    { method: 'PUT', path: conf + '/timer-defaults', as: 'author', body: { talk_minutes: 20, qa_minutes: 8 }, expectStatus: 403 },
    { method: 'PUT', path: conf + '/sessions/{{session}}/timer-settings', as: 'author', body: { talk_minutes: 20, qa_minutes: 8 }, expectStatus: 403 },
    { path: conf + '/timer-defaults', as: 'convenor', expectStatus: 200, expectJson: { talk_minutes: 15, qa_minutes: 5 } },
    { method: 'PUT', path: conf + '/timer-defaults', as: 'convenor', body: { talk_minutes: 20, qa_minutes: 8 }, expectStatus: 200 },
    { method: 'PUT', path: conf + '/sessions/{{session}}/timer-settings', as: 'convenor', body: { talk_minutes: null, qa_minutes: 10 }, expectStatus: 200 },
    { method: 'PUT', path: conf + '/sessions/{{session}}/timer-settings', as: 'convenor', body: { talk_minutes: 0, qa_minutes: 10 }, expectStatus: 400 },
    { path: conf + '/sessions/{{session}}/timer', as: 'convenor', expectStatus: 200, expectJson: { 'timing.talk_minutes': 20, 'timing.qa_minutes': 10, 'overrides.talk_minutes': null, 'overrides.qa_minutes': 10, 'defaults.talk_minutes': 20, 'defaults.qa_minutes': 8 } },
  ],
}]
