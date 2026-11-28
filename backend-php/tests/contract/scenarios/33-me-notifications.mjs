export default [
  {
    name: 'notification ownership, conference scope, single read and idempotence',
    steps: [
      { method: 'POST', path: '/api/auth/admin-login', body: { email: 'e2e-admin@example.com', password: 'Str0ng!Pass1' }, as: 'admin', expectStatus: 200 },
      { method: 'POST', path: '/api/auth/login', body: { email: 'notify-owner-$RUN@example.test', password: 'Str0ng!Pass1', role: 'staff', conference: 'e2e-conf' }, as: 'owner', expectStatus: 200 },
      { path: '/api/auth/me', as: 'owner', expectStatus: 200 },
      { path: '/api/me/notifications', as: 'owner', save: { ownerNotification: 'notifications.0.id' }, expectJson: { 'notifications.length': 2 } },
      { method: 'POST', path: '/api/me/notifications/{{ownerNotification}}/read', as: 'admin', expectStatus: 404 },
      { method: 'POST', path: '/api/me/notifications/{{ownerNotification}}/read', as: 'owner', expectStatus: 200 },
      { method: 'POST', path: '/api/me/notifications/{{ownerNotification}}/read', as: 'owner', expectStatus: 200 },
      { path: '/api/me/notifications?unread=true', as: 'owner', expectJson: { 'notifications.length': 1 } },
      { method: 'POST', path: '/api/me/notifications/read-all', as: 'owner', expectStatus: 200 },
      { path: '/api/me/notifications?unread=true', as: 'owner', expectJson: { 'notifications.length': 0 } },
    ],
  },
]
