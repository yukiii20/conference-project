import { mkdirSync } from 'node:fs'
import path from 'node:path'
import { expect, test, type Page } from '@playwright/test'

/**
 * Dark mode (DARK_MODE_REPORT.md): the ◐ theme menu, persistence, no light flash, "System default" following the
 * device, printing in the light design, browser-forced dark modes declined, and a contrast audit of public pages and
 * the seven role dashboards in both themes. Run one browser at a time, against the isolated test lab only:
 *   bash scripts/test-lab/lab.sh e2e darkMode.spec.ts                      (Chromium)
 *   E2E_BROWSERS=firefox bash scripts/test-lab/lab.sh e2e darkMode.spec.ts (then webkit)
 *
 * DARK_MODE_SHOTS=<folder> instead captures screenshots (light and dark; DARK_MODE_SHOTS_LIGHT_ONLY=1 for a build
 * without dark mode, the "before" set) at phone, tablet and desktop sizes. Synthetic @example.com data only.
 */

// Mirrors server/tests/e2eSeed.ts — keep in sync if that fixture changes.
const FIXTURE = {
  conferenceSlug: 'e2e-conf',
  adminEmail: 'e2e-admin@example.com',
  convenorEmail: 'e2e-convenor@example.com',
  managerEmail: 'e2e-manager@example.com',
  authorEmail: 'e2e-author@example.com',
  reviewerEmail: 'e2e-reviewer@example.com',
  chairEmail: 'e2e-chair@example.com',
  staffEmail: 'e2e-staff@example.com',
  password: 'Str0ng!Pass1',
}

const DARK_PAGE_BG = 'rgb(15, 24, 40)' // --color-page-bg, dark set
const LIGHT_PAGE_BG = 'rgb(247, 245, 240)' // --color-page-bg, light set

const SHOTS = process.env.DARK_MODE_SHOTS
const LIGHT_ONLY = process.env.DARK_MODE_SHOTS_LIGHT_ONLY === '1'

async function signIn(page: Page, email: string, role: string) {
  await page.goto(`/c/${FIXTURE.conferenceSlug}/login`)
  await page.locator('#si-email').fill(email)
  await page.locator('#si-password').fill(FIXTURE.password)
  await page.locator('#si-role').selectOption(role)
  await Promise.all([page.waitForResponse((res) => res.url().includes('/api/auth/login')), page.getByRole('button', { name: 'Sign in' }).click()])
  await page.waitForURL((u) => !u.pathname.endsWith('/login'))
}

async function signInAsAdmin(page: Page) {
  await page.goto('/super-admin/login')
  await page.locator('#sa-email').fill(FIXTURE.adminEmail)
  await page.locator('#sa-password').fill(FIXTURE.password)
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page).toHaveURL(/\/super-admin$/)
}

/** Sets the stored choice before any page script runs (the same key the app uses). */
async function presetTheme(page: Page, theme: 'light' | 'dark' | null) {
  // Once per tab: a later reload must keep whatever the test (or the user) chose since.
  await page.addInitScript((t) => {
    try {
      if (sessionStorage.getItem('e2e-theme-preset')) return
      sessionStorage.setItem('e2e-theme-preset', '1')
      if (t) localStorage.setItem('cms-theme', t)
      else localStorage.removeItem('cms-theme')
    } catch {
      /* ignore */
    }
  }, theme)
}

async function settle(page: Page) {
  await page.waitForLoadState('networkidle').catch(() => undefined)
  await page.waitForTimeout(400)
}

type Failure = { text: string; ratio: number; required: number; fg: string; bg: string }

/**
 * WCAG text contrast of every visible text element whose background is a plain colour (text over photos, gradients
 * and video is skipped, as are disabled and translucent controls, which WCAG exempts or which cannot be measured).
 */
