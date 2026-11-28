const password = 'Str0ng!Pass1'
const conference = 'notif-$RUN-open'
const convenor = { email: 'e2e-convenor@example.com', password, role: 'convenor', conference }
const path = '/api/conferences/{{conf}}/settings'
const settings = {
  review_mode: 'double_blind',
  reviews_required: 4,
  max_submissions_per_author: null,
  max_abstract_words: 500,
  max_file_size_mb: 10,
  allowed_file_types: [' PDF ', 'DOCX'],
  authors_see_review_comments: true,
  bidding_enabled: true,
  bidding_start_at: '2030-02-01T12:00:00+05:45',
  bidding_end_at: '2030-02-10T12:00:00+05:45',
  registration_requires_payment: false,
  session_attendance_enabled: true,
  certificate_min_sessions: 2,
  default_currency: ' npr ',
  review_reminders_enabled: true,
  review_reminder_days_before: [7, 3, 1],
  review_overdue_reminder_enabled: false,
}

export default [{
  name: 'convenor settings validation, role boundary and atomic updates',
  steps: [
    { path: '/api/conferences/notif-$RUN-open', save: { conf: 'conference.id' }, expectStatus: 200 },
    { path, expectStatus: 401 },
    { method: 'POST', path: '/api/auth/login', as: 'outside', body: { ...convenor, conference: 'e2e-conf' }, expectStatus: 200 },
    { path, as: 'outside', expectStatus: 403 },
    { method: 'POST', path: '/api/auth/login', as: 'manager', body: { email: 'e2e-staff@example.com', password, role: 'manager', conference }, expectStatus: 200 },
    { path, as: 'manager', expectStatus: 403 },
    { method: 'PATCH', path, as: 'manager', body: settings, expectStatus: 403 },
    { method: 'POST', path: '/api/auth/login', as: 'convenor', body: convenor, expectStatus: 200 },
    { path, as: 'convenor', expectStatus: 200 },
    { method: 'PATCH', path, as: 'convenor', body: {}, expectStatus: 400 },
    { method: 'PATCH', path, as: 'convenor', body: { ...settings, default_currency: 'invalid', allowed_file_types: [], review_reminder_days_before: [0] }, expectStatus: 400 },
    { method: 'PATCH', path, as: 'convenor', body: { ...settings, bidding_start_at: null }, expectStatus: 400 },
    { method: 'PATCH', path, as: 'convenor', body: { ...settings, bidding_end_at: settings.bidding_start_at }, expectStatus: 400 },
    { method: 'PATCH', path, as: 'convenor', body: { ...settings, bidding_start_at: 'invalid' }, expectStatus: 200 },
    { path, as: 'convenor', expectJson: { 'settings.bidding_start_at': null } },
    { method: 'PATCH', path, as: 'convenor', body: settings, concurrentStatuses: [200, 200] },
    { path, as: 'convenor', expectStatus: 200, expectJson: { 'settings.bidding_start_at': '2030-02-01T06:15:00.000Z', 'settings.default_currency': 'NPR', 'settings.allowed_file_types': ['pdf', 'docx'], 'settings.authors_see_review_comments': true } },
    { method: 'POST', path: '/api/auth/admin-login', as: 'admin', body: { email: 'e2e-admin@example.com', password }, expectStatus: 200 },
    { path, as: 'admin', expectStatus: 200 },
    { path: '/api/conferences/00000000-0000-4000-8000-000000000000/settings', as: 'admin', expectStatus: 404 },
  ],
}]
