const settings = { platform_name: 'Test <b>Platform</b>', support_email: '', footer_text: 'Footer <script>bad()</script> text', hero_headline: '', hero_subheadline: 'Headline', faq_items: [{ q: 'Question', a: 'Answer' }] }

export default [
  {
    name: 'public and administrator platform settings contracts',
    steps: [
      { path: '/api/platform-settings' },
      { method: 'POST', path: '/api/auth/admin-login', body: { email: 'e2e-admin@example.com', password: 'Str0ng!Pass1' }, as: 'admin' },
      { path: '/api/admin/platform-settings', as: 'admin' },
      { method: 'PATCH', path: '/api/admin/platform-settings', as: 'admin', body: settings, expectStatus: 200 },
      { method: 'PATCH', path: '/api/admin/platform-settings', as: 'admin', body: settings, headers: { 'user-agent': 'platform-contract-$RUN' }, expectStatus: 200 },
      { path: '/api/platform-settings' },
      { method: 'PATCH', path: '/api/admin/platform-settings', as: 'admin', body: { platform_name: '', support_email: 'bad', footer_text: null, hero_headline: null, hero_subheadline: null, faq_items: [] } },
      { method: 'POST', path: '/api/auth/login', body: { email: 'notify-owner-$RUN@example.test', password: 'Str0ng!Pass1', role: 'staff', conference: 'e2e-conf' }, as: 'staff', expectStatus: 200 },
      { path: '/api/admin/platform-settings', as: 'staff', expectStatus: 403 },
      { method: 'PATCH', path: '/api/admin/platform-settings', as: 'staff', body: settings, expectStatus: 403 },
    ],
  },
]