async function contrastFailures(page: Page): Promise<Failure[]> {
  return page.evaluate(() => {
    const cv = document.createElement('canvas')
    cv.width = cv.height = 1
    const ctx = cv.getContext('2d', { willReadFrequently: true })!
    const rgba = (c: string): [number, number, number, number] => {
      ctx.clearRect(0, 0, 1, 1)
      ctx.fillStyle = '#000'
      ctx.fillStyle = c
      ctx.fillRect(0, 0, 1, 1)
      const d = ctx.getImageData(0, 0, 1, 1).data
      return [d[0], d[1], d[2], d[3] / 255]
    }
    const over = (top: number[], bottom: number[]) => [0, 1, 2].map((i) => top[i] * top[3] + bottom[i] * (1 - top[3])).concat(1)
    const lum = (c: number[]) => {
      const [r, g, b] = c.slice(0, 3).map((v) => {
        const s = v / 255
        return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4
      })
      return 0.2126 * r + 0.7152 * g + 0.0722 * b
    }
    const background = (el: Element): number[] | null => {
      const layers: number[][] = []
      for (let n: Element | null = el; n; n = n.parentElement) {
        const cs = getComputedStyle(n)
        if (cs.backgroundImage !== 'none') return null
        if (n.matches('img, video, canvas, iframe, svg')) return null
        const c = rgba(cs.backgroundColor)
        if (c[3] > 0) layers.push(c)
        if (c[3] >= 1) break
      }
      let base = [255, 255, 255, 1]
      for (let i = layers.length - 1; i >= 0; i -= 1) base = over(layers[i], base)
      return base
    }
    const out: { text: string; ratio: number; required: number; fg: string; bg: string }[] = []
    const seen = new Set<string>()
    for (const el of Array.from(document.body.querySelectorAll('*'))) {
      const own = Array.from(el.childNodes).some((c) => c.nodeType === Node.TEXT_NODE && c.textContent!.trim().length > 1)
      if (!own) continue
      const r = el.getBoundingClientRect()
      if (r.width < 2 || r.height < 2) continue
      if (el.closest('[disabled], [aria-disabled="true"], [aria-hidden="true"], .sr-only, option, script, style, noscript')) continue
      let hidden = false
      for (let n: Element | null = el; n; n = n.parentElement) {
        const cs = getComputedStyle(n)
        if (cs.visibility === 'hidden' || cs.display === 'none' || Number(cs.opacity) < 1 || cs.clipPath.startsWith('inset(50%')) {
          hidden = true
          break
        }
      }
      if (hidden) continue
      const bg = background(el)
      if (!bg) continue
      const cs = getComputedStyle(el)
      const fg = over(rgba(cs.color), bg)
      const [a, b] = [lum(fg) + 0.05, lum(bg) + 0.05]
      const ratio = Math.max(a, b) / Math.min(a, b)
      const size = parseFloat(cs.fontSize)
      const large = size >= 24 || (size >= 18.66 && Number(cs.fontWeight) >= 700)
      const required = large ? 3 : 4.5
      if (ratio + 0.05 < required) {
        const text = (el.textContent ?? '').trim().replace(/\s+/g, ' ').slice(0, 60)
        const key = `${text}|${cs.color}`
        if (seen.has(key)) continue
        seen.add(key)
        out.push({ text, ratio: Math.round(ratio * 100) / 100, required, fg: cs.color, bg: `rgb(${bg.slice(0, 3).map(Math.round).join(', ')})` })
      }
    }
    return out
  })
}

/** Failures that appear in dark mode but not in light mode on the same page (the light design is unchanged). */
async function newDarkFailures(page: Page, open: (p: Page) => Promise<void>): Promise<Failure[]> {
  await page.evaluate(() => localStorage.setItem('cms-theme', 'light'))
  await open(page)
  await settle(page)
  const light = new Set((await contrastFailures(page)).map((f) => f.text))
  await page.evaluate(() => localStorage.setItem('cms-theme', 'dark'))
  await open(page)
  await settle(page)
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark')
  return (await contrastFailures(page)).filter((f) => !light.has(f.text))
}

const pageBg = (page: Page) => page.evaluate(() => getComputedStyle(document.body).backgroundColor)
const colourScheme = (page: Page) =>
  page.evaluate(() => getComputedStyle(document.documentElement).colorScheme.split(' ').sort().join(' '))

