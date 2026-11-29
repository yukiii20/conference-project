const password = 'Str0ng!Pass1'
const conference = 'notif-$RUN-open'
const convenor = { email: 'e2e-convenor@example.com', password, role: 'convenor', conference }
const email = 'submissionauthor-$RUN@example.test'
const conf = '/api/conferences/{{conf}}'
const sub = '/api/submissions/{{submission}}'
const draft = { track_id: '{{track}}', title: 'Contract abstract', abstract: 'A synthetic submission abstract.' }
const asAuthor = { as: 'author', generatedIds: 'status_history' }
const collaborator = { full_name: 'Synthetic Coauthor', email: 'coauthor-$RUN@example.test', country: 'np' }
const now = Date.now()

export default [{
  name: 'author form, draft, coauthors and transactional workflow',
  steps: [
    { path: '/api/conferences/notif-$RUN-open', save: { conf: 'conference.id' }, expectStatus: 200 },
    { path: conf + '/author-form', expectStatus: 401 },
    { method: 'POST', path: '/api/auth/login', as: 'outside', body: { ...convenor, conference: 'e2e-conf' }, expectStatus: 200 },
    { path: conf + '/author-form', as: 'outside', expectStatus: 403 },
    { method: 'POST', path: '/api/auth/login', as: 'convenor', body: convenor, expectStatus: 200 },
    { path: conf + '/my-submissions', as: 'convenor', expectStatus: 403 },
    { method: 'POST', path: conf + '/tracks', as: 'convenor', body: { name: 'Abstract contract track' }, expectStatus: 201, save: { track: 'id' } },
    { method: 'POST', path: '/api/auth/register', body: { full_name: 'Submission Contract Author', email, password, phone: '9877777777', requested_role: 'author', conference_id: '{{conf}}' }, expectStatus: 201 },
    { path: conf + '/role-requests?status=pending', as: 'convenor', expectStatus: 200, save: { role: 'requests.0.id' } },
    { method: 'POST', path: '/api/role-requests/{{role}}/approve', as: 'convenor', expectStatus: 200 },
    { method: 'POST', path: '/api/auth/login', as: 'author', body: { email, password, role: 'author', conference }, expectStatus: 200 },
    { path: conf + '/author-form', ...asAuthor, expectStatus: 200, expectJson: { 'tracks.length': 1, 'windows.abstract_submission.is_open': false } },
    { method: 'POST', path: conf + '/submissions', as: 'convenor', body: draft, expectStatus: 403 },
    { method: 'POST', path: conf + '/submissions', ...asAuthor, body: { ...draft, title: 'x', track_id: '' }, expectStatus: 400 },
    { method: 'POST', path: conf + '/submissions', ...asAuthor, body: { ...draft, abstract: 'word '.repeat(3000) }, expectStatus: 400 },
    { method: 'POST', path: conf + '/submissions', ...asAuthor, body: draft, expectStatus: 201, save: { submission: 'id' } },
    { path: sub, as: 'convenor', expectStatus: 404 },
    { path: sub, as: 'outside', expectStatus: 403 },
    { path: sub, ...asAuthor, expectStatus: 200, save: { primary: 'authors.0.id' }, expectJson: { status: 'draft', 'authors.0.is_corresponding': true, can_edit: true } },
    { method: 'PATCH', path: sub, ...asAuthor, body: { title: 'Updated contract abstract', keywords: ['synthetic'], presentation_preference: 'poster' }, expectStatus: 200, expectJson: { title: 'Updated contract abstract', keywords: ['synthetic'] } },
    { method: 'POST', path: sub + '/authors', ...asAuthor, body: { ...collaborator, is_corresponding: true }, expectStatus: 400 },
    { method: 'POST', path: sub + '/authors', ...asAuthor, body: collaborator, expectStatus: 201, save: { coauthor: 'id' } },
    { method: 'POST', path: sub + '/authors', ...asAuthor, body: collaborator, expectStatus: 409 },
    { method: 'PATCH', path: sub + '/authors/{{coauthor}}', ...asAuthor, body: { affiliation: 'Example Institute', author_order: '1' }, expectStatus: 200 },
    { path: sub, ...asAuthor, expectJson: { 'authors.0.affiliation': 'Example Institute', 'authors.1.is_corresponding': true } },
    { method: 'DELETE', path: sub + '/authors/{{primary}}', ...asAuthor, expectStatus: 400 },
    { method: 'DELETE', path: sub + '/authors/{{coauthor}}', ...asAuthor, expectStatus: 200 },
    { method: 'POST', path: sub + '/submit', ...asAuthor, expectStatus: 409 },
    { method: 'PUT', path: conf + '/deadlines', as: 'convenor', body: { deadlines: [{ deadline_type: 'abstract_submission', opens_at: new Date(now - 3600000).toISOString(), closes_at: new Date(now + 3600000).toISOString() }] }, expectStatus: 200 },
    { method: 'POST', path: sub + '/submit', ...asAuthor, concurrentStatuses: [200, 409] },
    { path: conf + '/my-submissions', ...asAuthor, expectStatus: 200, expectJson: { 'submissions.0.status': 'submitted' } },
    { method: 'PATCH', path: sub, ...asAuthor, body: { title: 'Locked title' }, expectStatus: 409 },
    { method: 'POST', path: sub + '/withdraw', ...asAuthor, body: { reason: '  Synthetic withdrawal  ' }, expectStatus: 200, expectJson: { status: 'withdrawn', 'status_history.2.reason': 'Synthetic withdrawal' } },
    { method: 'DELETE', path: sub, ...asAuthor, expectStatus: 409 },
    { method: 'POST', path: conf + '/submissions', ...asAuthor, body: { ...draft, title: 'Draft to remove' }, expectStatus: 201, save: { removed: 'id' } },
    { method: 'DELETE', path: '/api/submissions/{{removed}}', ...asAuthor, expectStatus: 200 },
    { path: '/api/submissions/{{removed}}', ...asAuthor, expectStatus: 404 },
    { path: conf + '/my-submissions', ...asAuthor, expectJson: { 'submissions.length': 1 } },
  ],
}]
