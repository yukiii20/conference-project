import { expect, test } from '@playwright/test'

test('registered audience ticket displays its check-in QR and can request a ticket email', async ({ page }) => {
  await page.goto('/super-admin/login')
  await page.locator('#sa-email').fill('e2e-admin@example.com')
  await page.locator('#sa-password').fill('Str0ng!Pass1')
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page).toHaveURL(/\/super-admin$/)

  await page.goto('/c/cert-zpcert29zq0/ticket')
  const ticket = page.getByRole('article', { name: 'Your ticket' })
  await expect(ticket).toBeVisible()
  await expect(ticket.getByRole('img', { name: /Check-in QR code for ticket/ })).toBeVisible()

  await page.getByRole('button', { name: 'Email it to me' }).click()
  await expect(page.getByRole('status')).toContainText('Your ticket is on its way to your email.')
})
