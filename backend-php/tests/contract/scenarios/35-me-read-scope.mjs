const stamp = process.env.PHP_ME_BROWSER_STAMP ?? ''
if (!/^[a-z0-9]{4,20}$/.test(stamp)) throw new Error('Set PHP_ME_BROWSER_STAMP to the seeded read fixture stamp.')

export default [{
  name: 'chair session and certificate conference visibility',
  steps: [
    { method: 'POST', path: '/api/auth/login', body: { email: `notify-owner-${stamp}@example.test`, password: 'Str0ng!Pass1', role: 'staff', conference: 'e2e-conf' }, expectStatus: 200 },
    { path: '/api/me/chair-sessions', expectStatus: 200, expectJson: { 'sessions.length': 1, 'sessions.0.title': 'Visible contract chair session' } },
    { path: '/api/me/certificates', expectStatus: 200, expectJson: { 'certificates.length': 1, 'certificates.0.status': 'revoked', 'certificates.0.certificate_type': 'staff' } },
  ],
}]
