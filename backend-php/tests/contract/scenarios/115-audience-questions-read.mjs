const password = 'Str0ng!Pass1'
const conf = '/api/conferences/{{conf}}'
export default [{
  name: 'audience session questions are scoped and protected',
  steps: [
    { path: '/api/conferences/e2e-conf', expectStatus: 200, save: { conf: 'conference.id' } },
    { method: 'POST', path: '/api/auth/admin-login', as: 'admin', body: { email: 'e2e-admin@example.com', password }, expectStatus: 200 },
    { path: conf + '/audience/programme', as: 'admin', expectStatus: 200, save: { session: 'sessions.0.id' } },
    { path: conf + '/audience/sessions/{{session}}/questions', expectStatus: 401 },
    { method: 'POST', path: '/api/auth/login', as: 'author', body: { email: 'e2e-author@example.com', password, role: 'author', conference: 'e2e-conf' }, expectStatus: 200 },
    { path: conf + '/audience/sessions/{{session}}/questions', as: 'author', expectStatus: 403 },
    { path: conf + '/audience/sessions/{{session}}/questions', as: 'admin', expectStatus: 200, save: { firstQuestion: 'questions.0.id' }, expectJson: { my_count: 1, limit: 5, 'questions.length': 3, 'questions.0.body': 'Synthetic Q&A answered audienceq115', 'questions.0.author_name': 'E2E Author', 'questions.0.is_mine': false, 'questions.0.vote_count': 4, 'questions.1.body': 'Synthetic Q&A anonymous audienceq115', 'questions.1.author_name': null, 'questions.1.voted_by_me': true, 'questions.2.body': 'Synthetic Q&A hidden own audienceq115', 'questions.2.is_mine': true } },
    { path: conf + '/audience/sessions/{{session}}/questions?sort=recent', as: 'admin', expectStatus: 200, expectJson: { 'questions.length': 3 } },
    { path: conf + '/audience/sessions/00000000-0000-4000-8000-000000000000/questions', as: 'admin', expectStatus: 404 },
    { path: conf + '/sessions/{{session}}/questions/moderate', expectStatus: 401 },
    { path: conf + '/sessions/{{session}}/questions/moderate', as: 'author', expectStatus: 403 },
    { path: conf + '/sessions/{{session}}/questions/moderate?sort=recent&status=visible', as: 'admin', expectStatus: 200, expectJson: { 'questions.length': 1, 'questions.0.body': 'Synthetic Q&A anonymous audienceq115', 'questions.0.author_name': null, 'questions.0.moderated_at': null } },
    { path: conf + '/sessions/{{session}}/questions/moderate', as: 'admin', expectStatus: 200, expectJson: { 'questions.length': 3, 'questions.0.body': 'Synthetic Q&A answered audienceq115' } },
    { path: conf + '/sessions/00000000-0000-4000-8000-000000000000/questions/moderate', as: 'admin', expectStatus: 404 },
    { method: 'POST', path: conf + '/audience/sessions/{{session}}/questions', expectStatus: 401, body: { body: 'unauthenticated' } },
    { method: 'POST', path: conf + '/audience/sessions/{{session}}/questions', as: 'author', expectStatus: 403, body: { body: 'unauthorized role' } },
    { method: 'POST', path: conf + '/audience/sessions/{{session}}/questions', as: 'admin', expectStatus: 403, body: { body: '<script>invalid question</script>' } },
    { method: 'PUT', path: conf + '/audience/questions/{{firstQuestion}}/vote', expectStatus: 401 },
    { method: 'PUT', path: conf + '/audience/questions/{{firstQuestion}}/vote', as: 'author', expectStatus: 403 },
    { method: 'DELETE', path: conf + '/audience/questions/{{firstQuestion}}/vote', as: 'author', expectStatus: 403 },
  ],
}]
