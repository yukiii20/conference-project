const slug = 'notif-$RUN-open'
const conf = '/api/conferences/{{conference}}'
const audience = conf + '/audience/materials'
const download = (kind) => audience + '/' + kind + '/{{submission}}/download'
const password = 'Str0ng!Pass1'
const login = (as, role, email) => ({
  method: 'POST', path: '/api/auth/login', as, body: { email, password, role, conference: slug }, expectStatus: 200,
})
export default [{ name: 'select and protect newest consented slides and preferred final paper', steps: [
  { path: '/api/conferences/' + slug, expectStatus: 200, save: { conference: 'conference.id' } },
  { path: conf + '/abstracts/public', expectStatus: 200, save: { submission: 'abstracts.0.id' } },
  { path: download('paper'), as: 'anonymous', expectStatus: 401 },
  login('pending', 'attendee', 'contract-attendee-pending-$RUN@example.com'),
  { path: download('paper'), as: 'pending', expectStatus: 403 },
  login('confirmed', 'attendee', 'contract-attendee-confirmed-$RUN@example.com'),
  { path: audience, as: 'confirmed', expectStatus: 200, expectJson: {
    'materials.length': 2, 'materials.0.kind': 'slides', 'materials.0.filename': 'latest-slides.pdf',
    'materials.1.kind': 'paper', 'materials.1.filename': 'preferred-paper.pdf',
  } },
  { path: download('invalid'), as: 'confirmed', expectStatus: 404 },
  { path: download('paper'), as: 'confirmed', expectStatus: 200 },
  { path: download('slides'), as: 'confirmed', expectStatus: 200 },
  login('author', 'author', 'contract-author-$RUN@example.com'),
  { method: 'PUT', path: conf + '/submissions/{{submission}}/audience-consent', as: 'author',
    body: { slides_allowed: true, paper_allowed: false }, expectStatus: 200 },
  { path: audience, as: 'confirmed', expectStatus: 200, expectJson: { 'materials.length': 1, 'materials.0.kind': 'slides' } },
  { path: download('paper'), as: 'confirmed', expectStatus: 404 },
  { path: download('slides'), as: 'confirmed', expectStatus: 200 },
] }]
