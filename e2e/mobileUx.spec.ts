import { expect, test, type Page } from '@playwright/test'

/**
 * Mobile UX regression checks for MOBILE_UX_IMPROVEMENT_REPORT.md: full-width conference cards, the conference code
 * chip, touch-sized controls, the phone navigation drawer behaving like a dialog, phone record cards instead of
 * sideways tables, the audience bottom bar and day-by-day programme, and dialogs on a landscape phone.
 *
 * Browser EMULATION only (viewport, touch flag): it does not prove real-device behaviour (the report's physical-device
 * checklist does). Run one browser at a time with one worker, against the isolated test lab only.
 */

// Mirrors server/tests/e2eSeed.ts — keep in sync if that fixture changes.
const FIXTURE = {
  conferenceSlug: 'e2e-conf',
  convenorEmail: 'e2e-convenor@example.com',
  staffEmail: 'e2e-staff@example.com',
  password: 'Str0ng!Pass1',
}
const PHONE = { width: 390, height: 844 }

async function signIn(page: Page, email: string, role: string) {
  await page.goto(`/c/${FIXTURE.conferenceSlug}/login`)
  await page.locator('#si-email').fill(email)
  await page.locator('#si-password').fill(FIXTURE.password)
  await page.locator('#si-role').selectOption(role)
  await Promise.all([
    page.waitForResponse((res) => res.url().includes('/api/auth/login')),
    page.getByRole('button', { name: 'Sign in' }).click(),
  ])
}

/** Visible buttons smaller than `min` px in either direction (ignoring screen-reader-only and opted-out ones). */
async function smallButtons(page: Page, min: number): Promise<string[]> {
  return page.evaluate((m) => {
    return [...document.querySelectorAll<HTMLElement>('button, [role="tab"]')]
      .filter((el) => {
        const r = el.getBoundingClientRect()
        const cs = getComputedStyle(el)
        return r.width > 2 && r.height > 2 && cs.visibility !== 'hidden' && !el.closest('[inert],[aria-hidden="true"]') && !el.matches('.sr-only,[data-compact-target]')
      })
      .filter((el) => {
        const r = el.getBoundingClientRect()
        return Math.min(r.width, r.height) < m - 0.5
      })
      .map((el) => `${(el.getAttribute('aria-label') || el.textContent || '').trim().slice(0, 30)} ${Math.round(el.getBoundingClientRect().width)}×${Math.round(el.getBoundingClientRect().height)}`)
  }, min)
}

test.describe('public pages on a phone', () => {
  test.use({ viewport: { width: 360, height: 780 }, hasTouch: true })

  test('the site stays light under forced dark modes, and conference cards are full width with separate badges', async ({ page }) => {
    await page.goto('/')
    // Serialised as "light only" by Chromium, "only light" elsewhere: both mean light, with forced dark modes off.
    expect((await page.evaluate(() => getComputedStyle(document.documentElement).colorScheme)).split(' ').sort().join(' ')).toBe('light only')
    await expect(page.locator('meta[name="color-scheme"]')).toHaveAttribute('content', 'only light')

    const cards = page.locator('a[aria-label$="— view conference"]')
    await cards.first().scrollIntoViewIfNeeded()
    await expect(cards.first()).toBeVisible()
    const geometry = await page.evaluate(() => {
      const card = document.querySelector<HTMLElement>('a[aria-label$="— view conference"]')!
      const grid = card.closest('.grid') as HTMLElement
      const chips = [...card.querySelectorAll<HTMLElement>('[data-card-chip]')].map((c) => c.getBoundingClientRect())
      const overlap =
        chips.length === 2 && !(chips[0].right <= chips[1].left || chips[1].right <= chips[0].left || chips[0].bottom <= chips[1].top || chips[1].bottom <= chips[0].top)
      return { card: card.getBoundingClientRect().width, grid: grid.getBoundingClientRect().width, overlap }
    })
    expect(geometry.card, 'one card per row below 480 px').toBeGreaterThan(geometry.grid * 0.9)
    expect(geometry.overlap, 'status and code badges overlap').toBe(false)
  })

  test('conference page: the code chip is not clipped and key dates fit without sideways scrolling', async ({ page }) => {
    await page.goto(`/c/${FIXTURE.conferenceSlug}`)
    // The coloured code chip (shown when the conference has no logo image).
    const chip = page.locator('nav a[href="#home"] > span[style]')
    if (await chip.count()) {
      await expect(chip).toBeVisible()
      const clipped = await chip.evaluate((el) => el.scrollWidth > el.clientWidth + 1)
      expect(clipped, 'conference code clipped in the top bar').toBe(false)
    }

    const keyDates = page.locator('#key-dates .overflow-x-auto')
    if (await keyDates.count()) {
      const scrolls = await keyDates.evaluate((el) => el.scrollWidth > el.clientWidth + 1)
      expect(scrolls, 'key dates table scrolls sideways at 360 px').toBe(false)
    }
  })
})

