import { expect, test, type Page } from '@playwright/test'

// How the interface behaves when the network or the server lets people down. Failures are simulated in the browser
// (request interception and Chrome network throttling); the server is not changed. Mirrors server/tests/e2eSeed.ts.
const FIXTURE = {
  conferenceSlug: 'e2e-conf',
  convenorEmail: 'e2e-convenor@example.com',
  authorEmail: 'e2e-author@example.com',
  password: 'Str0ng!Pass1',
}

async function signIn(page: Page, email: string, role: string) {
  const res = await page.request.post('/api/auth/login', { data: { email, password: FIXTURE.password, role, conference: FIXTURE.conferenceSlug } })
  expect(res.ok()).toBeTruthy()
}

const isDashboardData = (url: URL) => /\/api\/conferences\/[^/]+\/dashboard$/.test(url.pathname)
const isSubmissionList = (url: URL) => /\/api\/conferences\/[^/]+\/submissions$/.test(url.pathname)

test('no connection: the page says so and offers to try again, which works', async ({ page }) => {
  await signIn(page, FIXTURE.convenorEmail, 'convenor')
  let fail = true
  await page.route((u) => isDashboardData(u), (r) => (fail ? r.abort('internetdisconnected') : r.continue()))
  await page.goto('/convenor/dashboard')
  await expect(page.getByText('Could not reach the server. Check your connection and try again.')).toBeVisible()
  fail = false
  await page.getByRole('button', { name: 'Retry' }).click()
  await expect(page.getByText('Could not reach the server')).toHaveCount(0)
})

test('a server restart (502 page from the load balancer) is explained, not shown as a generic error', async ({ page }) => {
  await signIn(page, FIXTURE.convenorEmail, 'convenor')
  await page.route((u) => isDashboardData(u), (r) => r.fulfill({ status: 502, contentType: 'text/html', body: '<html>502 Bad Gateway</html>' }))
  await page.goto('/convenor/dashboard')
  await expect(page.getByText('The server is busy or restarting. Please try again in a moment.')).toBeVisible()
})

test('a list that failed to load does not claim to be empty', async ({ page }) => {
  await signIn(page, FIXTURE.convenorEmail, 'convenor')
  await page.route((u) => isSubmissionList(u), (r) => r.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ error: { message: 'Something went wrong. Please try again.' } }) }))
  await page.goto('/convenor/papers/submissions')
  await expect(page.getByText('Something went wrong. Please try again.')).toBeVisible()
  await expect(page.getByRole('button', { name: 'Retry' })).toBeVisible()
  await expect(page.getByText('No submissions match.')).toHaveCount(0)
})

test('an ended session: one notice with a way to sign in, and the page stays as it was', async ({ page }) => {
  await signIn(page, FIXTURE.convenorEmail, 'convenor')
  await page.goto('/convenor/dashboard')
  await expect(page.getByRole('link', { name: 'Papers' }).first()).toBeVisible()
  await page.route((u) => u.pathname === '/api/auth/session', (r) =>
    r.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ user: null, roles: [], isAdmin: false, isSuperAdmin: false, conference: null }) }))
  await page.route((u) => u.pathname.startsWith('/api/') && !u.pathname.startsWith('/api/auth/'), (r) =>
    r.fulfill({ status: 401, contentType: 'application/json', body: JSON.stringify({ error: { message: 'You need to sign in to do that.' } }) }))
  await page.getByRole('link', { name: 'Papers' }).first().click()
  const notice = page.getByRole('alert').filter({ hasText: 'Your session has ended' })
  await expect(notice).toBeVisible()
  await expect(notice.getByRole('link', { name: /Sign in/ })).toHaveAttribute('href', `/c/${FIXTURE.conferenceSlug}/login`)
  // The workspace is still there (it is not replaced by a signed-out page).
  await expect(page.getByRole('link', { name: 'Dashboard' }).first()).toBeVisible()
  await notice.getByRole('button', { name: 'Dismiss' }).click()
  await expect(notice).toHaveCount(0)
})

test('a paper upload shows real progress, then confirms', async ({ page, browserName }) => {
  // The slow connection is simulated through the Chrome DevTools Protocol, which only Chromium has.
  test.skip(browserName !== 'chromium', 'network throttling needs a Chromium CDP session')
  await signIn(page, FIXTURE.authorEmail, 'author')
  const conference = (await (await page.request.get(`/api/conferences/${FIXTURE.conferenceSlug}`)).json()).conference.id
  const form = await (await page.request.get(`/api/conferences/${conference}/author-form`)).json()
  const title = `Upload progress check ${Date.now()}`
  expect((await page.request.post(`/api/conferences/${conference}/submissions`, { data: { track_id: form.tracks[0].id, title, abstract: 'Synthetic.' } })).ok()).toBeTruthy()
  await page.goto('/portal/author')
  await page.getByText(title).first().click()
  const cdp = await page.context().newCDPSession(page)
  await cdp.send('Network.emulateNetworkConditions', { offline: false, latency: 20, downloadThroughput: 5e6, uploadThroughput: 300_000 })
  const pdf = Buffer.concat([
    Buffer.from('%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 612 792]>>endobj\n'),
    Buffer.alloc(1536 * 1024, 37),
    Buffer.from('\ntrailer<</Root 1 0 R>>\n%%EOF\n'),
  ])
  await page.locator('input[type=file]').first().setInputFiles({ name: 'progress-check.pdf', mimeType: 'application/pdf', buffer: pdf })
  const bar = page.getByRole('progressbar', { name: 'Uploading progress-check.pdf' })
  await expect(bar).toBeVisible()
  await expect(page.getByText(/\d+% · /)).toBeVisible()
  await cdp.send('Network.emulateNetworkConditions', { offline: false, latency: 0, downloadThroughput: -1, uploadThroughput: -1 })
  await expect(page.getByText('Uploaded progress-check.pdf.')).toBeVisible({ timeout: 30_000 })
  await expect(bar).toHaveCount(0)
})

test('a slow request shows a small note that does not cover the page header', async ({ page }) => {
  await signIn(page, FIXTURE.convenorEmail, 'convenor')
  await page.route((u) => isDashboardData(u), async (r) => { await new Promise((ok) => setTimeout(ok, 7000)); await r.continue() })
  await page.goto('/convenor/dashboard')
  const note = page.getByRole('status').filter({ hasText: 'taking longer than usual' })
  await expect(note).toBeVisible({ timeout: 10_000 })
  const box = await note.boundingBox()
  expect(box!.y).toBeGreaterThan((page.viewportSize()?.height ?? 800) / 2)
  await expect(note).toHaveCount(0, { timeout: 10_000 })
})
