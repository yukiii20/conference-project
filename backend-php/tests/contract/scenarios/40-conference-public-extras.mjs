export default [{
  name: 'public conference aggregate and deadline routes take precedence over slug lookup',
  steps: [
    { path: '/api/conferences/public-deadlines', expectStatus: 400 },
    { path: '/api/conferences/public-deadlines?deadline_type=%20', expectStatus: 400 },
    { path: '/api/conferences/public-deadlines?deadline_type=' + 'a'.repeat(51), expectStatus: 400 },
    { path: '/api/conferences/public-deadlines?deadline_type=unlisted', expectStatus: 200, expectJson: { deadlines: [] } },
    { path: '/api/conferences/public-deadlines?deadline_type=%20registration%20', expectStatus: 200, sharedState: true },
    { path: '/api/conferences/public-track-count', expectStatus: 200, sharedState: true },
    { path: '/api/conferences/public-stats', expectStatus: 200, sharedState: true },
  ],
}]