test.describe('signed-in screens on a phone', () => {
  test.use({ viewport: PHONE, hasTouch: true })

  test('check-in desk: thumb-sized controls, one row of method tabs, a large Start camera button', async ({ page }) => {
    await signIn(page, FIXTURE.staffEmail, 'staff')
    await page.goto('/portal/staff')
    const tabs = page.getByRole('tab')
    await expect(tabs.first()).toBeVisible()
    const tops = await tabs.evaluateAll((els) => els.slice(0, 3).map((el) => Math.round(el.getBoundingClientRect().top)))
    expect(new Set(tops).size, 'the three check-in methods share one row').toBe(1)
    expect(await smallButtons(page, 44)).toEqual([])
  })

  test('navigation drawer: focus moves in, the page behind is locked, Escape returns focus; Search and Help live there', async ({ page }) => {
    await signIn(page, FIXTURE.staffEmail, 'staff')
    await page.goto('/portal/dashboard')
    const menu = page.getByRole('button', { name: 'Menu', exact: true })
    await menu.click()
    const drawer = page.locator('#portal-sidebar')
    await expect(drawer.getByRole('button', { name: 'Close menu' })).toBeFocused()
    expect(await page.evaluate(() => document.body.style.overflow)).toBe('hidden')
    expect(await page.evaluate(() => document.querySelector('#app-content')?.closest('[inert]') !== null)).toBe(true)
    await expect(drawer.getByRole('button', { name: 'Search pages and sections' })).toBeVisible()
    await expect(drawer.getByRole('link', { name: 'Privacy policy' })).toBeVisible()
    await page.keyboard.press('Escape')
    await expect(menu).toBeFocused()
    expect(await page.evaluate(() => document.body.style.overflow)).toBe('')
    // The page title keeps room in the bar (Search and Help moved into the drawer).
    const crumb = page.getByRole('navigation', { name: 'Breadcrumb' })
    expect((await crumb.boundingBox())!.width).toBeGreaterThan(60)
  })

  test('wide organiser tables become labelled record cards on phones and stay tables on computers', async ({ page }) => {
    await signIn(page, FIXTURE.convenorEmail, 'convenor')
    await page.goto('/convenor/event/attendance')
    await expect(page.getByRole('heading', { level: 1 }).first()).toBeVisible()
    await page.waitForLoadState('networkidle')
    const cards = page.locator('[data-record-cards]')
    test.skip((await cards.count()) === 0, 'no rows in the seeded attendance tables')
    await expect(cards.first()).toBeVisible()
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(1)
    await page.setViewportSize({ width: 1280, height: 900 })
    await expect(page.locator('[data-record-cards]')).toHaveCount(0)
  })
})

