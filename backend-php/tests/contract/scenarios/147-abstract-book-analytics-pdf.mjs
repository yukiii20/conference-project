const slug = 'notif-$RUN-open'
const conference = '/api/conferences/{{conference}}'
const book = conference + '/abstract-book'
const analytics = conference + '/analytics/report.pdf'
const platform = '/api/admin/analytics/report.pdf'
const query = '?from=2026-11-25&to=2026-11-27'
const password = 'Str0ng!Pass1'
const pdf = { documentSummary: 'pdf', pdfLayout: true }

export default [{ name: 'abstract book storage and visibility and Analytics PDF downloads', steps: [
  { path: '/api/conferences/' + slug, expectStatus: 200, save: { conference: 'conference.id' } },
  { path: book, as: 'anonymous', expectStatus: 401 },
  { path: book + '/public', as: 'anonymous', expectStatus: 200, expectJson: { available: false, generated_at: null } },
  { path: book + '/public.pdf', as: 'anonymous', expectStatus: 404 },
  { path: analytics, as: 'anonymous', expectStatus: 401 },
  { path: platform, as: 'anonymous', expectStatus: 401 },
  { method: 'POST', path: '/api/auth/login', as: 'convenor',
    body: { email: 'e2e-convenor@example.com', password, role: 'convenor', conference: slug }, expectStatus: 200 },
  { path: platform, as: 'convenor', expectStatus: 403 },
  { path: analytics + '?from=invalid', as: 'convenor', expectStatus: 400 },
  { path: analytics + query, as: 'convenor', expectStatus: 200, ...pdf },
  { path: book, as: 'convenor', expectStatus: 200, expectJson: { book: null, accepted_count: 1, submitted_count: 1 } },
  { method: 'PATCH', path: book + '/publish', as: 'convenor', body: { is_published: true }, expectStatus: 404 },
  { method: 'POST', path: book + '/generate', as: 'convenor', body: { order: 'invalid' }, expectStatus: 400 },
  { method: 'POST', path: book + '/generate', as: 'convenor', body: {}, expectStatus: 200,
    expectJson: { 'book.abstract_count': 1, 'book.page_count': 4, 'book.is_published': false, 'book.options.order': 'track' } },
  { path: book + '/download', as: 'anonymous', expectStatus: 401 },
  { path: book + '/download', as: 'convenor', expectStatus: 200, ...pdf },
  { path: book + '/public.pdf', as: 'anonymous', expectStatus: 404 },
  { method: 'PATCH', path: book + '/publish', as: 'convenor', body: { is_published: true }, expectStatus: 200 },
  { path: book + '/public', as: 'anonymous', expectStatus: 200, expectJson: { available: true } },
  { path: book + '/public.pdf', as: 'anonymous', expectStatus: 200, ...pdf },
  { method: 'POST', path: book + '/generate', as: 'convenor', body: { order: 'title' }, expectStatus: 200,
    expectJson: { 'book.abstract_count': 1, 'book.page_count': 4, 'book.is_published': true, 'book.options.order': 'title' } },
  { method: 'PATCH', path: book + '/publish', as: 'convenor', body: { is_published: false }, expectStatus: 200 },
  { path: book + '/public.pdf', as: 'anonymous', expectStatus: 404 },
  { method: 'POST', path: '/api/auth/admin-login', as: 'admin',
    body: { email: 'e2e-admin@example.com', password }, expectStatus: 200 },
  { path: platform + query, as: 'admin', expectStatus: 200, ...pdf },
] }]
