import { expect, test } from '@playwright/test'

test('convenor adds a supporter and a public visitor can see it', async ({ page, browser }) => {
  const slug = process.env.PHP_SUPPORTER_BROWSER_SLUG ?? ''
  expect(slug).toMatch(/^notif-zp[a-z0-9]{4,15}-open$/)
  const name = `Browser Supporter ${Date.now()}`
  await page.goto(`/c/${slug}/login`)
  await page.locator('#si-email').fill('e2e-convenor@example.com')
  await page.locator('#si-password').fill('Str0ng!Pass1')
  await page.locator('#si-role').selectOption('convenor')
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page).toHaveURL(/\/convenor/)
  await page.locator('[id$="-sidebar"]').getByRole('link', { name: 'Conference setup' }).click()
  await page.getByRole('link', { name: 'Supporters', exact: true }).click()
  const created = page.waitForResponse((response) => response.url().endsWith('/supporters')
    && response.request().method() === 'POST')
  await page.getByPlaceholder('Name', { exact: true }).last().fill(name)
  await page.getByRole('button', { name: 'Add supporter', exact: true }).click()
  expect((await created).status()).toBe(201)
  const visitor = await browser.newPage()
  try {
    await visitor.goto(`${new URL(page.url()).origin}/c/${slug}#supporters`)
    await expect(visitor.getByText(name, { exact: true })).toBeVisible()
  } finally {
    await visitor.close()
  }
})
