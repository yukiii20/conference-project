const password = 'Str0ng!Pass1'
const convenor = { email: 'e2e-convenor@example.com', password, role: 'convenor', conference: 'notif-$RUN-open' }
const speakers = '/api/conferences/{{conf}}/speakers'
const speaker = speakers + '/{{public}}'
const png = { base64: 'iVBORw0KGgoAAAANSUhEUgAAAAgAAAAECAIAAAA8r+mnAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFElEQVQImWMUSTnBgA0wYRUlSwIAe8ABSC7x21UAAAAASUVORK5CYII=', type: 'image/png' }

export default [{
  name: 'speaker management, public visibility and file lifecycle',
  steps: [
    { path: '/api/conferences/notif-$RUN-open', save: { conf: 'conference.id' }, expectStatus: 200 },
    { path: speakers, expectStatus: 401 },
    { method: 'POST', path: '/api/auth/login', as: 'outside', body: { ...convenor, conference: 'e2e-conf' }, expectStatus: 200 },
    { path: speakers, as: 'outside', expectStatus: 403 },
    { method: 'POST', path: '/api/auth/login', as: 'convenor', body: convenor, expectStatus: 200 },
    { method: 'POST', path: speakers, as: 'convenor', body: { full_name: 'x', speaker_type: 'invalid' }, expectStatus: 400 },
    { method: 'POST', path: speakers, as: 'convenor', body: { full_name: ' Public Speaker ', designation: 'Speaker designation' }, expectStatus: 201, save: { public: 'id' } },
    { method: 'POST', path: speakers, as: 'convenor', body: { full_name: 'Private Speaker', is_public: false, speaker_type: 'panelist' }, expectStatus: 201, save: { private: 'id' } },
    { method: 'PATCH', path: speaker, as: 'convenor', body: { designation: null }, expectStatus: 200 },
    { method: 'PATCH', path: speaker, as: 'convenor', body: { research_topics: 'Topic' }, concurrentStatuses: [200, 200] },
    { method: 'POST', path: speakers + '/reorder', as: 'convenor', body: { speaker_ids: ['00000000-0000-4000-8000-000000000000'] }, expectStatus: 404 },
    { method: 'POST', path: speakers + '/reorder', as: 'convenor', body: { speaker_ids: ['{{private}}', '{{public}}'] }, expectStatus: 200 },
    { path: speakers, as: 'convenor', expectStatus: 200, expectJson: { 'speakers.0.full_name': 'Private Speaker', 'speakers.1.research_topics': 'Topic', 'speakers.1.designation': null } },
    { path: '/api/conferences/notif-$RUN-open', expectStatus: 200, expectJson: { 'speakers.length': 1, 'speakers.0.full_name': 'Public Speaker' } },
    { method: 'POST', path: speaker + '/photo', as: 'outside', file: png, expectStatus: 403 },
    { method: 'POST', path: speaker + '/photo', as: 'convenor', expectStatus: 400 },
    { method: 'POST', path: speaker + '/photo', as: 'convenor', file: { ...png, base64: Buffer.alloc(40, 65).toString('base64') }, expectStatus: 400 },
    { method: 'POST', path: speaker + '/photo', as: 'convenor', file: png, expectStatus: 200, save: { photo: 'path' } },
    { path: '/files/public/{{photo}}', imageSummary: true, expectImage: { contentType: 'image/png', width: 400, height: 400 }, expectStatus: 200 },
    { method: 'DELETE', path: speaker + '/photo', as: 'convenor', expectStatus: 200 },
    { path: '/files/public/{{photo}}', expectStatus: 404 },
    { method: 'POST', path: speaker + '/photo', as: 'convenor', file: png, expectStatus: 200, save: { photo: 'path' } },
    { method: 'DELETE', path: speaker, as: 'convenor', concurrentStatuses: [200, 404] },
    { path: '/files/public/{{photo}}', expectStatus: 404 },
    { path: '/api/conferences/notif-$RUN-open', expectStatus: 200, expectJson: { 'speakers.length': 0 } },
  ],
}]
