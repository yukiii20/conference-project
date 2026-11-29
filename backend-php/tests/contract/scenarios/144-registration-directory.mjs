const slug = 'notif-$RUN-open'
const conference = '/api/conferences/{{conference}}'
const directory = conference + '/registrations'
const qr = conference + '/my-registration/qr.png'
const login = (as, role, email) => ({
  method: 'POST', path: '/api/auth/login', as,
  body: { email, password: 'Str0ng!Pass1', role, conference: slug }, expectStatus: 200,
})

export default [{ name: 'registration directory, CSV export and owner ticket QR', steps: [
  { path: '/api/conferences/' + slug, expectStatus: 200, save: { conference: 'conference.id' } },
  { path: directory, as: 'anonymous', expectStatus: 401 },
  { path: directory + '/export.csv', as: 'anonymous', expectStatus: 401 },
  { path: qr, as: 'anonymous', expectStatus: 401 },
  login('convenor', 'convenor', 'e2e-convenor@example.com'),
  { path: directory, as: 'convenor', expectStatus: 200, expectJson: { total: 2, page: 1, page_size: 50 } },
  { path: directory + '?search=pending&status=pending&payment=awaiting_receipt&audience=only', as: 'convenor', expectStatus: 200,
    expectJson: { total: 1, 'registrations.0.status': 'pending', 'registrations.0.has_receipt': 0, 'registrations.0.is_audience': 1 } },
  { path: directory + '?status=confirmed&audience=without', as: 'convenor', expectStatus: 200, expectJson: { total: 0 } },
  { path: directory + '?page=2', as: 'convenor', expectStatus: 200, expectJson: { total: 2, page: 2, 'registrations.length': 0 } },
  { path: directory + '?page=bad&payment=invalid', as: 'convenor', expectStatus: 200, expectJson: { total: 2, page: 1 } },
  { path: directory + '/export.csv', as: 'convenor', expectStatus: 200 },
  login('confirmed', 'attendee', 'contract-attendee-confirmed-$RUN@example.com'),
  { path: directory, as: 'confirmed', expectStatus: 403 },
  { path: directory + '/export.csv', as: 'confirmed', expectStatus: 403 },
  { path: qr, as: 'confirmed', expectStatus: 200, imageSummary: true, expectQrPath: '/checkin/qr-fixture-$RUN-confirmed' },
  { path: '/api/conferences/00000000-0000-4000-8000-000000000001/my-registration/qr.png', as: 'confirmed', expectStatus: 403 },
  login('pending', 'attendee', 'contract-attendee-pending-$RUN@example.com'),
  { path: qr, as: 'pending', expectStatus: 404 },
] }]
