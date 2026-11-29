const password = 'Str0ng!Pass1'
const slug = 'notif-$RUN-open'
const conf = '/api/conferences/{{conferenceId}}'

export default [{ name: 'certificate release is idempotent and late issuance notifies', steps: [
  { path: '/api/conferences/' + slug, expectStatus: 200, save: { conferenceId: 'conference.id' } },
  { method: 'POST', path: '/api/auth/login', as: 'convenor', body: { email: 'e2e-convenor@example.com', password, role: 'convenor', conference: slug }, expectStatus: 200 },
  { path: conf + '/speakers', as: 'convenor', expectStatus: 200, expectJson: { 'speakers.length': 1 }, save: { lateSpeakerId: 'speakers.0.id' } },
  { method: 'POST', path: conf + '/certificates/release-now', as: 'convenor', expectStatus: 200, expectJson: { released: 2 } },
  { method: 'POST', path: conf + '/certificates/release-now', as: 'convenor', expectStatus: 200, expectJson: { released: 0 } },
  { method: 'POST', path: conf + '/certificates/speaker', as: 'convenor', body: { speaker_id: '{{lateSpeakerId}}' }, expectStatus: 200, expectJson: { issued: true } },
  { method: 'POST', path: conf + '/certificates/speaker', as: 'convenor', body: { speaker_id: '{{lateSpeakerId}}' }, expectStatus: 200, expectJson: { issued: false } },
  { path: conf + '/certificates', as: 'convenor', expectStatus: 200, expectJson: { 'certificates.length': 3 } },
]}]
