import { expect, test, type Page } from '@playwright/test'

// Browser-level checks for the 2026-12-15 conference features that the API suite (scripts/test-lab/feature-api.mjs,
// 198 tests) cannot see: page states, accessible form errors, robots meta and access refusals rendered by the pages.
// Written 2026-12-16; first run in the final test stage (FINAL_CONFERENCE_FEATURES_TEST_PLAN.md, steps 14-16).
// Uses only the e2e seed (server/tests/e2eSeed.ts); creates no data.

const SIDEBAR = '[id$="-sidebar"]'
const FIXTURE = { conferenceSlug: 'e2e-conf', staffEmail: 'e2e-staff@example.com', password: 'Str0ng!Pass1' }
const UNKNOWN_SESSION = '00000000-0000-4000-8000-000000000000'

async function conferenceId(page: Page): Promise<string> {
  const res = await page.request.get(`/api/conferences/${FIXTURE.conferenceSlug}`)
  expect(res.status()).toBe(200)
  return ((await res.json()) as { conference: { id: string } }).conference.id
}

test.describe('public certificate verification page', () => {
  test('is not indexed by search engines', async ({ page }) => {
    await page.goto('/verify')
    await expect(page.getByRole('heading', { name: 'Certificate verification' })).toBeVisible()
    await expect(page.locator('meta[name="robots"]')).toHaveAttribute('content', /noindex/)
  })

  test('an empty or malformed ID gives an inline, announced error and no request', async ({ page }) => {
    await page.goto('/verify')
    let verifyCalls = 0
    page.on('request', (r) => { if (r.url().includes('/certificates/verify/')) verifyCalls += 1 })
    const field = page.getByLabel('Verification ID')
    await field.fill('not a valid id!!')
    await field.press('Enter')
    const error = page.locator('#verification-id-error')
    await expect(error).toContainText('Enter the verification ID printed on the certificate')
    await expect(field).toHaveAttribute('aria-invalid', 'true')
    await expect(field).toHaveAttribute('aria-describedby', 'verification-id-error')
    expect(verifyCalls).toBe(0)
  })

  test('a well-formed unknown ID says "Not recognised" (keyboard only)', async ({ page }) => {
    await page.goto('/verify')
    await page.getByLabel('Verification ID').fill('Zz0000000000000000000000000000Q1')
    await page.keyboard.press('Enter')
    await expect(page).toHaveURL(/\/verify\/Zz0000000000000000000000000000Q1$/)
    await expect(page.getByText('Not recognised')).toBeVisible()
  })
})

test.describe('live pages refuse people who may not see them', () => {
  // Both pages sit behind <ProtectedRoute kind="authenticated"> (src/App.tsx): a signed-out visitor is sent to the
  // "choose your conference" sign-in page before the page renders, so its own 401 message is never reached. The API
  // refuses the data as well. (Written 2026-12-16 expecting the page message; corrected at its first run, 12-20.)
  for (const [label, path, api] of [
    ['moderation page', 'moderate', 'live/moderate'],
    ['projector page', 'display', 'live/display'],
  ] as const) {
    test(`${label} without signing in`, async ({ page }) => {
      const id = await conferenceId(page)
      await page.goto(`/${path}/${id}/${UNKNOWN_SESSION}`)
      await expect(page).toHaveURL(/\/login$/)
      await expect(page.getByRole('heading', { name: 'Choose your conference' })).toBeVisible()
      const res = await page.request.get(`/api/conferences/${id}/sessions/${UNKNOWN_SESSION}/${api}`)
      expect(res.status()).toBe(401)
    })
  }
})

test('check-in desk: an unknown ticket code shows "Not found" and records nothing', async ({ page }) => {
  await page.goto(`/c/${FIXTURE.conferenceSlug}/login`)
  await page.locator('#si-email').fill(FIXTURE.staffEmail)
  await page.locator('#si-password').fill(FIXTURE.password)
  await page.locator('#si-role').selectOption('staff')
  await Promise.all([
    page.waitForResponse((res) => res.url().includes('/api/auth/login')),
    page.getByRole('button', { name: 'Sign in' }).click(),
  ])
  await expect(page).toHaveURL(/\/portal/)
  await page.locator(SIDEBAR).getByRole('link', { name: 'Check-in desk' }).click()
  await page.getByRole('tab', { name: 'Enter ticket code' }).click()
  const checkins: string[] = []
  page.on('request', (r) => { if (r.method() === 'POST' && /\/checkin(\/manual)?$/.test(new URL(r.url()).pathname)) checkins.push(r.url()) })
  await page.getByPlaceholder('Ticket code (e.g. A112-R0001), name or email').fill('E2ECONF-R99999999')
  await page.getByRole('button', { name: 'Look up' }).click()
  await expect(page.getByText('Not found', { exact: true })).toBeVisible()
  expect(checkins).toHaveLength(0)
})
