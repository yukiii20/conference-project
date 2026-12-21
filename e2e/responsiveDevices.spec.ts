import { expect, test, type Page } from '@playwright/test'

/**
 * Responsive and cross-device regression checks that supplement responsive.spec.ts. That spec covers widths 320, 360,
 * 375, 390, 430, 768, 1024, 1440 and 1920 px in portrait across every role. This one adds the remaining device widths
 * of RESPONSIVE_COMPATIBILITY_REPORT.md, the landscape orientations, a 200 % zoom stand-in, touch-only navigation and
 * the check-in camera controls.
 *
 * All of this is browser EMULATION (viewport, touch flag, stubbed camera). It does not prove physical-device
 * compatibility; that is the physical-device checklist in the report.
 *
 * Run one browser at a time with one worker (playwright.config.ts), against the test lab only.
 */

// Mirrors server/tests/e2eSeed.ts — keep in sync if that fixture changes.
const FIXTURE = {
  conferenceSlug: 'e2e-conf',
  authorEmail: 'e2e-author@example.com',
  staffEmail: 'e2e-staff@example.com',
  password: 'Str0ng!Pass1',
}
const SIDEBAR = '[id$="-sidebar"]'

/** Widths of the report not already in responsive.spec.ts, as [width, height] (portrait for phones and tablets). */
const EXTRA_VIEWPORTS: Array<{ name: string; width: number; height: number }> = [
  { name: 'Pixel 7 / Galaxy S23 portrait', width: 393, height: 851 },
  { name: 'iPhone Plus / XR portrait', width: 414, height: 896 },
  { name: 'large Android portrait', width: 480, height: 960 },
  { name: 'small tablet portrait', width: 600, height: 960 },
  { name: 'iPad Air portrait', width: 820, height: 1180 },
  { name: 'iPad Pro 11 portrait', width: 834, height: 1194 },
  { name: 'Chromebook / laptop', width: 1280, height: 800 },
  { name: 'Windows laptop', width: 1366, height: 768 },
  { name: 'ultrawide / QHD monitor', width: 2560, height: 1440 },
]

/** Landscape phones and tablets: short viewports are where sticky headers, drawers and dialogs run out of room. */
const LANDSCAPE_VIEWPORTS: Array<{ name: string; width: number; height: number }> = [
  { name: 'iPhone SE landscape', width: 667, height: 375 },
  { name: 'iPhone 14 landscape', width: 844, height: 390 },
  { name: 'Galaxy S landscape', width: 800, height: 360 },
  { name: 'iPad Mini landscape', width: 1024, height: 768 },
  // 1280×800 at 200 % browser zoom lays out like a 640×400 viewport (CSS pixels); an approximation of real zoom.
  { name: '1280×800 at 200 % zoom (approx.)', width: 640, height: 400 },
]

async function expectNoHorizontalOverflow(page: Page, label: string) {
  const { scrollWidth, clientWidth } = await page.evaluate(() => ({
    scrollWidth: document.documentElement.scrollWidth,
    clientWidth: document.documentElement.clientWidth,
  }))
  expect(scrollWidth - clientWidth, `horizontal overflow on "${label}" (${scrollWidth} vs ${clientWidth})`).toBeLessThanOrEqual(1)
}

async function signIn(page: Page, email: string, role: string) {
  await page.goto(`/c/${FIXTURE.conferenceSlug}/login`)
  await page.locator('#si-email').fill(email)
  await page.locator('#si-password').fill(FIXTURE.password)
  await page.locator('#si-role').selectOption(role)
  await Promise.all([
    page.waitForResponse((res) => res.url().includes('/api/auth/login')),
    page.getByRole('button', { name: 'Sign in' }).click(),
  ])
  await expect(page).toHaveURL(/\/portal/)
}

/**
 * Opens the sidebar drawer when the link is not on screen, then follows the link. Decided on the viewport, not on
 * isVisible(): a closed off-canvas drawer's links still count as "visible" (they have a size, left of the viewport),
 * and in WebKit the portal can render after networkidle (same approach as clickNavItem in responsive.spec.ts).
 */
async function goToSection(page: Page, label: string) {
  await page.waitForLoadState('networkidle')
  const link = page.locator(SIDEBAR).getByRole('link', { name: label })
  const toggle = page.getByRole('button', { name: 'Menu', exact: true })
  await expect(link.or(toggle).first()).toBeVisible()
  const onScreen = () =>
    link.evaluate((el) => { const r = el.getBoundingClientRect(); return r.width > 0 && r.height > 0 && r.right > 0 && r.left < window.innerWidth }, undefined, { timeout: 1000 }).catch(() => false)
  if (!(await onScreen())) {
    await toggle.click()
    await expect.poll(onScreen).toBe(true)
  }
  await link.click()
  await page.waitForLoadState('networkidle')
}

