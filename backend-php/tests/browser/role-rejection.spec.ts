import { expect, test } from '@playwright/test'

test('convenor rejects an author request from the People tab', async ({ page }) => {
  const slug = process.env.PHP_ROLE_BROWSER_SLUG ?? ''
  expect(slug).toMatch(/^notif-zp[a-z0-9]{4,15}-open$/)
  const email = `browser-rejection-${Date.now()}@example.test`
  const password = 'Str0ng!Pass1'
  const reason = 'Synthetic browser rejection reason'

  await page.goto(`/c/${slug}/login`)
  const signupStatus = await page.evaluate(async ({ slug, email, password }) => {
    const published = await fetch('/api/conferences/' + slug)
    const { conference } = await published.json()
    const response = await fetch('/api/auth/register', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        conference_id: conference.id, requested_role: 'author',
        full_name: 'Browser Rejection Author', email, password, phone: '9877777777',
      }),
    })
    return response.status
  }, { slug, email, password })
  expect(signupStatus).toBe(201)
  await page.locator('#si-email').fill('e2e-convenor@example.com')
  await page.locator('#si-password').fill(password)
  await page.locator('#si-role').selectOption('convenor')
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page).toHaveURL(/\/convenor/)
  await page.locator('[id$="-sidebar"]').getByRole('link', { name: 'People' }).click()
  const row = page.getByRole('listitem').filter({ hasText: email })
  await row.getByRole('button', { name: 'Reject', exact: true }).click()
  await row.getByLabel('Reason for rejecting').fill(reason)
  await row.getByRole('button', { name: 'Confirm reject' }).click()
  await expect(row).toHaveCount(0)
  await page.getByRole('tab', { name: 'Rejected' }).click()
  await expect(row.getByText('Reason: ' + reason)).toBeVisible()
})
