import { expect, test, type Page, type Route } from '@playwright/test'

/**
 * UAT defect D-2 (UAT_DEFECT_D2_SIGN_IN_RATE_LIMIT.md): a 429 from the shared sign-in limit must never read like a wrong
 * password, must show the Retry-After wait, and sign-in must work again once the window is over. The 401 and 429
 * answers are stubbed in the browser with the PHP API's exact bodies and headers, so this spec never uses up the
 * test site's real sign-in allowance; the final sign-ins after the window are real.
 *   bash scripts/test-lab/lab.sh e2e signInErrors.spec.ts
 */

// Mirrors server/tests/e2eSeed.ts — keep in sync if that fixture changes.
const FIXTURE = {
  conferenceSlug: 'e2e-conf',
  adminEmail: 'e2e-admin@example.com',
  convenorEmail: 'e2e-convenor@example.com',
  password: 'Str0ng!Pass1',
}

const LOGIN_ROLES = ['author', 'reviewer', 'session_chair', 'staff', 'manager', 'convenor', 'attendee'] as const

const WRONG = 'Email or password is incorrect.'
const LIMITED = 'Too many sign-in attempts. Please try again later.'

function wrongPassword(route: Route) {
  return route.fulfill({ status: 401, contentType: 'application/json', body: JSON.stringify({ error: { message: WRONG } }) })
}

function rateLimited(route: Route, retryAfter: number | null) {
  return route.fulfill({
    status: 429,
    contentType: 'application/json',
    headers: retryAfter === null ? {} : { 'Retry-After': String(retryAfter) },
    body: JSON.stringify({ error: { message: 'Too many attempts. Please wait a few minutes and try again.' } }),
  })
}

async function fillAdmin(page: Page, email: string, password: string) {
  await page.locator('#sa-email').fill(email)
  await page.locator('#sa-password').fill(password)
}

async function fillConference(page: Page, email: string, password: string, role: string) {
  await page.locator('#si-email').fill(email)
  await page.locator('#si-password').fill(password)
  await page.locator('#si-role').selectOption(role)
}

test.describe('Super Admin sign-in errors', () => {
  test('401 says incorrect; 429 says too many attempts with the wait; sign-in works after the window', async ({ page }) => {
    await page.clock.install()
    await page.goto('/super-admin/login')
    const alert = page.locator('.sa-login__notice[role="alert"]').first()
    const submit = page.getByRole('button', { name: 'Sign in' })

    await page.route('**/api/auth/admin-login', wrongPassword)
    await fillAdmin(page, 'nobody@example.com', 'Wrong!Pass1')
    await submit.click()
    await expect(alert).toHaveText(WRONG)

    await page.unroute('**/api/auth/admin-login')
    await page.route('**/api/auth/admin-login', (route) => rateLimited(route, 896))
    await submit.click()
    await expect(alert).toContainText(LIMITED)
    await expect(alert).toContainText('You can try again in about 15 minutes.')
    await expect(alert).not.toContainText('incorrect')
    await expect(submit).toBeDisabled()

    await page.clock.runFor(14 * 60_000 + 10_000) // 46 s left
    await expect(alert).toContainText('You can try again in less than a minute.')

    await page.clock.runFor(47_000)
    await expect(page.locator('.sa-login__notice[role="alert"]')).toHaveCount(0)
    await expect(submit).toBeEnabled()

    // The window is over: a real sign-in goes through.
    await page.unroute('**/api/auth/admin-login')
    await fillAdmin(page, FIXTURE.adminEmail, FIXTURE.password)
    await submit.click()
    await expect(page).toHaveURL(/\/super-admin(?!\/login)/)
  })

  test('429 without Retry-After still says too many attempts and leaves the form usable', async ({ page }) => {
    await page.goto('/super-admin/login')
    await page.route('**/api/auth/admin-login', (route) => rateLimited(route, null))
    await fillAdmin(page, 'nobody@example.com', 'Wrong!Pass1')
    await page.getByRole('button', { name: 'Sign in' }).click()
    const alert = page.locator('.sa-login__notice[role="alert"]').first()
    await expect(alert).toHaveText(LIMITED)
    await expect(page.getByRole('button', { name: 'Sign in' })).toBeEnabled()
  })
})

test.describe('conference sign-in errors, every role', () => {
  for (const role of LOGIN_ROLES) {
    test(`${role}: 401 says incorrect; 429 says too many attempts with the wait`, async ({ page }) => {
      await page.goto(`/c/${FIXTURE.conferenceSlug}/login`)
      const alert = page.getByRole('alert').filter({ hasText: /incorrect|Too many/ })
      const submit = page.getByRole('button', { name: 'Sign in' })

      await page.route('**/api/auth/login', wrongPassword)
      await fillConference(page, 'nobody@example.com', 'Wrong!Pass1', role)
      await submit.click()
      await expect(alert).toHaveText(WRONG)

      await page.unroute('**/api/auth/login')
      await page.route('**/api/auth/login', (route) => rateLimited(route, 120))
      await submit.click()
      await expect(alert).toContainText(LIMITED)
      await expect(alert).toContainText('You can try again in about 2 minutes.')
      await expect(alert).not.toContainText('incorrect')
    })
  }

  test('convenor: sign-in works again once the window is over', async ({ page }) => {
    await page.clock.install()
    await page.goto(`/c/${FIXTURE.conferenceSlug}/login`)
    const submit = page.getByRole('button', { name: 'Sign in' })

    await page.route('**/api/auth/login', (route) => rateLimited(route, 30))
    await fillConference(page, FIXTURE.convenorEmail, FIXTURE.password, 'convenor')
    await submit.click()
    await expect(page.getByRole('alert').filter({ hasText: LIMITED })).toContainText('less than a minute')
    await expect(submit).toBeDisabled()

    await page.clock.runFor(31_000)
    await expect(submit).toBeEnabled()
    await expect(page.getByRole('alert').filter({ hasText: LIMITED })).toHaveCount(0)

    await page.unroute('**/api/auth/login')
    await submit.click()
    await expect(page).toHaveURL(/\/convenor/)
  })
})
