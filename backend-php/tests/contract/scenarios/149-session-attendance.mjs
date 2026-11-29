const slug = 'notif-$RUN-open'
const conference = '/api/conferences/{{conference}}'
const qr = conference + '/sessions/{{first}}/checkin'
const manual = conference + '/sessions/{{second}}/checkin/manual'
const password = 'Str0ng!Pass1'
const qrBody = { qr_token: 'qr-fixture-$RUN-confirmed' }
const session = (title, hours) => ({
  title, session_type: 'paper', track_id: null, room_id: '{{room}}',
  starts_at: new Date(Date.now() + hours * 3600000).toISOString(),
  ends_at: new Date(Date.now() + (hours + 1) * 3600000).toISOString(),
  status: 'published', delivery_mode: 'in_person',
})
export default [{ name: 'conference and chair session attendance boundaries', steps: [
  { path: '/api/conferences/' + slug, expectStatus: 200, save: { conference: 'conference.id' } },
  { method: 'POST', path: '/api/auth/login', as: 'convenor',
    body: { email: 'e2e-convenor@example.com', password, role: 'convenor', conference: slug }, expectStatus: 200 },
  { method: 'POST', path: conference + '/rooms', as: 'convenor',
    body: { name: 'Session Attendance $RUN', equipment: [] }, expectStatus: 201, save: { room: 'id' } },
  { method: 'POST', path: conference + '/sessions', as: 'convenor',
    body: session('QR attendance $RUN', 1), expectStatus: 201, save: { first: 'id' } },
  { method: 'POST', path: conference + '/sessions', as: 'convenor',
    body: session('Manual attendance $RUN', 3), expectStatus: 201, save: { second: 'id' } },
  { method: 'POST', path: qr, as: 'anonymous', body: qrBody, expectStatus: 401 },
  { method: 'POST', path: qr, as: 'convenor', body: { qr_token: ' ' }, expectStatus: 400 },
  { method: 'POST', path: qr, as: 'convenor', body: { qr_token: 'unknown-synthetic-token' }, expectStatus: 404 },
  { path: conference + '/registrations?status=confirmed', as: 'convenor', expectStatus: 200,
    save: { registration: 'registrations.0.id' } },
  { path: conference + '/registrations?status=pending', as: 'convenor', expectStatus: 200,
    save: { pending: 'registrations.0.id' } },
  { method: 'POST', path: manual, as: 'convenor', body: { registration_id: '{{pending}}' }, expectStatus: 400 },
  { method: 'POST', path: '/api/auth/login', as: 'chair',
    body: { email: 'contract-chair-$RUN@example.com', password, role: 'session_chair', conference: slug }, expectStatus: 200, save: { chair: 'user.id' } },
  { method: 'POST', path: qr, as: 'chair', body: qrBody, expectStatus: 403 },
  { method: 'POST', path: conference + '/sessions/{{first}}/chairs', as: 'convenor', body: { user_id: '{{chair}}' }, expectStatus: 201 },
  { method: 'POST', path: qr, as: 'chair', body: qrBody, expectStatus: 200, expectJson: { full_name: 'Contract confirmed Attendee' } },
  { method: 'POST', path: qr, as: 'chair', body: qrBody, expectStatus: 409 },
  { method: 'POST', path: manual, as: 'chair', body: { registration_id: '{{registration}}' }, expectStatus: 403 },
  { method: 'POST', path: manual, as: 'convenor', body: { registration_id: '{{registration}}' }, expectStatus: 200,
    expectJson: { full_name: 'Contract confirmed Attendee' } },
  { method: 'POST', path: manual, as: 'convenor', body: { registration_id: '{{registration}}' }, expectStatus: 409 },
] }]
