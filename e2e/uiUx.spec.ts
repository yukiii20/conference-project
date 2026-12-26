import { expect, test, type Page } from '@playwright/test'

/**
 * Regression checks for UI_UX_IMPROVEMENT_REPORT.md (each test names the defect it guards):
 * - D3 video: "Watch the demo" left focus on its button, so Space (pause) pressed it again and play() ran again.
 * - D3 video: a video that cannot be played says so instead of showing an empty black box.
 * - D1 stale data: an image upload bypassed the API client, so the re-read after it (here the header avatar after a
 *   new profile photo) returned the cached pre-upload answer until a manual refresh.
 * - D4 file picker: the raw browser file control is replaced by a visible button, the chosen name and Remove.
 * - D8 notifications: "Mark all as read" on the Notifications page left the header bell's count until its next poll.
 *
 * Run against the isolated test lab only, one browser and one worker at a time.
 */

// Mirrors server/tests/e2eSeed.ts — keep in sync if that fixture changes.
const FIXTURE = {
  conferenceSlug: 'e2e-conf',
  convenorEmail: 'e2e-convenor@example.com',
  password: 'Str0ng!Pass1',
}
const SIDEBAR = '[id$="-sidebar"]'
// 1×1 PNG.
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', 'base64')

async function signIn(page: Page, email: string, role: string) {
  await page.goto(`/c/${FIXTURE.conferenceSlug}/login`)
  await page.locator('#si-email').fill(email)
  await page.locator('#si-password').fill(FIXTURE.password)
  await page.locator('#si-role').selectOption(role)
  await Promise.all([page.waitForResponse((res) => res.url().includes('/api/auth/login')), page.getByRole('button', { name: 'Sign in' }).click()])
}

test.describe('product tour video (D3)', () => {
  test.beforeEach(async ({ page }) => {
    // Counts every play() call, whatever started it, without needing the codec to actually play the file.
    await page.addInitScript(() => {
      const w = window as unknown as { __plays: number }
      w.__plays = 0
      const original = HTMLMediaElement.prototype.play
      HTMLMediaElement.prototype.play = function (this: HTMLMediaElement) {
        w.__plays++
        return original.call(this)
      }
    })
  })

  test('Watch the demo hands focus to the player, so Space never starts it a second time', async ({ page }) => {
    await page.goto('/')
    await page.getByRole('button', { name: 'Watch the demo' }).click()
    const video = page.locator('#demo video')
    await expect(video).toHaveAttribute('controls', '')
    await expect.poll(() => page.evaluate(() => document.activeElement?.tagName)).toBe('VIDEO')
    expect(await page.evaluate(() => (window as unknown as { __plays: number }).__plays)).toBe(1)

    await page.keyboard.press('Space')
    await page.waitForTimeout(300)
    // Before the fix, Space re-activated the focused "Watch the demo" button: a second play() call.
    expect(await page.evaluate(() => (window as unknown as { __plays: number }).__plays)).toBe(1)
  })

  test('the cover states the real length, and a video that cannot load says so with a download link', async ({ page }) => {
    // WebKit loads media outside Playwright's request routing (measured: the route was never hit and the real file
    // played), so the missing file cannot be simulated there. Chromium and Firefox cover the error path.
    test.skip(test.info().project.name === 'webkit', 'WebKit media requests bypass page.route')
    await page.route('**/video/product-video-web.mp4', (route) => route.fulfill({ status: 404, body: '' }))
    await page.goto('/')
    const cover = page.getByRole('button', { name: /Play the product tour \(2 minutes 20 seconds\)/ })
    await cover.scrollIntoViewIfNeeded()
    await expect(cover).toContainText('2:20')
    await cover.click()
    const alert = page.locator('#demo').getByRole('alert')
    await expect(alert).toContainText('could not be played')
    await expect(alert.getByRole('link', { name: /Download the video/ })).toHaveAttribute('href', '/video/product-video-web.mp4')
  })
})

