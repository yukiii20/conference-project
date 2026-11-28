import { createRequire } from 'node:module'

const password = 'Str0ng!Pass1'
const path = '/api/conferences/{{conf}}'
const png = { base64: 'iVBORw0KGgoAAAANSUhEUgAAAAgAAAAECAIAAAA8r+mnAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFElEQVQImWMUSTnBgA0wYRUlSwIAe8ABSC7x21UAAAAASUVORK5CYII=', type: 'image/png' }
const dimensions = { contentType: 'image/png', width: 8, height: 4 }
const requireServer = createRequire(new URL('../../../../server/package.json', import.meta.url))
const jpeg = await requireServer('sharp')({ create: { width: 8, height: 4, channels: 3, background: 'cyan' } })
  .withMetadata({ orientation: 6 }).jpeg().toBuffer()
const convenor = { email: 'e2e-convenor@example.com', password, role: 'convenor', conference: 'notif-$RUN-open' }

export default [{
  name: 'scoped conference edits and public logo and banner lifecycle',
  steps: [
    { path: '/api/conferences/notif-$RUN-open', save: { conf: 'conference.id' }, expectStatus: 200 },
    { path: path + '/details', expectStatus: 401 },
    { method: 'PATCH', path, body: { name: 'Unauthorized' }, expectStatus: 401 },
    { method: 'POST', path: '/api/auth/login', as: 'outside', body: { ...convenor, conference: 'e2e-conf' }, expectStatus: 200 },
    { path: path + '/details', as: 'outside', expectStatus: 403 },
    { method: 'PATCH', path, as: 'outside', body: { name: 'Wrong conference' }, expectStatus: 403 },
    { method: 'POST', path: path + '/logo', as: 'outside', file: png, expectStatus: 403 },
    { method: 'POST', path: '/api/auth/login', as: 'manage', body: convenor, expectStatus: 200 },
    { path: path + '/details', as: 'manage', expectStatus: 200 },
    { method: 'PATCH', path, as: 'manage', body: { code: 'NOPE', start_date: '2030-01-01', end_date: '2029-01-01' }, expectStatus: 400, expectJson: { 'error.message': 'The conference code can only be changed while it is still a draft.' } },
    { method: 'PATCH', path, as: 'manage', body: { start_date: '2030-01-01', end_date: '2029-01-01' }, expectStatus: 400, expectJson: { 'error.message': 'End date must be on or after the start date.' } },
    { method: 'PATCH', path, as: 'manage', body: { name: 'x', contact_email: 'invalid', contact_phone: 'x', website_url: 'ftp://example.test', location_map_url: 'http://example.test' }, expectStatus: 400 },
    { method: 'PATCH', path, as: 'manage', body: { tagline: '  Synthetic tagline  ', contact_email: 'Editor@Example.TEST', country: 'np', primary_color: '#aabbcc' }, expectStatus: 200 },
    { method: 'PATCH', path, as: 'manage', body: { theme: 'Conference theme', welcome_text: 'Synthetic welcome' }, concurrentStatuses: [200, 200] },
    { method: 'PATCH', path, as: 'manage', body: { theme: 'Conference theme' }, expectStatus: 200 },
    { path: path + '/details', as: 'manage', expectJson: { 'conference.tagline': 'Synthetic tagline', 'conference.contact_email': 'editor@example.test', 'conference.theme': 'Conference theme', 'conference.primary_color': '#AABBCC' } },
    { path: '/api/conferences/notif-$RUN-open', expectJson: { 'conference.welcome_text': 'Synthetic welcome' } },
    { method: 'POST', path: path + '/logo', as: 'manage', expectStatus: 400 },
    { method: 'POST', path: path + '/logo', as: 'manage', file: { ...png, base64: Buffer.alloc(2 * 1024 * 1024 + 1, 65).toString('base64') }, expectStatus: 400, expectJson: { 'error.message': 'This file is too large.' } },
    { method: 'POST', path: path + '/banner', as: 'manage', file: { ...png, base64: Buffer.alloc(40, 65).toString('base64') }, expectStatus: 400, expectJson: { 'error.message': 'Use a PNG, JPEG, or WEBP image.' } },
    { method: 'POST', path: path + '/logo', as: 'manage', file: png, save: { oldLogo: 'path' }, expectStatus: 200 },
    { path: '/files/public/{{oldLogo}}', expectStatus: 200, imageSummary: true, expectImage: dimensions },
    { method: 'POST', path: path + '/logo', as: 'manage', file: { base64: jpeg.toString('base64'), type: 'image/jpeg', name: 'rotated.jpg' }, save: { logo: 'path' }, expectStatus: 200 },
    { path: '/files/public/{{logo}}', expectStatus: 200, imageSummary: true, checkExif: true, expectImage: { contentType: 'image/jpeg', width: 4, height: 8, hasExif: false } },
    { path: '/files/public/{{oldLogo}}', expectStatus: 404 },
    { method: 'POST', path: path + '/banner', as: 'manage', file: png, save: { banner: 'path' }, expectStatus: 200 },
    { path: '/files/public/{{banner}}', expectStatus: 200, imageSummary: true, expectImage: dimensions },
    { method: 'DELETE', path: path + '/logo', as: 'manage', expectStatus: 200 },
    { method: 'DELETE', path: path + '/banner', as: 'manage', expectStatus: 200 },
    { path: '/files/public/{{logo}}', expectStatus: 404 },
    { path: '/files/public/{{banner}}', expectStatus: 404 },
    { path: path + '/details', as: 'manage', expectJson: { 'conference.logo_path': null, 'conference.banner_path': null } },
  ],
}]
