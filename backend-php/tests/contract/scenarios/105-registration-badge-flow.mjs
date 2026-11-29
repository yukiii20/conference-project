const password = 'Str0ng!Pass1'
const slug = 'badge-$RUN'
const conf = '/api/conferences/{{conferenceId}}'

export default [{
  name: 'public registration prerequisite and badge candidate filters',
  steps: [
    { path: '/api/conferences/' + slug, expectStatus: 200, save: { conferenceId: 'conference.id' } },
    { path: conf + '/registration-categories/public', as: 'anonymous', expectStatus: 200, expectJson: { open: true, 'categories.length': 1, 'categories.0.name': 'General', 'categories.0.current_fee': null, 'categories.0.priced': false }, save: { categoryId: 'categories.0.id' } },
    { method: 'POST', path: conf + '/register', as: 'anonymous', body: { category_id: '{{categoryId}}' }, expectStatus: 401 },
    { method: 'POST', path: '/api/auth/login', as: 'author', body: { email: 'badge-$RUN@example.test', password, role: 'author', conference: slug }, expectStatus: 200 },
    { method: 'POST', path: conf + '/register', as: 'author', body: { category_id: 'not-a-uuid' }, expectStatus: 400 },
    { method: 'POST', path: conf + '/register', as: 'author', body: { category_id: '{{categoryId}}' }, expectStatus: 201, generatedRegistrationNumber: true, save: { registrationId: 'id' }, expectJson: { status: 'confirmed', amount_due: 0, currency: 'NPR' } },
    { method: 'POST', path: '/api/auth/login', as: 'staff', body: { email: 'badge-staff-$RUN@example.test', password, role: 'staff', conference: slug }, expectStatus: 200 },
    { path: conf + '/registrations/badges?role=author', as: 'staff', expectStatus: 200, expectJson: { 'candidates.length': 1, 'candidates.0.full_name': 'Synthetic Badge Author', 'candidates.0.category_name': 'General', 'candidates.0.role_label': 'Author', 'candidates.0.checked_in_today': false, 'candidates.0.printed': false }, save: { selectedRegistrationId: 'candidates.0.registration_id' } },
    { path: conf + '/registrations/badges?category_id={{categoryId}}&not_printed_only=1', as: 'staff', expectStatus: 200, expectJson: { 'candidates.length': 1, 'candidates.0.printed': false } },
    { path: conf + '/registrations/badges?role=reviewer', as: 'staff', expectStatus: 200, expectJson: { 'candidates.length': 0 } },
    { path: conf + '/registrations/badges?checked_in_today=1', as: 'staff', expectStatus: 200, expectJson: { 'candidates.length': 0 } },
    { path: conf + '/registrations/badges?ids=not-a-uuid', as: 'staff', expectStatus: 400 },
  ],
}]
