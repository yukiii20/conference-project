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
