import { expect, test } from '@playwright/test'

test('convenor adds a speaker and a public visitor can see the speaker', async ({ page, browser }) => {
  const slug = process.env.PHP_SPEAKER_BROWSER_SLUG ?? ''
  expect(slug).toMatch(/^notif-zp[a-z0-9]{4,15}-open$/)
  const name = `Browser Speaker ${Date.now()}`
  await page.goto(`/c/${slug}/login`)
  await page.locator('#si-email').fill('e2e-convenor@example.com')
  await page.locator('#si-password').fill('Str0ng!Pass1')
  await page.locator('#si-role').selectOption('convenor')
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page).toHaveURL(/\/convenor/)
  await page.locator('[id$="-sidebar"]').getByRole('link', { name: 'People' }).click()
  await page.getByRole('link', { name: 'Speakers', exact: true }).click()
  await page.getByPlaceholder('Full name').last().fill(name)
  await page.getByRole('button', { name: 'Add speaker', exact: true }).click()
  await expect(page.getByRole('button', { name: 'Delete speaker', exact: true })).toBeVisible()
  const visitor = await browser.newPage()
  try {
    await visitor.goto(`${new URL(page.url()).origin}/c/${slug}#speakers`)
    await expect(visitor.getByText(name, { exact: true })).toBeVisible()
  } finally {
    await visitor.close()
  }
})
