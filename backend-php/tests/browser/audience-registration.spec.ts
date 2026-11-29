import { expect, test } from '@playwright/test'

test('registered synthetic audience account can open its QR ticket', async ({ page }) => {
  const slug = process.env.PHP_REGISTRATION_BROWSER_SLUG ?? ''
  expect(slug).toMatch(/^badge-zp[a-z0-9]{5,12}$/)
  const suffix = slug.slice('badge-zp'.length)
  const email = `badge-staff-zp${suffix}@example.test`
  const password = 'Str0ng!Pass1'

  const conferenceResponse = await page.request.get(`/api/conferences/${slug}`)
  expect(conferenceResponse.status()).toBe(200)
  const conference = (await conferenceResponse.json()).conference
  const optionsResponse = await page.request.get(`/api/conferences/${conference.id}/registration-categories/public`)
  expect(optionsResponse.status()).toBe(200)
  const options = await optionsResponse.json()
  const category = options.categories[0]
  expect(category).toBeTruthy()

  await page.goto(`/c/${slug}/login`)
  await page.locator('#si-email').fill(email)
  await page.locator('#si-password').fill(password)
  await page.locator('#si-role').selectOption('staff')
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page).toHaveURL(/\/portal/)

  const registered = await page.request.post(`/api/conferences/${conference.id}/register`, { data: { category_id: category.id } })
  expect(registered.status()).toBe(201)
  await page.goto(`/c/${slug}/ticket`)
  const ticket = page.getByRole('article', { name: 'Your ticket' })
  await expect(ticket).toBeVisible()
  await expect(ticket.getByRole('img', { name: /Check-in QR code for ticket/ })).toBeVisible()
})
