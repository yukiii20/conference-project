export default [{ name: 'multi-page Unicode programme PDF', steps: [
  { path: '/api/conferences/pdf-$RUN', expectStatus: 200, save: { conferenceId: 'conference.id' } },
  { path: '/api/conferences/{{conferenceId}}/sessions/public/programme.pdf', documentSummary: 'pdf', expectStatus: 200 },
]}]