test.describe('theme switcher', () => {
  test.skip(!!SHOTS, 'screenshot run')

  test('the ◐ menu is in the public header, works from the keyboard and applies at once', async ({ page }) => {
    await presetTheme(page, null)
    await page.goto('/')
    const toggle = page.locator('header [data-theme-toggle]:visible')
    await expect(toggle).toHaveCount(1)
    await expect(toggle).toHaveAccessibleName(/^Theme: System default/)

    await toggle.focus()
    await page.keyboard.press('ArrowDown') // opens on the first option
    const menu = page.getByRole('menu', { name: 'Theme' })
    await expect(menu).toBeVisible()
    await expect(menu.getByRole('menuitemradio')).toHaveCount(3)
    await expect(menu.getByRole('menuitemradio', { name: /System default/ })).toHaveAttribute('aria-checked', 'true')
    await page.keyboard.press('ArrowDown') // Light -> Dark
    await page.keyboard.press('Enter')

    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark')
    await expect(menu).toBeHidden()
    await expect(toggle).toBeFocused() // focus returns to the button
    await expect(toggle).toHaveAccessibleName('Theme: Dark')
    expect(await pageBg(page)).toBe(DARK_PAGE_BG)
    expect(await colourScheme(page)).toBe('dark only')
    await expect(page.locator('meta[name="color-scheme"]')).toHaveAttribute('content', 'only dark')
    expect(await page.evaluate(() => localStorage.getItem('cms-theme'))).toBe('dark')

    await toggle.press('Enter')
    await page.getByRole('menuitemradio', { name: 'Light' }).click()
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'light')
    expect(await pageBg(page)).toBe(LIGHT_PAGE_BG)
    await page.keyboard.press('Escape')
  })

  test('the toggle is in the phone header too', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 })
    await page.goto('/')
    await expect(page.locator('header [data-theme-toggle]:visible')).toHaveCount(1)
    const box = await page.locator('header [data-theme-toggle]:visible').boundingBox()
    expect(box!.width).toBeGreaterThanOrEqual(40)
    expect(box!.height).toBeGreaterThanOrEqual(40)
  })

  test('the choice survives a reload and is applied before the first paint', async ({ page }) => {
    // Record the theme at the moment <body> is created, i.e. before anything can be painted.
    await page.addInitScript(() => {
      new MutationObserver((_, obs) => {
        if (document.body) {
          ;(window as unknown as { __themeAtBody: string | null }).__themeAtBody = document.documentElement.getAttribute('data-theme')
          obs.disconnect()
        }
      }).observe(document, { childList: true, subtree: true })
    })
    await page.goto('/')
    await page.evaluate(() => localStorage.setItem('cms-theme', 'dark'))
    for (const url of ['/', `/c/${FIXTURE.conferenceSlug}`, '/login']) {
      await page.goto(url)
      expect(await page.evaluate(() => (window as unknown as { __themeAtBody: string | null }).__themeAtBody), url).toBe('dark')
      expect(await pageBg(page)).not.toBe(LIGHT_PAGE_BG)
    }
  })

  test('"System default" follows the device setting, live', async ({ page }) => {
    await presetTheme(page, null)
    await page.emulateMedia({ colorScheme: 'dark' })
    await page.goto('/')
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark')
    await page.emulateMedia({ colorScheme: 'light' })
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'light')
    // An explicit choice wins over the device.
    await page.evaluate(() => localStorage.setItem('cms-theme', 'light'))
    await page.emulateMedia({ colorScheme: 'dark' })
    await page.reload()
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'light')
    expect(await colourScheme(page)).toBe('light only') // forced dark modes stay off on a light choice
  })

  test('printing always uses the light design', async ({ page }) => {
    await presetTheme(page, 'dark')
    await page.goto(`/c/${FIXTURE.conferenceSlug}`)
    expect(await pageBg(page)).toBe(DARK_PAGE_BG)
    await page.emulateMedia({ media: 'print' })
    expect(await pageBg(page)).toBe(LIGHT_PAGE_BG)
  })

  test('logos sit on a white plate in dark mode and are never recoloured', async ({ page }) => {
    await presetTheme(page, 'dark')
    await page.goto('/')
    const logo = page.locator('header img[src="/logo.png"]').first()
    await expect(logo).toBeVisible()
    expect(await logo.evaluate((img) => getComputedStyle(img.parentElement!).backgroundColor)).toBe('rgb(255, 255, 255)')
    expect(await logo.evaluate((img) => getComputedStyle(img).filter)).toBe('none')
  })

  test('menus, dialogs and the command palette use dark surfaces', async ({ page }) => {
    await presetTheme(page, 'dark')
    await signIn(page, FIXTURE.convenorEmail, 'convenor')
    await page.locator('header [data-theme-toggle]:visible').click()
    const menu = page.getByRole('menu', { name: 'Theme' })
    expect(await menu.evaluate((m) => getComputedStyle(m).backgroundColor)).toBe('rgb(22, 34, 54)')
    await page.keyboard.press('Escape')
    await page.keyboard.press('Control+k')
    const palette = page.getByRole('dialog').first()
    if (await palette.isVisible().catch(() => false)) {
      const bg = await palette.evaluate((d) => {
        for (let n: Element | null = d; n; n = n.parentElement) {
          const c = getComputedStyle(n).backgroundColor
          if (c !== 'rgba(0, 0, 0, 0)') return c
        }
        return ''
      })
      expect(bg).not.toBe('rgb(255, 255, 255)')
    }
  })
})

