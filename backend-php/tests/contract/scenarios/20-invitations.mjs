const PASS = 'Str0ng!Pass1'

export default [
  {
    name: 'public invitation preview, acceptance, expiry, decline and existing-account proof',
    steps: [
      { path: '/api/invitations/public-invite-$RUN' },
      { path: '/api/invitations/not-a-real-invitation-token' , expectStatus: 404 },
      { path: '/api/invitations/expired-public-invite-$RUN', expectStatus: 410 },
      { path: '/api/invitations/cancelled-public-invite-$RUN', expectStatus: 410 },
      { method: 'POST', path: '/api/invitations/public-invite-$RUN/accept', body: {}, expectStatus: 400 },
      { method: 'POST', path: '/api/invitations/public-invite-$RUN/accept', body: { password: 'weak' }, expectStatus: 400 },
      { method: 'POST', path: '/api/invitations/public-invite-$RUN/accept', body: { password: PASS } },
      { path: '/api/invitations/public-invite-$RUN', expectStatus: 410 },
      { method: 'POST', path: '/api/invitations/decline-public-invite-$RUN/decline' },
      { method: 'POST', path: '/api/invitations/decline-public-invite-$RUN/decline', expectStatus: 410 },
      { method: 'POST', path: '/api/invitations/existing-public-invite-$RUN/accept', body: { password: 'wrong-password' }, expectStatus: 401 },
      { method: 'POST', path: '/api/invitations/existing-public-invite-$RUN/accept', body: { password: PASS } },
      { method: 'POST', path: '/api/invitations/not-a-real-invitation-token/decline', expectStatus: 404 },
    ],
  },
]
