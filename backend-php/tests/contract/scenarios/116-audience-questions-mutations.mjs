const password = 'Str0ng!Pass1'
const slug = 'qa-$RUN'
const conf = '/api/conferences/{{conf}}'
const targetBody = 'Synthetic vote target'

export default [{
  name: 'Q&A submit, vote and moderation lifecycle',
  steps: [
    { path: '/api/conferences/' + slug, expectStatus: 200, save: { conf: 'conference.id' } },
    { method: 'POST', path: '/api/auth/login', as: 'attendeeA', body: { email: 'qa-a-$RUN@example.test', password, role: 'attendee', conference: slug }, expectStatus: 200 },
    { method: 'POST', path: '/api/auth/login', as: 'attendeeB', body: { email: 'qa-b-$RUN@example.test', password, role: 'attendee', conference: slug }, expectStatus: 200 },
    { method: 'POST', path: '/api/auth/login', as: 'convenor', body: { email: 'e2e-convenor@example.com', password, role: 'convenor', conference: slug }, expectStatus: 200 },
    { path: conf + '/audience/programme', as: 'attendeeA', expectStatus: 200, save: { session: 'sessions.0.id' } },
    { path: conf + '/audience/sessions/{{session}}/questions', as: 'attendeeA', expectStatus: 200, save: { targetQuestion: 'questions.0.id' }, expectJson: { my_count: 0, limit: 5, 'questions.length': 1, 'questions.0.body': targetBody, 'questions.0.author_name': 'Synthetic Q&A B', 'questions.0.is_mine': false, 'questions.0.vote_count': 0 } },
    { method: 'POST', path: conf + '/audience/sessions/{{session}}/questions', as: 'attendeeA', body: { body: '  Main <b>finding</b>?  ', is_anonymous: true }, expectStatus: 201, save: { ownQuestion: 'id' }, expectJson: { message: 'Your question has been posted.' } },
    { path: conf + '/audience/sessions/{{session}}/questions', as: 'attendeeA', expectStatus: 200, expectJson: { my_count: 1, 'questions.length': 2, 'questions.1.body': 'Main finding?', 'questions.1.author_name': null, 'questions.1.is_mine': true } },
    { method: 'POST', path: conf + '/audience/sessions/{{session}}/questions', as: 'attendeeA', body: { body: 'A second immediate question' }, expectStatus: 429 },
    { method: 'POST', path: conf + '/audience/sessions/{{session}}/questions', as: 'attendeeA', body: { body: 'x'.repeat(301) }, expectStatus: 400 },
    { method: 'POST', path: conf + '/audience/sessions/{{session}}/questions', as: 'attendeeA', body: { body: 'Talk question', presentation_id: '00000000-0000-4000-8000-000000000001' }, expectStatus: 400 },
    { method: 'PUT', path: conf + '/audience/questions/{{ownQuestion}}/vote', as: 'attendeeA', expectStatus: 400 },
    { method: 'PUT', path: conf + '/audience/questions/{{targetQuestion}}/vote', as: 'attendeeA', expectStatus: 200, expectJson: { vote_count: 1 } },
    { method: 'PUT', path: conf + '/audience/questions/{{targetQuestion}}/vote', as: 'attendeeA', expectStatus: 200, expectJson: { vote_count: 1 } },
    { method: 'DELETE', path: conf + '/audience/questions/{{targetQuestion}}/vote', as: 'attendeeA', expectStatus: 200, expectJson: { vote_count: 0 } },
    { method: 'DELETE', path: conf + '/audience/questions/{{targetQuestion}}/vote', as: 'attendeeA', expectStatus: 200, expectJson: { vote_count: 0 } },
    { method: 'PUT', path: conf + '/audience/questions/00000000-0000-4000-8000-000000000001/vote', as: 'attendeeA', expectStatus: 404 },
    { method: 'PUT', path: '/api/conferences/cross-boundary-$RUN/audience/questions/{{targetQuestion}}/vote', as: 'attendeeA', expectStatus: 403 },
    { path: conf + '/sessions/{{session}}/questions/moderate', as: 'attendeeA', expectStatus: 403 },
    { method: 'PATCH', path: conf + '/sessions/{{session}}/questions/{{targetQuestion}}', as: 'attendeeA', body: { status: 'answered' }, expectStatus: 403 },
    { path: conf + '/sessions/{{session}}/questions/moderate', as: 'convenor', expectStatus: 200, expectJson: { 'questions.length': 3, 'questions.0.body': targetBody } },
    { method: 'PATCH', path: conf + '/sessions/{{session}}/questions/{{targetQuestion}}', as: 'convenor', body: { status: 'answered' }, expectStatus: 200, expectJson: { message: 'Updated.' } },
    { method: 'PATCH', path: conf + '/sessions/{{session}}/questions/{{targetQuestion}}', as: 'convenor', body: { status: 'answered' }, expectStatus: 200, expectJson: { message: 'Updated.' } },
    { path: conf + '/sessions/{{session}}/questions/moderate?status=answered', as: 'convenor', expectStatus: 200, expectJson: { 'questions.length': 1, 'questions.0.author_name': 'Synthetic Q&A B', 'questions.0.status': 'answered' } },
    { method: 'DELETE', path: conf + '/sessions/{{session}}/questions/{{targetQuestion}}', as: 'convenor', expectStatus: 200, expectJson: { message: 'Question deleted.' } },
    { method: 'DELETE', path: conf + '/sessions/{{session}}/questions/{{targetQuestion}}', as: 'convenor', expectStatus: 404 },
    { path: conf + '/sessions/{{session}}/questions/moderate', as: 'convenor', expectStatus: 200, expectJson: { 'questions.length': 2 } },
  ],
}]
