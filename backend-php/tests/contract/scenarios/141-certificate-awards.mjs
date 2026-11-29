const password = 'Str0ng!Pass1'
const slug = 'notif-$RUN-open'
const conf = '/api/conferences/{{conferenceId}}'

export default [{ name: 'best-paper and linked-speaker certificate issuance is idempotent', steps: [
  { path: '/api/conferences/' + slug, expectStatus: 200, save: { conferenceId: 'conference.id' } },
  { method: 'POST', path: '/api/auth/login', as: 'convenor', body: { email: 'e2e-convenor@example.com', password, role: 'convenor', conference: slug }, expectStatus: 200 },
  { path: conf + '/submissions?q=Review%20Portal%20paper', as: 'convenor', expectStatus: 200, expectJson: { 'submissions.length': 1 }, save: { submissionId: 'submissions.0.id' } },
  { path: conf + '/speakers', as: 'convenor', expectStatus: 200, expectJson: { 'speakers.length': 1 }, save: { speakerId: 'speakers.0.id' } },
  { method: 'POST', path: conf + '/certificates/best-paper', as: 'convenor', body: { submission_id: '{{submissionId}}' }, expectStatus: 200, expectJson: { issued: 1, skipped: 0 } },
  { method: 'POST', path: conf + '/certificates/best-paper', as: 'convenor', body: { submission_id: '{{submissionId}}' }, expectStatus: 200, expectJson: { issued: 0, skipped: 1 } },
  { method: 'POST', path: conf + '/certificates/best-paper', as: 'convenor', body: { submission_id: '00000000-0000-4000-8000-000000000000' }, expectStatus: 404 },
  { method: 'POST', path: conf + '/certificates/speaker', as: 'convenor', body: { speaker_id: '{{speakerId}}' }, expectStatus: 200, expectJson: { issued: true } },
  { method: 'POST', path: conf + '/certificates/speaker', as: 'convenor', body: { speaker_id: '{{speakerId}}' }, expectStatus: 200, expectJson: { issued: false } },
  { path: conf + '/certificates', as: 'convenor', expectStatus: 200, expectJson: { 'certificates.length': 2 } },
]}]
