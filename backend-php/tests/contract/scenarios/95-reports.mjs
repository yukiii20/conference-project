const password = 'Str0ng!Pass1'
const url = '/api/conferences/{{conferenceId}}/reports'
const kinds = ['submissions', 'reviews', 'members', 'committees', 'registrations', 'attendance']
export default [{
  name: 'all report CSV and XLSX contracts, report permission, and invalid kind',
  steps: [
    { path: '/api/conferences/e2e-conf', expectStatus: 200, save: { conferenceId: 'conference.id' } },
    { path: url + '/submissions/csv', as: 'anonymous', expectStatus: 401 },
    { path: url + '/members/xlsx', as: 'anonymous', expectStatus: 401 },
    { method: 'POST', path: '/api/auth/login', as: 'convenor', body: { email: 'e2e-convenor@example.com', password, role: 'convenor', conference: 'e2e-conf' }, expectStatus: 200 },
    { path: '/api/conferences/00000000-0000-0000-0000-000000000001/reports/submissions/csv', as: 'convenor', expectStatus: 403 },
    ...kinds.map((kind) => ({ path: url + `/${kind}/csv`, as: 'convenor', expectStatus: 200 })),
    ...kinds.map((kind) => ({ path: url + `/${kind}/xlsx`, as: 'convenor', expectStatus: 200, documentSummary: 'xlsx' })),
    { path: url + '/not-a-report/csv', as: 'convenor', expectStatus: 400 },
    { method: 'POST', path: '/api/auth/login', as: 'author', body: { email: 'e2e-author@example.com', password, role: 'author', conference: 'e2e-conf' }, expectStatus: 200 },
    { path: url + '/submissions/csv', as: 'author', expectStatus: 403 },
  ],
}]
