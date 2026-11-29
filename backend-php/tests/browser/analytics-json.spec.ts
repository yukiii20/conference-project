import { expect, test, type Page } from '@playwright/test'

const conference = 'e2e-conf'
const password = 'Str0ng!Pass1'
const sidebar = '[id$="-sidebar"]'

async function signIn(page: Page) {
  await page.goto(`/c/${conference}/login`)
  await page.locator('#si-email').fill('e2e-convenor@example.com')
  await page.locator('#si-password').fill(password)
  await page.locator('#si-role').selectOption('convenor')
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page).toHaveURL(/\/convenor/)
}

test('conference analytics JSON renders in the convenor portal', async ({ page }) => {
  await signIn(page)
  await page.locator(sidebar).getByRole('link', { name: 'Communication' }).click()
  await page.getByRole('link', { name: 'Analytics', exact: true }).click()

  await expect(page.getByRole('heading', { name: 'Analytics' })).toBeVisible()
  await expect(page.getByText('Reviews overdue')).toBeVisible()
  await expect(page.getByText('Submissions per day')).toBeVisible()
  await expect(page.getByText('Acceptance rate (decided abstracts)')).toBeVisible()
})
