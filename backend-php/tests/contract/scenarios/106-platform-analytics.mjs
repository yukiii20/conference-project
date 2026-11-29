const password = 'Str0ng!Pass1'
const range = 'from=2026-11-27&to=2026-11-29'

export default [{
  name: 'platform analytics authorization, local-date aggregation and validation',
  steps: [
    { path: '/api/conferences/e2e-conf', save: { conferenceId: 'conference.id' }, expectStatus: 200 },
    { path: '/api/conferences/notif-$RUN-open', save: { otherConferenceId: 'conference.id' }, expectStatus: 200 },
    { path: `/api/admin/analytics?${range}`, as: 'anonymous', expectStatus: 401 },
    { path: `/api/admin/analytics/report.xlsx?${range}`, as: 'anonymous', expectStatus: 401 },
    { path: `/api/conferences/{{conferenceId}}/analytics/report.xlsx?${range}`, as: 'anonymous', expectStatus: 401 },
    { method: 'POST', path: '/api/auth/login', as: 'convenor', body: {
      email: 'e2e-convenor@example.com', password, role: 'convenor', conference: 'e2e-conf',
    }, expectStatus: 200 },
    { path: `/api/admin/analytics?${range}`, as: 'convenor', expectStatus: 403 },
    { path: `/api/admin/analytics/report.xlsx?${range}`, as: 'convenor', expectStatus: 403 },
    { path: `/api/conferences/{{otherConferenceId}}/analytics/report.xlsx?${range}`, as: 'convenor', expectStatus: 403 },
    { path: `/api/conferences/{{conferenceId}}/analytics/report.xlsx?${range}`, as: 'convenor', documentSummary: 'xlsx', allSheets: true, expectStatus: 200,
      expectDocumentSubset: { sheetName: 'Submissions per day', columnCount: 2, rows: [['Date', 'Count']], sheetNames: [
        'Submissions per day', 'Submissions per track', 'Acceptance rate', 'Review progress', 'Avg review score per track',
        'Registrations over time', 'Registrations by category', 'Check-ins per hour', 'Attendance rate',
      ] } },
    { path: '/api/conferences/{{conferenceId}}/analytics/report.xlsx?from=not-a-date', as: 'convenor', expectStatus: 400 },
    { method: 'POST', path: '/api/auth/admin-login', as: 'admin', body: {
      email: 'e2e-admin@example.com', password,
    }, expectStatus: 200 },
    { path: `/api/admin/analytics?${range}`, as: 'admin', expectStatus: 200,
      expectJson: { 'range.from': '2026-11-27', 'range.to': '2026-11-29', 'users_over_time.length': 3, 'emails_per_day.length': 3 } },
    { path: `/api/admin/analytics/report.xlsx?${range}`, as: 'admin', documentSummary: 'xlsx', allSheets: true, expectStatus: 200,
      expectDocumentSubset: { sheetName: 'Conferences by status', columnCount: 2, rows: [['Status', 'Count']], sheetNames: [
        'Conferences by status', 'Users over time', 'Emails per day', 'Suggestions per week',
      ] } },
    { path: '/api/admin/analytics?from=not-a-date', as: 'admin', expectStatus: 400 },
    { path: '/api/admin/analytics/report.xlsx?from=not-a-date', as: 'admin', expectStatus: 400 },
    { path: '/api/admin/analytics?to=2026-11-29', as: 'admin', expectStatus: 200,
      expectJson: { 'range.to': '2026-11-29', 'users_over_time.length': 30, 'emails_per_day.length': 30 } },
    { path: '/api/admin/analytics?from=2026-11-29&to=2026-11-27', as: 'admin', expectStatus: 200,
      expectJson: { 'range.from': '2026-11-29', 'range.to': '2026-11-27', 'users_over_time.length': 0, 'emails_per_day.length': 0 } },
  ],
}]