for (const vp of [...EXTRA_VIEWPORTS, ...LANDSCAPE_VIEWPORTS]) {
  test.describe(`devices @ ${vp.width}×${vp.height} (${vp.name})`, () => {
    test.beforeEach(async ({ page }) => {
      await page.setViewportSize({ width: vp.width, height: vp.height })
    })

    test('public pages, certificate verification and ticket page have no horizontal overflow', async ({ page }) => {
      for (const [path, label] of [
        ['/', 'home'],
        [`/c/${FIXTURE.conferenceSlug}`, 'conference page'],
        [`/c/${FIXTURE.conferenceSlug}/login`, 'conference sign-in'],
        ['/signup', 'sign-up'],
        ['/verify', 'certificate verification'],
        ['/verify/this-token-does-not-exist', 'certificate verification (invalid)'],
        [`/c/${FIXTURE.conferenceSlug}/ticket`, 'ticket page'],
      ] as const) {
        await page.goto(path)
        await page.waitForLoadState('networkidle')
        await expectNoHorizontalOverflow(page, label)
      }
    })

    test('author and staff portal sections have no horizontal overflow', async ({ page }) => {
      await signIn(page, FIXTURE.authorEmail, 'author')
      await expectNoHorizontalOverflow(page, 'author dashboard')
      for (const section of ['My submissions', 'My ticket', 'My certificates']) {
        await goToSection(page, section)
        await expectNoHorizontalOverflow(page, `author / ${section}`)
      }

      await signIn(page, FIXTURE.staffEmail, 'staff')
      await goToSection(page, 'Check-in desk')
      for (const tab of ['Scan with camera', 'Upload QR image', 'Enter ticket code']) {
        await page.getByRole('tab', { name: tab }).click()
        await expectNoHorizontalOverflow(page, `staff / Check-in desk / ${tab}`)
      }
    })

    test('the sidebar drawer opens and closes and stays inside the viewport', async ({ page }) => {
      await signIn(page, FIXTURE.authorEmail, 'author')
      await page.waitForLoadState('networkidle')
      const toggle = page.getByRole('button', { name: 'Menu', exact: true })
      test.skip(!(await toggle.isVisible()), 'desktop layout: the sidebar is always shown')
      await toggle.click()
      const sidebar = page.locator(SIDEBAR)
      const box = await sidebar.boundingBox()
      expect(box, 'drawer has a box').not.toBeNull()
      expect(box!.x).toBeGreaterThanOrEqual(0)
      expect(box!.x + box!.width).toBeLessThanOrEqual(vp.width + 1)
      await page.keyboard.press('Escape')
      await expectNoHorizontalOverflow(page, 'portal after closing the drawer')
    })
  })
}

test.describe('touch-only navigation (no hover)', () => {
  test.use({ hasTouch: true, viewport: { width: 390, height: 844 } })

  test('a phone user can open the drawer and reach every listed section by tapping', async ({ page }) => {
    await signIn(page, FIXTURE.authorEmail, 'author')
    await page.waitForLoadState('networkidle')
    for (const section of ['My submissions', 'My ticket', 'My certificates']) {
      await page.getByRole('button', { name: 'Menu', exact: true }).tap()
      await page.locator(SIDEBAR).getByRole('link', { name: section }).tap()
      await page.waitForLoadState('networkidle')
      await expect(page.getByRole('heading', { level: 1 }).first()).toBeVisible()
    }
  })
})

test.describe('check-in camera controls (stubbed camera)', () => {
  test.use({ viewport: { width: 390, height: 844 } })

  test('the scanner asks for the rear camera, and Switch camera asks for the front one', async ({ page, browserName }) => {
    // Playwright's WebKit build for Windows has no media stack at all (no MediaStream, captureStream or mediaDevices,
    // checked 2026-12-21), so no camera can be stubbed there; the page correctly says "Camera not available". Real
    // Safari is covered by the physical-device checklist (ACCEPTANCE_TEST_PACK.md §2).
    test.skip(browserName === 'webkit' && process.platform === 'win32', 'WebKit on Windows has no MediaStream to stub a camera with')
    // A canvas stream stands in for the camera, so this runs on every engine without a real device or permission
    // prompt. It records the facingMode of each request.
    await page.addInitScript(() => {
      const w = window as unknown as { __facingModes: string[] }
      w.__facingModes = []
      const fake = async (constraints?: MediaStreamConstraints) => {
        const video = constraints?.video
        w.__facingModes.push(typeof video === 'object' && video ? String(video.facingMode ?? '') : '')
        const canvas = document.createElement('canvas')
        canvas.width = 320
        canvas.height = 240
        const ctx = canvas.getContext('2d')!
        const paint = () => {
          ctx.fillStyle = '#444'
          ctx.fillRect(0, 0, canvas.width, canvas.height)
          requestAnimationFrame(paint)
        }
        paint()
        return canvas.captureStream(10)
      }
      Object.defineProperty(navigator, 'mediaDevices', {
        configurable: true,
        value: { getUserMedia: fake, enumerateDevices: async () => [] },
      })
    })
    await signIn(page, FIXTURE.staffEmail, 'staff')
    await goToSection(page, 'Check-in desk')
    await page.getByRole('tab', { name: 'Scan with camera' }).click()
    await page.getByRole('button', { name: 'Start camera' }).click()
    await expect(page.getByRole('button', { name: 'Switch camera' })).toBeVisible()
    await page.getByRole('button', { name: 'Switch camera' }).click()
    await expect(page.getByRole('button', { name: 'Stop camera' })).toBeVisible()
    await expect.poll(() => page.evaluate(() => (window as unknown as { __facingModes: string[] }).__facingModes)).toEqual(['environment', 'user'])
    await page.getByRole('button', { name: 'Stop camera' }).click()
    await expect(page.getByRole('button', { name: 'Start camera' })).toBeVisible()
    await expectNoHorizontalOverflow(page, 'check-in desk with camera controls')
  })
})

