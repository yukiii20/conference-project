const stamp = process.env.STAMP
const nodeBase = process.env.NODE_BASE ?? 'http://127.0.0.1:4100'
const phpBase = process.env.PHP_BASE ?? 'http://127.0.0.1:4200'
if (!stamp || !/^[a-z0-9]{4,40}$/.test(stamp)) throw new Error('Set STAMP to the lowercase alphanumeric seed stamp.')

async function race(base, run) {
  const token = `concurrent-invite-${run}`
  const send = () => fetch(`${base}/api/invitations/${token}/accept`, {
    method: 'POST',
    headers: { 'content-type': 'application/json' },
    body: JSON.stringify({ password: 'Str0ng!Pass1' }),
  }).then(async (response) => ({ status: response.status, body: await response.json() }))
  const results = await Promise.all([send(), send()])
  const statuses = results.map((result) => result.status).sort((a, b) => a - b)
  const rejected = results.find((result) => result.status === 410)
  if (statuses[0] !== 200 || statuses[1] !== 410 || rejected?.body?.error?.code !== 'invitation_used') {
    throw new Error(`${base} concurrent acceptance did not produce one success and one single-use rejection.`)
  }
  return {
    statuses,
    rejection: rejected.body.error,
    success: results.find((result) => result.status === 200)?.body,
  }
}

const [node, php] = await Promise.all([
  race(nodeBase, `zn${stamp}0`),
  race(phpBase, `zp${stamp}0`),
])
const stripIdentity = (value, run) => JSON.stringify(value, (key, item) => (
  key === 'id' || key.endsWith('_id') ? '<id>' : item
)).replaceAll(run, '<RUN>')
if (node.statuses.join(',') !== php.statuses.join(',')
  || node.rejection.message !== php.rejection.message
  || stripIdentity(node.success, `zn${stamp}0`) !== stripIdentity(php.success, `zp${stamp}0`)) {
  console.log(JSON.stringify({ node, php }, (key, value) => (
    key === 'id' || key.endsWith('_id') ? '<id>' : value
  ), 2))
  throw new Error('Node/PHP concurrent invitation outcomes differ.')
}
console.log('Concurrent acceptance passed: each backend produced one 200 and one identical 410 single-use response.')
