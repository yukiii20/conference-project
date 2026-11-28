export default [
  {
    name: 'profile photo validation, upload and removal',
    steps: [
      { method: 'POST', path: '/api/auth/login', body: { email: 'notify-owner-$RUN@example.test', password: 'Str0ng!Pass1', role: 'staff', conference: 'e2e-conf' }, as: 'admin', expectStatus: 200 },
      { method: 'POST', path: '/api/me/photo', as: 'admin', expectStatus: 400 },
      { method: 'POST', path: '/api/me/photo', as: 'admin', expectStatus: 400, file: { field: 'unexpected', base64: 'bm90IGFuIGltYWdl' } },
      { method: 'POST', path: '/api/me/photo', as: 'admin', expectStatus: 400, file: { base64: Buffer.alloc(40, 65).toString('base64'), type: 'image/png' }, expectJson: { 'error.message': 'Use a PNG, JPEG, or WEBP image.' } },
      { method: 'POST', path: '/api/me/photo', as: 'admin', expectStatus: 400, file: { base64: Buffer.alloc(5 * 1024 * 1024, 65).toString('base64'), type: 'image/png' }, expectJson: { 'error.message': 'Use a PNG, JPEG, or WEBP image.' } },
      { method: 'POST', path: '/api/me/photo', as: 'admin', expectStatus: 400, file: { base64: Buffer.alloc(5 * 1024 * 1024 + 1, 65).toString('base64'), type: 'image/png' }, expectJson: { 'error.message': 'This file is too large.' } },
      { method: 'POST', path: '/api/me/photo', as: 'admin', expectStatus: 200, file: { base64: 'iVBORw0KGgoAAAANSUhEUgAAAAgAAAAECAIAAAA8r+mnAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFElEQVQImWMUSTnBgA0wYRUlSwIAe8ABSC7x21UAAAAASUVORK5CYII=', type: 'image/png', name: 'avatar.png' }, save: { photo: 'path' } },
      { method: 'GET', path: '/files/public/{{photo}}', expectStatus: 200, imageSummary: true, expectImage: { contentType: 'image/png', width: 512, height: 512 } },
      { path: '/api/me/profile', as: 'admin' },
      { method: 'DELETE', path: '/api/me/photo', as: 'admin', expectStatus: 200 },
      { path: '/files/public/{{photo}}', expectStatus: 404, imageSummary: true },
      { path: '/api/me/profile', as: 'admin', expectJson: { 'user.photo_path': null } },
    ],
  },
]
