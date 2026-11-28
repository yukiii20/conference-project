const password = 'Str0ng!Pass1'
const convenor = { email: 'e2e-convenor@example.com', password, role: 'convenor', conference: 'notif-$RUN-open' }
const list = '/api/conferences/{{conf}}/supporters'
const first = list + '/{{first}}'
const second = list + '/{{second}}'
const png = { base64: 'iVBORw0KGgoAAAANSUhEUgAAAAgAAAAECAIAAAA8r+mnAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFElEQVQImWMUSTnBgA0wYRUlSwIAe8ABSC7x21UAAAAASUVORK5CYII=', type: 'image/png' }

export default [{
  name: 'supporter tier scope, validation, active state and logo lifecycle',
  steps: [
    { path: '/api/conferences/notif-$RUN-open', save: { conf: 'conference.id' }, expectStatus: 200 },
    { path: list, expectStatus: 401 },
    { method: 'POST', path: '/api/auth/login', as: 'outside', body: { ...convenor, conference: 'e2e-conf' }, expectStatus: 200 },
    { path: list, as: 'outside', expectStatus: 403 },
    { method: 'POST', path: '/api/auth/login', as: 'convenor', body: convenor, expectStatus: 200 },
    { method: 'POST', path: list, as: 'convenor', body: { name: 'Invalid link', tier: 'organizer', website_url: 'ftp://example.test' }, expectStatus: 400 },
    { method: 'POST', path: list, as: 'convenor', body: { name: ' First Organizer ', tier: 'organizer', website_url: ' https://example.test ' }, expectStatus: 201, save: { first: 'id' } },
    { method: 'POST', path: list, as: 'convenor', body: { name: 'Second Organizer', tier: 'organizer' }, expectStatus: 201, save: { second: 'id' } },
    { method: 'POST', path: list, as: 'convenor', body: { name: 'Example Sponsor', tier: 'sponsor' }, expectStatus: 201, save: { sponsor: 'id' } },
    { method: 'PATCH', path: first, as: 'convenor', body: { website_url: '' }, concurrentStatuses: [200, 200] },
    { method: 'POST', path: list + '/reorder', as: 'convenor', body: { supporter_ids: ['{{sponsor}}'], tier: 'organizer' }, expectStatus: 404 },
    { method: 'POST', path: list + '/reorder', as: 'convenor', body: { supporter_ids: ['{{second}}', '{{first}}'], tier: 'organizer' }, expectStatus: 200 },
    { method: 'PATCH', path: second + '/active', as: 'convenor', body: { is_active: 'false' }, expectStatus: 400 },
    { method: 'PATCH', path: second + '/active', as: 'convenor', body: { is_active: false }, expectStatus: 200 },
    { path: list, as: 'convenor', expectStatus: 200, expectJson: { 'supporters.0.is_active': 0, 'supporters.1.website_url': null } },
    { path: '/api/conferences/notif-$RUN-open', expectStatus: 200, expectJson: { 'supporters.length': 2 } },
    { method: 'POST', path: first + '/logo', as: 'outside', file: png, expectStatus: 403 },
    { method: 'POST', path: first + '/logo', as: 'convenor', expectStatus: 400 },
    { method: 'POST', path: first + '/logo', as: 'convenor', file: png, expectStatus: 200, save: { logo: 'path' } },
    { path: '/files/public/{{logo}}', expectStatus: 200, imageSummary: true, expectImage: { contentType: 'image/png', width: 8, height: 4 } },
    { method: 'DELETE', path: first + '/logo', as: 'convenor', expectStatus: 200 },
    { path: '/files/public/{{logo}}', expectStatus: 404 },
    { method: 'POST', path: first + '/logo', as: 'convenor', file: png, expectStatus: 200, save: { logo: 'path' } },
    { method: 'DELETE', path: first, as: 'convenor', concurrentStatuses: [200, 404] },
    { path: '/files/public/{{logo}}', expectStatus: 404 },
    { path: '/api/conferences/notif-$RUN-open', expectStatus: 200, expectJson: { 'supporters.length': 1, 'supporters.0.name': 'Example Sponsor' } },
  ],
}]
