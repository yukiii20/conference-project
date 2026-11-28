const password = 'Str0ng!Pass1'
const convenor = { email: 'e2e-convenor@example.com', password, role: 'convenor', conference: 'notif-$RUN-open' }
const committees = '/api/conferences/{{conf}}/committees'
const committee = committees + '/{{first}}'
const members = committee + '/members'
const absent = '00000000-0000-4000-8000-000000000000'

export default [{
  name: 'committee and seat lifecycle, scope, validation and public visibility',
  steps: [
    { path: '/api/conferences/notif-$RUN-open', save: { conf: 'conference.id' }, expectStatus: 200 },
    { path: committees, expectStatus: 401 },
    { method: 'POST', path: '/api/auth/login', as: 'outside', body: { ...convenor, conference: 'e2e-conf' }, expectStatus: 200 },
    { path: committees, as: 'outside', expectStatus: 403 },
    { method: 'POST', path: '/api/auth/login', as: 'convenor', body: convenor, expectStatus: 200 },
    { path: committees + '/user-lookup?email=No-Such@example.test', as: 'convenor', expectStatus: 200, expectJson: { user: null } },
    { path: committees + '/user-lookup?email=%20E2E-STAFF%40EXAMPLE.COM%20', as: 'convenor', expectStatus: 200, save: { memberUser: 'user.id' }, expectJson: { 'user.email': 'e2e-staff@example.com' } },
    { method: 'POST', path: committees, as: 'convenor', body: { name: 'x' }, expectStatus: 400 },
    { method: 'POST', path: committees, as: 'convenor', body: { name: '  Public Committee  ', description: 'Initial description' }, expectStatus: 201, save: { first: 'id' } },
    { method: 'POST', path: committees, as: 'convenor', body: { name: 'Private Committee', is_public: false }, expectStatus: 201, save: { second: 'id' } },
    { method: 'POST', path: committees, as: 'convenor', body: { name: 'Public Committee' }, expectStatus: 400 },
    { method: 'PATCH', path: committee, as: 'convenor', body: { name: 'Private Committee' }, expectStatus: 400 },
    { method: 'PATCH', path: committee, as: 'convenor', body: { description: null }, expectStatus: 200 },
    { method: 'PATCH', path: committee, as: 'convenor', body: { description: 'Updated public text' }, concurrentStatuses: [200, 200] },
    { method: 'POST', path: committees + '/reorder', as: 'convenor', body: { committee_ids: [absent] }, expectStatus: 404 },
    { method: 'POST', path: committees + '/reorder', as: 'convenor', body: { committee_ids: ['{{second}}', '{{first}}'] }, expectStatus: 200 },
    { method: 'POST', path: members, as: 'convenor', body: {}, expectStatus: 400 },
    { method: 'POST', path: members, as: 'convenor', body: { user_id: absent }, expectStatus: 400 },
    { method: 'POST', path: members, as: 'convenor', body: { user_id: '{{memberUser}}', member_role: 'chair' }, expectStatus: 201, save: { linked: 'id' } },
    { method: 'POST', path: members, as: 'convenor', body: { user_id: '{{memberUser}}' }, expectStatus: 400 },
    { method: 'POST', path: members, as: 'convenor', body: { display_name: ' Guest Speaker ', country: 'np' }, expectStatus: 201, save: { manual: 'id' } },
    { method: 'PATCH', path: members + '/{{manual}}', as: 'convenor', body: { affiliation: 'Institute', member_role: 'secretary' }, expectStatus: 200 },
    { method: 'POST', path: members + '/reorder', as: 'convenor', body: { member_ids: ['{{manual}}', absent] }, expectStatus: 404 },
    { method: 'POST', path: members + '/reorder', as: 'convenor', body: { member_ids: ['{{manual}}', '{{linked}}'] }, expectStatus: 200 },
    { path: committees, as: 'convenor', expectStatus: 200, expectJson: { 'committees.0.name': 'Private Committee', 'committees.1.members.0.display_name': 'Guest Speaker' } },
    { path: '/api/conferences/notif-$RUN-open', expectStatus: 200, expectJson: { 'committees.length': 1, 'committees.0.members.0.member_name': 'Guest Speaker', 'committees.0.members.1.member_name': 'E2E Staff' } },
    { method: 'DELETE', path: members + '/{{linked}}', as: 'outside', expectStatus: 403 },
    { method: 'DELETE', path: members + '/{{linked}}', as: 'convenor', concurrentStatuses: [200, 404] },
    { method: 'DELETE', path: committees + '/{{second}}', as: 'convenor', expectStatus: 200 },
    { path: committees, as: 'convenor', expectStatus: 200, expectJson: { 'committees.length': 1, 'committees.0.members.length': 1 } },
  ],
}]