test('a new profile photo shows in the header straight away, without a page refresh (D1)', async ({ page }) => {
  await signIn(page, FIXTURE.convenorEmail, 'convenor')
  await expect(page).toHaveURL(/\/convenor/)
  await page.goto('/profile')
  await expect(page.getByRole('heading', { name: 'My profile' })).toBeVisible()
  const header = page.locator('header').first()
  const photoInput = page.locator('input[type="file"]').first()

  // Start from "no photo" so the header shows initials (a photo left by an earlier run is removed first).
  if (await page.getByRole('button', { name: 'Remove photo' }).count()) {
    await page.getByRole('button', { name: 'Remove photo' }).click()
    await page.getByRole('dialog').getByRole('button', { name: 'Remove' }).click()
    await expect(page.getByText('Photo removed.')).toBeVisible()
  }
  await expect(header.locator('img[src*="/files/public/avatars/"]')).toHaveCount(0)

  await photoInput.setInputFiles({ name: 'me.png', mimeType: 'image/png', buffer: PNG })
  await expect(page.getByText('Photo updated.')).toBeVisible()
  // The header re-reads the session after the upload; it must get the new answer, not the cached one.
  await expect(header.locator('img[src*="/files/public/avatars/"]')).toHaveCount(1, { timeout: 5_000 })
  // The upload also says what it accepts.
  await expect(page.getByText('PNG, JPG, WEBP, up to 5 MB.')).toBeVisible()

  // Leave the shared fixture account as it was.
  await page.getByRole('button', { name: 'Remove photo' }).click()
  await page.getByRole('dialog').getByRole('button', { name: 'Remove' }).click()
  await expect(header.locator('img[src*="/files/public/avatars/"]')).toHaveCount(0, { timeout: 5_000 })
})

test('audience materials use a visible file picker: button, chosen name and size, Remove (D4)', async ({ page }) => {
  await signIn(page, FIXTURE.convenorEmail, 'convenor')
  await expect(page).toHaveURL(/\/convenor/)
  await page.goto('/convenor/event/audience')
  const picker = page.locator('[data-file-picker]').filter({ hasText: 'PDF, Word, PowerPoint, PNG or JPG, up to 25 MB.' })
  await expect(picker.getByRole('button', { name: 'Choose file' })).toBeVisible()
  // The native control stays in the page for assistive technology and is labelled, but is not the visible control.
  // Playwright counts a screen-reader-only (1 × 1 px, clipped) element as "visible", so check the size instead.
  const native = picker.getByLabel('File', { exact: true })
  await expect(native).toHaveAttribute('type', 'file')
  const box = await native.boundingBox()
  expect(box && box.width <= 1 && box.height <= 1).toBe(true)

  await picker.locator('input[type="file"]').setInputFiles({ name: 'venue-map.png', mimeType: 'image/png', buffer: PNG })
  await expect(picker.getByTestId('file-picker-name')).toHaveText('venue-map.png')
  await expect(picker.getByText('1 KB')).toBeVisible()
  await expect(picker.locator('img')).toHaveCount(1) // picture preview
  await picker.getByRole('button', { name: 'Remove venue-map.png' }).click()
  await expect(picker.getByRole('button', { name: 'Choose file' })).toBeVisible()
  await expect(picker.getByTestId('file-picker-name')).toHaveCount(0)
})

test('marking all notifications read on the page clears the header bell at once (D8)', async ({ page }) => {
  const stamp = Date.now()
  const authorEmail = `e2e-uiux-author-${stamp}@example.com`
  await page.goto(`/c/${FIXTURE.conferenceSlug}/signup`)
  await page.getByRole('button', { name: /^Author\b/ }).click()
  await page.getByRole('button', { name: 'Continue' }).click()
  await page.locator('#su-full_name').fill('UI UX Author')
  await page.locator('#su-email').fill(authorEmail)
  await page.locator('#su-phone').fill('9876543210')
  await page.locator('#su-password').fill(FIXTURE.password)
  await page.locator('#su-confirm_password').fill(FIXTURE.password)
  await page.getByRole('checkbox').check()
  await page.getByRole('button', { name: 'Create account' }).click()
  await expect(page.getByText('Account created')).toBeVisible()

  await signIn(page, FIXTURE.convenorEmail, 'convenor')
  await page.locator(SIDEBAR).getByRole('link', { name: 'People' }).click()
  const row = page.locator('li', { hasText: authorEmail })
  await row.getByRole('button', { name: 'Approve' }).click()
  await page.getByRole('dialog').getByRole('button', { name: 'Approve' }).click()
  await expect(row).toHaveCount(0)

  await signIn(page, authorEmail, 'author')
  await expect(page).toHaveURL(/\/portal/)
  const bell = page.getByRole('button', { name: /Notifications/ })
  await expect(bell.getByText('1')).toBeVisible()
  await page.goto('/portal/notifications')
  await expect(bell.getByText('1')).toBeVisible()
  await page.getByRole('button', { name: 'Mark all read' }).click()
  // Before the fix the bell kept "1" until its 60-second poll.
  await expect(bell.getByText('1')).toHaveCount(0, { timeout: 5_000 })
})
