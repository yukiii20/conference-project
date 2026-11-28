const token = 'migration-contract-synthetic-secret-2026'
const id = (kind) => `brevo-contract-$RUN-${kind}`
export default [{
  name: 'Brevo webhook secret, event parsing, idempotency and terminal bounces',
  steps: [
    { method: 'POST', path: '/api/webhooks/brevo', body: { event: 'delivered', 'message-id': '<brevo-contract-{{RUN}}-delivered>' }, expectStatus: 401 },
    { method: 'POST', path: '/api/webhooks/brevo', headers: { authorization: 'Bearer wrong-synthetic-secret' }, body: {}, expectStatus: 401 },
    { method: 'POST', path: '/api/webhooks/brevo', headers: { authorization: `Bearer ${token}` }, body: [{ event: 'delivered', 'message-id': `<${id('delivered')}>` }], expectStatus: 200, expectJson: { received: 1, updated: 1 } },
    { method: 'POST', path: '/api/webhooks/brevo', headers: { authorization: `bEaReR ${token}` }, body: { event: 'delivered', 'message-id': id('delivered') }, expectStatus: 200, expectJson: { received: 1, updated: 0 } },
    { method: 'POST', path: `/api/webhooks/brevo?token=${token}`, body: [{ event: 'hard_bounce', 'message-id': id('bounced'), reason: '   ' }, null, 'ignored'], expectStatus: 200, expectJson: { received: 1, updated: 1 } },
    { method: 'POST', path: '/api/webhooks/brevo', headers: { authorization: `Bearer ${token}` }, body: { event: 'delivered', 'message-id': id('bounced') }, expectStatus: 200, expectJson: { received: 1, updated: 0 } },
    { method: 'POST', path: '/api/webhooks/brevo', headers: { authorization: `Bearer ${token}` }, body: [{ event: 'delivered', 'message-id': 'unknown-id' }, { event: 'opened', 'message-id': id('delivered') }, { event: 'soft_bounce', 'message-id': id('delivered') }], expectStatus: 200, expectJson: { received: 3, updated: 0 } },
  ],
}]
