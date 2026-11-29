const password = 'Str0ng!Pass1'
export default [{
  name: 'private ticket read requires an authenticated owner in the session scope',
  steps: [
    { path: '/api/conferences/cert-$RUN', save: { conf: 'conference.id' }, expectStatus: 200 },
    { path: '/api/conferences/{{conf}}/my-ticket', expectStatus: 401 },
    { method: 'POST', path: '/api/auth/login', as: 'author', body: { email: 'e2e-author@example.com', password, role: 'author', conference: 'e2e-conf' }, expectStatus: 200 },
    { path: '/api/conferences/{{conf}}/my-ticket', as: 'author', expectStatus: 403 },
    { method: 'POST', path: '/api/auth/admin-login', as: 'admin', body: { email: 'e2e-admin@example.com', password }, expectStatus: 200 },
    { path: '/api/conferences/00000000-0000-4000-8000-000000000000/my-ticket', as: 'admin', expectStatus: 404 },
  ],
}]
