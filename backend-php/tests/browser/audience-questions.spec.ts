import { expect, test } from '@playwright/test'

test('conference moderator sees synthetic live Q&A from the PHP API', async ({ page }) => {
  await page.goto('/super-admin/login')
  await page.locator('#sa-email').fill('e2e-admin@example.com')
  await page.locator('#sa-password').fill('Str0ng!Pass1')
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page).toHaveURL(/\/super-admin$/)

  const conference = await (await page.request.get('/api/conferences/e2e-conf')).json()
  const programme = await (await page.request.get(`/api/conferences/${conference.conference.id}/audience/programme`)).json()
  let session: { id: string } | undefined
  for (const item of programme.sessions as Array<{ id: string }>) {
    const questions = await page.request.get(`/api/conferences/${conference.conference.id}/audience/sessions/${item.id}/questions`)
    if (questions.ok() && (await questions.json()).questions.some((question: { body: string }) => question.body === 'Synthetic Q&A answered audienceq115')) {
      session = item
      break
    }
  }
  expect(session).toBeTruthy()

  const responsePromise = page.waitForResponse((response) => response.url().includes('/questions/moderate') && response.request().method() === 'GET')
  await page.goto(`/moderate/${conference.conference.id}/${session.id}`)
  const response = await responsePromise
  expect(response.status()).toBe(200)
  expect(response.headers()['cache-control']).toContain('no-store')
  await expect(page.getByText('Synthetic Q&A anonymous audienceq115')).toBeVisible()
  await page.getByRole('tab', { name: /answered/ }).click()
  await expect(page.getByText('Synthetic Q&A answered audienceq115')).toBeVisible()
})
