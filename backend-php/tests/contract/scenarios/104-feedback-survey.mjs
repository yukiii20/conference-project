const password = 'Str0ng!Pass1'
const slug = 'feedback-$RUN'
const conf = '/api/conferences/{{conf}}'
const opens = new Date(Date.now() - 60 * 60 * 1000).toISOString()
const closes = new Date(Date.now() + 24 * 60 * 60 * 1000).toISOString()
const survey = { title: 'Synthetic feedback survey', intro: 'Contract survey.', opens_at: opens, closes_at: closes, allow_anonymous: true,
  custom_questions: [
    { kind: 'choice', prompt: 'Was this useful?', options: ['Helpful', 'Not yet'], is_required: true },
    { kind: 'text', prompt: 'Any final note?', options: [], is_required: false },
  ] }

export default [{
  name: 'feedback survey lifecycle, eligibility, anonymous response, results and invitations',
  steps: [
    { path: '/api/conferences/' + slug, expectStatus: 200, save: { conf: 'conference.id' } },
    { path: conf + '/feedback-survey', as: 'anonymous', expectStatus: 401 },
    { method: 'POST', path: '/api/auth/login', as: 'convenor', body: { email: 'e2e-convenor@example.com', password, role: 'convenor', conference: slug }, expectStatus: 200 },
    { path: '/api/conferences/feedback-zp$RUN/feedback-survey', as: 'convenor', expectStatus: 403 },
    { path: conf + '/feedback-survey', as: 'convenor', expectStatus: 200, expectJson: { survey: null, 'stats.eligible': 2, 'questions.length': 0 } },
    { method: 'PUT', path: conf + '/feedback-survey', as: 'convenor', body: { ...survey, closes_at: new Date(Date.now() - 2 * 60 * 60 * 1000).toISOString() }, expectStatus: 400 },
    { method: 'PUT', path: conf + '/feedback-survey', as: 'convenor', body: survey, expectStatus: 200, save: { overall: 'questions.0.id', bestSession: 'questions.4.id', choice: 'questions.5.id', comment: 'questions.7.id' }, expectJson: { 'survey.title': 'Synthetic feedback survey', 'questions.length': 8, 'stats.eligible': 2 } },
    { method: 'PATCH', path: conf + '/feedback-survey/open', as: 'convenor', body: { is_open: true }, expectStatus: 200, expectJson: { 'survey.is_open': true, 'survey.accepting_responses': true } },
    { path: conf + '/feedback-survey/form', as: 'anonymous', expectStatus: 401 },
    { method: 'POST', path: '/api/auth/login', as: 'author', body: { email: 'e2e-author@example.com', password, role: 'author', conference: slug }, expectStatus: 200 },
    { path: conf + '/feedback-survey/form', as: 'author', expectStatus: 403 },
    { method: 'POST', path: '/api/auth/login', as: 'chair', body: { email: 'e2e-chair@example.com', password, role: 'session_chair', conference: slug }, expectStatus: 200 },
    { path: conf + '/feedback-survey/form', as: 'chair', expectStatus: 200, save: { session: 'sessions.0.id' }, expectJson: { 'survey.accepting_responses': true, 'questions.length': 8, 'sessions.length': 1, responded: false } },
    { method: 'POST', path: conf + '/feedback-survey/responses', as: 'chair', body: { is_anonymous: true, answers: [] }, expectStatus: 400 },
    { method: 'POST', path: conf + '/feedback-survey/responses', as: 'chair', body: { is_anonymous: true, answers: [
      { question_id: '{{overall}}', rating: 4 }, { question_id: '{{choice}}', choice: 'Not listed' },
    ] }, expectStatus: 400 },
    { method: 'POST', path: conf + '/feedback-survey/responses', as: 'chair', body: { is_anonymous: true, answers: [
      { question_id: '{{overall}}', rating: 4 }, { question_id: '{{bestSession}}', session_id: '{{session}}' },
      { question_id: '{{choice}}', choice: 'Helpful' }, { question_id: '{{comment}}', text: 'Anonymous feedback' },
    ] }, expectStatus: 201 },
    { method: 'POST', path: conf + '/feedback-survey/responses', as: 'chair', body: { is_anonymous: true, answers: [{ question_id: '{{overall}}', rating: 5 }] }, expectStatus: 409 },
    { path: conf + '/feedback-survey/form', as: 'chair', expectStatus: 200, expectJson: { responded: true } },
    { path: '/api/me/feedback', as: 'chair', expectStatus: 200, expectJson: { 'surveys.length': 1, 'surveys.0.responded': true, 'surveys.0.title': 'Synthetic feedback survey' } },
    { path: conf + '/feedback-survey/results', as: 'convenor', expectStatus: 200, expectJson: { response_count: 1, eligible_count: 2, overall_average: 4, 'questions.5.counts.0.count': 1, 'questions.7.comments.0.respondent_name': null } },
    { path: conf + '/feedback-survey/results.xlsx', as: 'convenor', expectStatus: 200, documentSummary: 'xlsx', expectDocumentSubset: { sheetName: 'Summary', rowCount: 9, columnCount: 10, headerBold: true } },
    { method: 'POST', path: conf + '/feedback-survey/invite', as: 'author', expectStatus: 403 },
    { method: 'POST', path: conf + '/feedback-survey/invite', as: 'convenor', expectStatus: 200, expectJson: { sent: 1, still_to_invite: 0, 'quota.dailyLimit': 300 }, globalQuota: true },
    { path: conf + '/feedback-survey', as: 'convenor', expectStatus: 200, expectJson: { 'stats.eligible': 2, 'stats.invited': 1, 'stats.responses': 1, 'stats.not_invited': 0 } },
  ],
}]
