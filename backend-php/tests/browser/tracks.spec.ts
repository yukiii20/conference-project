import { expect, test } from '@playwright/test'

test('convenor adds and deactivates a track in the browser', async ({ page }) => {
  const slug = process.env.PHP_TRACK_BROWSER_SLUG ?? ''
  expect(slug).toMatch(/^notif-zp[a-z0-9]{4,15}-open$/)
  const name = `Browser track ${Date.now()}`
  await page.goto(`/c/${slug}/login`)
  await page.locator('#si-email').fill('e2e-convenor@example.com')
  await page.locator('#si-password').fill('Str0ng!Pass1')
  await page.locator('#si-role').selectOption('convenor')
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page).toHaveURL(/\/convenor/)
  await page.locator('[id$="-sidebar"]').getByRole('link', { name: 'Dates and tracks' }).click()
  await page.getByRole('link', { name: 'Tracks', exact: true }).click()
  await page.getByPlaceholder('Track name').fill(name)
  await page.getByRole('button', { name: 'Add track' }).click()
  await page.getByRole('button', { name: 'Deactivate', exact: true }).click()
  await expect(page.getByRole('button', { name: 'Activate', exact: true })).toBeVisible()
})
