const password = 'Str0ng!Pass1'
const convenor = { email: 'e2e-convenor@example.com', password, role: 'convenor', conference: 'notif-$RUN-open' }
const members = '/api/conferences/{{conf}}/members'
const invitations = members + '/invitations'
const invite = members + '/invite'
const target = { email: 'invite-$RUN@example.test', full_name: 'Synthetic Invited Reviewer', phone: '9877777777', role_code: 'reviewer' }
const existing = { email: 'existing-$RUN@example.test', full_name: 'Synthetic Existing Author', phone: '9877777777' }

export default [{
  name: 'membership invitations, synchronous console delivery, resend and cancellation',
  steps: [
    { path: '/api/conferences/notif-$RUN-open', expectStatus: 200, save: { conf: 'conference.id' } },
    { path: invitations, expectStatus: 401 },
    { method: 'POST', path: '/api/auth/login', as: 'outside', body: { ...convenor, conference: 'e2e-conf' }, expectStatus: 200 },
    { path: invitations, as: 'outside', expectStatus: 403 },
    { method: 'POST', path: invite, as: 'outside', body: target, expectStatus: 403 },
    { method: 'POST', path: '/api/auth/login', as: 'convenor', body: convenor, expectStatus: 200 },
    { method: 'POST', path: invite, as: 'convenor', body: { ...target, phone: 'bad', role_code: 'attendee' }, expectStatus: 400 },
    { method: 'POST', path: invite, as: 'convenor', body: target, expectStatus: 201, save: { invitation: 'invitation_id' }, expectJson: { new_account: true, 'email.status': 'sent', 'email.warning': null } },
    { path: invitations, as: 'convenor', expectStatus: 200, expectJson: { 'invitations.length': 1, 'invitations.0.status': 'pending', 'invitations.0.email_status': 'sent', 'invitations.0.expired': false } },
    { method: 'POST', path: invite, as: 'convenor', body: target, expectStatus: 409, expectJson: { 'error.code': 'invitation_pending' } },
    { method: 'POST', path: invitations + '/{{invitation}}/resend', as: 'outside', expectStatus: 403 },
    { method: 'POST', path: invitations + '/{{invitation}}/resend', as: 'convenor', expectStatus: 200, expectJson: { 'email.status': 'sent' } },
    { method: 'DELETE', path: invitations + '/{{invitation}}', as: 'outside', expectStatus: 403 },
    { method: 'DELETE', path: invitations + '/{{invitation}}', as: 'convenor', concurrentStatuses: [200, 409] },
    { method: 'POST', path: invitations + '/{{invitation}}/resend', as: 'convenor', expectStatus: 409 },
    { method: 'POST', path: invitations + '/00000000-0000-4000-8000-000000000000/resend', as: 'convenor', expectStatus: 404 },
    { method: 'POST', path: '/api/auth/register', body: { ...existing, password, requested_role: 'author', conference_id: '{{conf}}' }, expectStatus: 201 },
    { method: 'POST', path: invite, as: 'convenor', body: { ...existing, role_code: 'reviewer' }, expectStatus: 201, expectJson: { new_account: false, 'email.status': 'sent' } },
    { path: invitations, as: 'convenor', expectStatus: 200, expectJson: { 'invitations.length': 2, 'invitations.0.status': 'pending', 'invitations.1.status': 'cancelled' } },
    { path: members + '?role=reviewer', as: 'convenor', expectStatus: 200, expectJson: { 'members.length': 0 } },
  ],
}]
