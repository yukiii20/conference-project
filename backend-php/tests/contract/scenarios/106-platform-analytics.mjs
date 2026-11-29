const password = 'Str0ng!Pass1'
const range = 'from=2026-11-27&to=2026-11-29'

export default [{
  name: 'platform analytics authorization, local-date aggregation and validation',
  steps: [
    { path: `/api/admin/analytics?${range}`, as: 'anonymous', expectStatus: 401 },
    { method: 'POST', path: '/api/auth/login', as: 'convenor', body: {
      email: 'e2e-convenor@example.com', password, role: 'convenor', conference: 'e2e-conf',
    }, expectStatus: 200 },
    { path: `/api/admin/analytics?${range}`, as: 'convenor', expectStatus: 403 },
    { method: 'POST', path: '/api/auth/admin-login', as: 'admin', body: {
      email: 'e2e-admin@example.com', password,
    }, expectStatus: 200 },
    { path: `/api/admin/analytics?${range}`, as: 'admin', expectStatus: 200,
      expectJson: { 'range.from': '2026-11-27', 'range.to': '2026-11-29', 'users_over_time.length': 3, 'emails_per_day.length': 3 } },
    { path: '/api/admin/analytics?from=not-a-date', as: 'admin', expectStatus: 400 },
    { path: '/api/admin/analytics?to=2026-11-29', as: 'admin', expectStatus: 200,
      expectJson: { 'range.to': '2026-11-29', 'users_over_time.length': 30, 'emails_per_day.length': 30 } },
    { path: '/api/admin/analytics?from=2026-11-29&to=2026-11-27', as: 'admin', expectStatus: 200,
      expectJson: { 'range.from': '2026-11-29', 'range.to': '2026-11-27', 'users_over_time.length': 0, 'emails_per_day.length': 0 } },
  ],
}]