const PUBLIC_PAGES: [string, string][] = [
  ['home', '/'],
  ['conference', `/c/${FIXTURE.conferenceSlug}`],
  ['login', '/login'],
  ['signup', '/signup'],
  ['conference-login', `/c/${FIXTURE.conferenceSlug}/login`],
  ['verify', '/verify'],
  ['super-admin-login', '/super-admin/login'],
  ['team', '/SYPN'],
]

type Dashboard = { name: string; login: (p: Page) => Promise<void> }
const DASHBOARDS: Dashboard[] = [
  { name: 'super-admin', login: signInAsAdmin },
  { name: 'convenor', login: (p) => signIn(p, FIXTURE.convenorEmail, 'convenor') },
  { name: 'manager', login: (p) => signIn(p, FIXTURE.managerEmail, 'manager') },
  { name: 'author', login: (p) => signIn(p, FIXTURE.authorEmail, 'author') },
  { name: 'reviewer', login: (p) => signIn(p, FIXTURE.reviewerEmail, 'reviewer') },
  { name: 'session-chair', login: (p) => signIn(p, FIXTURE.chairEmail, 'session_chair') },
  { name: 'staff', login: (p) => signIn(p, FIXTURE.staffEmail, 'staff') },
]

test.describe('contrast in dark mode', () => {
  test.skip(!!SHOTS, 'screenshot run')

  for (const [name, url] of PUBLIC_PAGES) {
    test(`public page "${name}" has no dark-only contrast failures`, async ({ page }) => {
      await page.goto('/')
      const failures = await newDarkFailures(page, async (p) => {
        await p.goto(url)
      })
      expect(failures, JSON.stringify(failures, null, 1)).toEqual([])
    })
  }

  for (const d of DASHBOARDS) {
    test(`${d.name} dashboard has no dark-only contrast failures, on desktop and phone`, async ({ page }) => {
      await d.login(page)
      const home = page.url()
      const reopen = async (p: Page) => {
        await p.goto(home)
      }
      const desktop = await newDarkFailures(page, reopen)
      expect(desktop, JSON.stringify(desktop, null, 1)).toEqual([])
      await page.setViewportSize({ width: 390, height: 844 })
      const phone = await newDarkFailures(page, reopen)
      expect(phone, JSON.stringify(phone, null, 1)).toEqual([])
      await expect(page.locator('header [data-theme-toggle]:visible')).toHaveCount(1)
    })
  }
})

test.describe('screenshots', () => {
  test.skip(!SHOTS, 'set DARK_MODE_SHOTS to capture')
  test.setTimeout(240_000)

  const SIZES = [
    ['desktop', { width: 1366, height: 900 }],
    ['tablet', { width: 820, height: 1180 }],
    ['phone', { width: 390, height: 844 }],
  ] as const
  const themes = LIGHT_ONLY ? (['light'] as const) : (['light', 'dark'] as const)

  async function capture(page: Page, name: string, open: (p: Page) => Promise<void>) {
    const dir = path.resolve(SHOTS!)
    mkdirSync(dir, { recursive: true })
    for (const [size, viewport] of SIZES) {
      await page.setViewportSize(viewport)
      for (const theme of themes) {
        await page.evaluate((t) => localStorage.setItem('cms-theme', t), theme)
        await open(page)
        await settle(page)
        await page.screenshot({ path: path.join(dir, `${name}--${size}--${theme}.png`), animations: 'disabled', caret: 'hide' })
      }
    }
  }

  for (const [name, url] of PUBLIC_PAGES) {
    test(`capture ${name}`, async ({ page }) => {
      await page.goto('/')
      await capture(page, name, async (p) => {
        await p.goto(url)
      })
    })
  }

  for (const d of DASHBOARDS) {
    test(`capture ${d.name} dashboard`, async ({ page }) => {
      await d.login(page)
      const home = page.url()
      await capture(page, `dashboard-${d.name}`, async (p) => {
        await p.goto(home)
      })
    })
  }
})