test('audience on a phone: bottom bar, day-by-day programme, bar hidden while typing and on tablets', async ({ browser }) => {
  const stamp = Date.now()
  const categoryName = `Mobile UX ${stamp}`
  const sessionTitle = `Mobile Timeline ${stamp}`

  const convenorCtx = await browser.newContext()
  const convenor = await convenorCtx.newPage()
  await signIn(convenor, FIXTURE.convenorEmail, 'convenor')
  const conferenceId = (await (await convenor.request.get(`/api/conferences/${FIXTURE.conferenceSlug}`)).json()).conference.id as string
  const category = await convenor.request.post(`/api/conferences/${conferenceId}/registration-categories`, {
    data: { code: `mux_${stamp}`.slice(0, 40), name: categoryName, is_active: true, display_order: 0 },
  })
  expect(category.status()).toBe(201)
  const room = await convenor.request.post(`/api/conferences/${conferenceId}/rooms`, { data: { name: `Mobile Hall ${stamp}`, equipment: [] } })
  expect(room.status()).toBe(201)
  // Starts now, like audience.spec.ts: inside the seeded conference's dates.
  const startsAt = new Date(Date.now() - 5 * 60_000)
  const session = await convenor.request.post(`/api/conferences/${conferenceId}/sessions`, {
    data: {
      title: sessionTitle,
      session_type: 'paper',
      track_id: null,
      room_id: (await room.json()).id,
      starts_at: startsAt.toISOString(),
      ends_at: new Date(startsAt.getTime() + 3600_000).toISOString(),
      status: 'published',
      delivery_mode: 'in_person',
    },
  })
  expect(session.status()).toBe(201)
  const sessionId = (await session.json()).id as string

  const ctx = await browser.newContext({ viewport: PHONE, hasTouch: true })
  const page = await ctx.newPage()
  try {
    await page.goto(`/c/${FIXTURE.conferenceSlug}/signup`)
    await page.getByRole('button', { name: /^Audience/ }).click()
    await page.getByRole('button', { name: 'Continue' }).click()
    await page.getByLabel(new RegExp(categoryName)).check()
    await page.locator('#su-full_name').fill('Mobile Audience')
    await page.locator('#su-email').fill(`mobile-${stamp}@example.com`)
    await expect(page.locator('#su-phone')).toHaveAttribute('type', 'tel')
    await page.locator('#su-phone').fill('9800000000')
    await page.locator('#su-password').fill(FIXTURE.password)
    await page.locator('#su-confirm_password').fill(FIXTURE.password)
    await page.getByLabel('I agree to the terms of use and privacy policy.').check()
    await page.getByRole('button', { name: 'Create account and register' }).click()
    await expect(page).toHaveURL(new RegExp(`/c/${FIXTURE.conferenceSlug}/ticket`))

    await page.goto('/portal/dashboard')
    const bar = page.getByRole('navigation', { name: 'Sections' })
    await expect(bar).toBeVisible()
    for (const name of ['Home', 'Ticket', 'Programme', 'Q&A', 'More']) await expect(bar.getByText(name, { exact: true })).toBeVisible()
    const box = (await bar.boundingBox())!
    expect(box.y + box.height).toBeGreaterThanOrEqual(PHONE.height - 1)

    await bar.getByRole('link', { name: 'Programme' }).click()
    await expect(page).toHaveURL(/\/portal\/programme/)
    await expect(bar.getByRole('link', { name: 'Programme' })).toHaveAttribute('aria-current', 'page')
    // Day heading, then the session, time first.
    await expect(page.getByRole('heading', { level: 3, name: sessionTitle })).toBeVisible()
    await expect(page.locator('section[aria-labelledby^="programme-day-"] h2').first()).toBeVisible()

    // The on-screen keyboard: the bar steps aside while a field has focus.
    await page.getByRole('searchbox', { name: 'Search sessions' }).focus()
    await expect(bar).toBeHidden()
    await page.getByRole('searchbox', { name: 'Search sessions' }).blur()
    await expect(page.getByRole('navigation', { name: 'Sections' })).toBeVisible()

    // "More" opens the full menu.
    await page.getByRole('navigation', { name: 'Sections' }).getByRole('button', { name: 'More' }).click()
    await expect(page.locator('#portal-sidebar').getByRole('button', { name: 'Close menu' })).toBeFocused()
    await page.keyboard.press('Escape')

    await page.setViewportSize({ width: 1024, height: 768 })
    await expect(page.getByRole('navigation', { name: 'Sections' })).toBeHidden()
  } finally {
    await ctx.close()
    await convenor.request.delete(`/api/conferences/${conferenceId}/sessions/${sessionId}`).catch(() => undefined)
    await convenorCtx.close()
  }
})

test.describe('landscape phone', () => {
  test.use({ viewport: { width: 667, height: 375 }, hasTouch: true })

  test('a dialog fits the short screen with its title, close and buttons reachable', async ({ page }) => {
    await signIn(page, FIXTURE.staffEmail, 'staff')
    await page.goto('/portal/dashboard')
    await page.getByRole('button', { name: 'Help' }).click()
    await page.getByRole('menuitem', { name: 'Keyboard shortcuts' }).click()
    const dialog = page.getByRole('dialog', { name: 'Keyboard shortcuts' })
    await expect(dialog).toBeVisible()
    const box = (await dialog.boundingBox())!
    expect(box.y).toBeGreaterThanOrEqual(0)
    expect(box.y + box.height).toBeLessThanOrEqual(375 + 1)
    await expect(dialog.getByRole('button', { name: 'Close' })).toBeInViewport()
    await dialog.getByRole('button', { name: 'Close' }).click()
    await expect(dialog).toBeHidden()
  })
})
