const slug = 'notif-$RUN-open'
const conference = '/api/conferences/{{conference}}'
const materials = conference + '/materials'
const material = materials + '/{{material}}'
const audienceFile = conference + '/audience/materials/material/{{material}}/download'
const feedback = conference + '/audience-feedback'
const item = feedback + '/conference/{{feedback}}'
const password = 'Str0ng!Pass1'
const file = {
  base64: Buffer.from('%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n').toString('base64'),
  field: 'file', type: 'application/pdf', name: 'synthetic-map.pdf',
}

export default [{ name: 'private materials and organiser review of marker-owned anonymous feedback', steps: [
  { path: '/api/conferences/' + slug, expectStatus: 200, save: { conference: 'conference.id' } },
  { method: 'POST', path: '/api/auth/login', as: 'convenor',
    body: { email: 'e2e-convenor@example.com', password, role: 'convenor', conference: slug }, expectStatus: 200 },
  { method: 'POST', path: '/api/auth/login', as: 'attendee',
    body: { email: 'contract-attendee-confirmed-$RUN@example.com', password, role: 'attendee', conference: slug }, expectStatus: 200 },
  { path: materials, as: 'attendee', expectStatus: 403 },
  { method: 'POST', path: materials, as: 'convenor', fields: { title: 'Synthetic venue map', description: 'Marker $RUN' }, file,
    expectStatus: 201, save: { material: 'id' } },
  { path: materials, as: 'convenor', expectStatus: 200, expectJson: { 'materials.0.title': 'Synthetic venue map', 'materials.0.is_visible': true } },
  { path: material + '/download', as: 'anonymous', expectStatus: 401 },
  { path: material + '/download', as: 'attendee', expectStatus: 403 },
  { path: material + '/download', as: 'convenor', expectStatus: 200 },
  { path: audienceFile, as: 'attendee', expectStatus: 200 },
  { method: 'PATCH', path: material, as: 'convenor', body: { display_order: -1 }, expectStatus: 400 },
  { method: 'PATCH', path: material, as: 'convenor', body: { title: 'Updated map', is_visible: false, display_order: 7 }, expectStatus: 200 },
  { path: materials, as: 'convenor', expectStatus: 200,
    expectJson: { 'materials.0.title': 'Updated map', 'materials.0.is_visible': false, 'materials.0.display_order': 7, 'materials.0.description': null } },
  { path: audienceFile, as: 'attendee', expectStatus: 404 },
  { path: material + '/download', as: 'convenor', expectStatus: 200 },
  { method: 'DELETE', path: material, as: 'convenor', expectStatus: 200 },
  { path: material + '/download', as: 'convenor', expectStatus: 404 },
  { method: 'PUT', path: conference + '/audience/feedback', as: 'attendee',
    body: { rating: 4, liked: 'Synthetic feedback', is_anonymous: true }, expectStatus: 201 },
  { path: feedback, as: 'convenor', expectStatus: 200, save: { feedback: 'items.0.id' } },
  { method: 'PATCH', path: item, as: 'attendee', body: { status: 'hidden' }, expectStatus: 403 },
  { method: 'PATCH', path: item, as: 'convenor', body: { status: 'deleted' }, expectStatus: 400 },
  { method: 'PATCH', path: item, as: 'convenor', body: { status: 'hidden' }, expectStatus: 200 },
  { method: 'PATCH', path: item, as: 'convenor', body: { status: 'hidden' }, expectStatus: 200 },
  { path: feedback + '?status=hidden', as: 'convenor', expectStatus: 200, expectJson: { 'items.0.status': 'hidden' } },
  { method: 'DELETE', path: item, as: 'convenor', expectStatus: 200 },
  { method: 'DELETE', path: item, as: 'convenor', expectStatus: 404 },
  { path: feedback + '?status=hidden', as: 'convenor', expectStatus: 200, expectJson: { 'items.length': 0 } },
] }]
