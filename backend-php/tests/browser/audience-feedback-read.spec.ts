import { expect, test } from '@playwright/test'

test('audience feedback summary loads for a conference convenor', async ({ page }) => {
  const responsePromise = page.waitForResponse((response) => response.url().includes('/api/conferences/') && response.url().includes('/audience-feedback') && response.request().method() === 'GET')
  const consoleErrors: string[] = []
  page.on('console', (message) => { if (message.type() === 'error') consoleErrors.push(message.text()) })
  await page.goto('/c/e2e-conf/login')
  await page.locator('#si-email').fill('e2e-convenor@example.com')
  await page.locator('#si-password').fill('Str0ng!Pass1')
  await page.locator('#si-role').selectOption('convenor')
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page).toHaveURL(/\/convenor/)
  await page.goto('/convenor/event/feedback')
  const response = await responsePromise
  expect(response.status()).toBe(200)
  expect(response.headers()['cache-control']).toContain('no-store')
  await expect(page.getByText('How the Audience rated the conference')).toBeVisible()
  const downloadPromise = page.waitForEvent('download')
  await page.getByRole('link', { name: 'Export CSV' }).click()
  const download = await downloadPromise
  expect(download.suggestedFilename()).toBe('audience-feedback.csv')
  expect(consoleErrors).toEqual([])
})

test('audience settings load for a conference convenor', async ({ page }) => {
  await page.goto('/c/e2e-conf/login')
  await page.locator('#si-email').fill('e2e-convenor@example.com')
  await page.locator('#si-password').fill('Str0ng!Pass1')
  await page.locator('#si-role').selectOption('convenor')
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page).toHaveURL(/\/convenor/)
  const responsePromise = page.waitForResponse((response) => response.url().includes('/api/conferences/') && response.url().includes('/audience-settings') && response.request().method() === 'GET')
  await page.goto('/convenor/event/audience')
  const response = await responsePromise
  expect(response.status()).toBe(200)
  await expect(page.getByRole('heading', { name: 'Audience', exact: true })).toBeVisible()
  await expect(page.getByText('Q&A stays open after a session (minutes)')).toBeVisible()
})


test('audience speaker directory is available through the authenticated API', async ({ page }) => {
  await page.goto('/super-admin/login')
  await page.locator('#sa-email').fill('e2e-admin@example.com')
  await page.locator('#sa-password').fill('Str0ng!Pass1')
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page).toHaveURL(/\/super-admin$/)
  const conference = await (await page.request.get('/api/conferences/e2e-conf')).json()
  const response = await page.request.get(`/api/conferences/${conference.conference.id}/audience/speakers`)
  expect(response.status()).toBe(200)
  expect(Array.isArray((await response.json()).speakers)).toBe(true)
})

test('audience programme is available through the authenticated API', async ({ page }) => {
  await page.goto('/super-admin/login')
  await page.locator('#sa-email').fill('e2e-admin@example.com')
  await page.locator('#sa-password').fill('Str0ng!Pass1')
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page).toHaveURL(/\/super-admin$/)
  const conference = await (await page.request.get('/api/conferences/e2e-conf')).json()
  const response = await page.request.get(`/api/conferences/${conference.conference.id}/audience/programme`)
  expect(response.status()).toBe(200)
  const programme = await response.json()
  expect(typeof programme.registered).toBe('boolean')
  expect(Array.isArray(programme.sessions)).toBe(true)
  expect(Array.isArray(programme.tracks)).toBe(true)
  expect(Array.isArray(programme.rooms)).toBe(true)
})

test('accepted abstracts audience response does not expose private submission fields', async ({ page }) => {
  await page.goto('/super-admin/login')
  await page.locator('#sa-email').fill('e2e-admin@example.com')
  await page.locator('#sa-password').fill('Str0ng!Pass1')
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page).toHaveURL(/\/super-admin$/)
  const conference = await (await page.request.get('/api/conferences/e2e-conf')).json()
  const response = await page.request.get(`/api/conferences/${conference.conference.id}/audience/abstracts`)
  expect(response.status()).toBe(200)
  const payload = await response.json()
  expect(Array.isArray(payload.abstracts)).toBe(true)
  for (const item of payload.abstracts) {
    expect(Object.keys(item).sort()).toEqual(['abstract', 'authors', 'id', 'keywords', 'presentation_preference', 'submission_code', 'title', 'track'].sort())
    for (const author of item.authors) expect(Object.keys(author).sort()).toEqual(['affiliation', 'full_name'])
  }
})

test('public conference page displays enabled accepted abstracts', async ({ page }) => {
  const slug = process.env.MIGRATION_ABSTRACT_SLUG
  expect(slug).toBeTruthy()
  await page.goto(`/c/${slug}`)
  await expect(page.getByRole('heading', { name: 'Accepted papers' })).toBeVisible()
  await expect(page.getByText(new RegExp(`Synthetic accepted abstract ${slug!.replace('abstract-', '')}`))).toBeVisible()
})

test('audience certificate progress is available to an authorized account', async ({ page }) => {
  await page.goto('/super-admin/login')
  await page.locator('#sa-email').fill('e2e-admin@example.com')
  await page.locator('#sa-password').fill('Str0ng!Pass1')
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page).toHaveURL(/\/super-admin$/)
  const conference = await (await page.request.get('/api/conferences/e2e-conf')).json()
  const response = await page.request.get(`/api/conferences/${conference.conference.id}/audience/certificate-progress`)
  expect(response.status()).toBe(200)
  const progress = await response.json()
  expect(typeof progress.registered).toBe('boolean')
  expect(typeof progress.checked_in).toBe('boolean')
  expect(typeof progress.eligible).toBe('boolean')
  expect(progress.sessions_by_method).toEqual({ qr: 0, online: 0, manual: 0 })
  const syntheticSlug = process.env.MIGRATION_CERTIFICATE_SLUG
  expect(syntheticSlug).toBeTruthy()
  const syntheticConference = await (await page.request.get(`/api/conferences/${syntheticSlug}`)).json()
  const eligibleResponse = await page.request.get(`/api/conferences/${syntheticConference.conference.id}/audience/certificate-progress`)
  expect(eligibleResponse.status()).toBe(200)
  const eligible = await eligibleResponse.json()
  expect(eligible).toMatchObject({ registered: true, checked_in: true, sessions_attended: 0, min_sessions: 0, released: false, eligible: true, certificate: null })
})
