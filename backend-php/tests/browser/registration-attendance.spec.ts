import { expect, test } from '@playwright/test'

test('synthetic attendee ticket-code lookup and manual check-in use PHP attendance routes', async ({ page }) => {
  const slug = process.env.PHP_ATTENDANCE_BROWSER_SLUG ?? ''
  expect(slug).toMatch(/^notif-zp[a-z0-9]{5,15}-open$/)

  await page.route('**/api/**', async (route) => {
    const url = new URL(route.request().url())
    await route.fetch({
      url: `http://127.0.0.1:4200${url.pathname}${url.search}`,
      headers: { ...route.request().headers(), origin: 'http://localhost:5273' },
    }).then((response) => route.fulfill({ response }))
  })

  await page.goto(`/c/${slug}/login`)
  await page.locator('#si-email').fill('e2e-convenor@example.com')
  await page.locator('#si-password').fill('Str0ng!Pass1')
  await page.locator('#si-role').selectOption('convenor')
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page).toHaveURL(/\/convenor/)

  await page.locator('[id$="-sidebar"]').getByRole('link', { name: 'Event' }).click()
  await page.getByRole('link', { name: 'Attendance', exact: true }).click()
  await page.getByRole('tab', { name: 'Enter ticket code' }).click()
  await page.getByPlaceholder('Ticket code (e.g. A112-R0001), name or email').fill('Contract confirmed Attendee')
  const attendee = page.locator('li', { hasText: 'Contract confirmed Attendee' })
  await expect(attendee).toBeVisible()
  await attendee.getByRole('button', { name: 'Select' }).click()

  const result = page.getByTestId('checkin-result')
  await expect(result.getByText('Ready to check in')).toBeVisible()
  await result.getByRole('button', { name: 'Check in' }).click()
  await expect(result.getByText('This person has been checked in.')).toBeVisible()
})
