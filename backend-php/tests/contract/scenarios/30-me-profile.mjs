export default [
  {
    name: 'authenticated profile read and validation/update contract',
    steps: [
      { method: 'POST', path: '/api/auth/login', body: { email: 'notify-owner-$RUN@example.test', password: 'Str0ng!Pass1', role: 'staff', conference: 'e2e-conf' }, as: 'admin', expectStatus: 200 },
      { path: '/api/me/profile', as: 'admin' },
      { method: 'PATCH', path: '/api/me/profile', body: { bio: 'x'.repeat(1001) }, as: 'admin' },
      { method: 'PATCH', path: '/api/me/profile', body: { institution: 'Contract Institute', country: 'np', orcid: '' }, as: 'admin' },
      { path: '/api/me/profile', as: 'admin' },
      { method: 'DELETE', path: '/api/me/photo', as: 'admin' },
      { path: '/api/me/notifications', as: 'admin' },
      { path: '/api/me/notifications?unread=1', as: 'admin' },
      { path: '/api/me/chair-sessions', as: 'admin' },
      { path: '/api/me/certificates', as: 'admin' },
    ],
  },
]
