import { expect, test } from '@playwright/test'

test('convenor saves review settings and reads them back', async ({ page }) => {
  const slug = process.env.PHP_SETTINGS_BROWSER_SLUG ?? ''
  expect(slug).toMatch(/^notif-zp[a-z0-9]{4,15}-open$/)
  await page.goto(`/c/${slug}/login`)
  await page.locator('#si-email').fill('e2e-convenor@example.com')
  await page.locator('#si-password').fill('Str0ng!Pass1')
  await page.locator('#si-role').selectOption('convenor')
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page).toHaveURL(/\/convenor/)
  await page.locator('[id$="-sidebar"]').getByRole('link', { name: 'Papers' }).click()
  await page.getByRole('link', { name: 'Review settings', exact: true }).click()
  const reviewsRequired = page.getByRole('spinbutton').first()
  await reviewsRequired.fill('4')
  await page.getByRole('button', { name: 'Save settings' }).click()
  await expect(page.getByText('Saved.')).toBeVisible()
  await page.reload()
  await expect(reviewsRequired).toHaveValue('4')
})
