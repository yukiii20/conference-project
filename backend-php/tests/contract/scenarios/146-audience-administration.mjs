const slug = 'notif-$RUN-open'
const conf = '/api/conferences/{{conference}}'
const consent = conf + '/submissions/{{submission}}/audience-consent'
const settings = conf + '/audience-settings'
const report = conf + '/audience-report'
const password = 'Str0ng!Pass1'
const settingsBody = {
  qa_minutes_after_end: 60, audience_feedback_closes_at: '2030-02-03T16:30:00+05:45',
  schedule_change_emails: false, audience_abstracts_enabled: true, public_abstracts_enabled: false,
}

export default [{ name: 'Audience settings, linked-author consent and report access', steps: [
  { path: '/api/conferences/' + slug, expectStatus: 200, save: { conference: 'conference.id' } },
  { path: conf + '/abstracts/public', expectStatus: 200, save: { submission: 'abstracts.0.id' } },
  { path: report, as: 'anonymous', expectStatus: 401 },
  { method: 'POST', path: '/api/auth/login', as: 'convenor',
    body: { email: 'e2e-convenor@example.com', password, role: 'convenor', conference: slug }, expectStatus: 200 },
  { path: report, as: 'convenor', expectStatus: 200, expectJson: { 'summary.audience_members': 2, 'summary.confirmed': 1 } },
  { path: report + '/export.csv', as: 'convenor', expectStatus: 200 },
  { path: report + '/questions.csv', as: 'convenor', expectStatus: 200 },
  { method: 'PUT', path: settings, as: 'convenor', body: { ...settingsBody, qa_minutes_after_end: -1 }, expectStatus: 400 },
  { method: 'PUT', path: settings, as: 'convenor', body: { ...settingsBody, audience_feedback_closes_at: 'invalid' }, expectStatus: 400 },
  { method: 'PUT', path: settings, as: 'convenor', body: settingsBody, expectStatus: 200,
    expectJson: { 'settings.qa_minutes_after_end': 60, 'settings.audience_feedback_closes_at': '2030-02-03T10:45:00.000Z' } },
  { path: conf + '/abstracts/public', as: 'anonymous', expectStatus: 404 },
  { path: consent, as: 'convenor', expectStatus: 200 },
  { method: 'POST', path: '/api/auth/login', as: 'author',
    body: { email: 'contract-author-$RUN@example.com', password, role: 'author', conference: slug }, expectStatus: 200 },
  { method: 'PUT', path: settings, as: 'author', body: settingsBody, expectStatus: 403 },
  { path: report + '/questions.csv', as: 'author', expectStatus: 403 },
  { path: consent, as: 'author', expectStatus: 200 },
  { method: 'PUT', path: consent, as: 'author', body: { slides_allowed: true, paper_allowed: true }, expectStatus: 200,
    expectJson: { slides_allowed: true, paper_allowed: true } },
  { path: consent, as: 'convenor', expectStatus: 200, expectJson: { slides_allowed: true, paper_allowed: true } },
  { method: 'POST', path: '/api/auth/login', as: 'attendee',
    body: { email: 'contract-attendee-confirmed-$RUN@example.com', password, role: 'attendee', conference: slug }, expectStatus: 200 },
  { path: consent, as: 'attendee', expectStatus: 404 },
  { method: 'PUT', path: consent, as: 'attendee', body: { slides_allowed: false, paper_allowed: false }, expectStatus: 404 },
  { path: conf + '/audience/materials/slides/{{submission}}/download', as: 'attendee', expectStatus: 404 },
] }]
