import { expect, test, type Page } from '@playwright/test'

// Search-engine metadata (2026-12-23, SEO_TEST_REPORT.md). Server checks need the PHP page handling (the Docker
// gateway, or nginx in front of PHP); under the lab's plain Vite preview they are skipped with that reason and only
// the client-navigation checks run. Uses only the e2e seed; creates no data. Never run against the working database
// (requireIsolatedSite).

const SLUG = 'e2e-conf'

async function serverHeads(page: Page): Promise<boolean> {
  return (await page.request.get('/no-such-page-seo-check')).status() === 404
}

async function conferenceName(page: Page): Promise<string> {
  const res = await page.request.get(`/api/conferences/${SLUG}`)
  expect(res.status()).toBe(200)
  return ((await res.json()) as { conference: { name: string } }).conference.name
}

/** Every managed head tag, read from the live DOM. */
async function head(page: Page) {
  return page.evaluate(() => {
    const all = (sel: string) => Array.from(document.head.querySelectorAll(sel))
    const content = (sel: string) => all(sel).map((e) => e.getAttribute('content') ?? e.getAttribute('href'))
    return {
      title: document.title,
      titles: all('title').length,
      description: content('meta[name="description"]'),
      robots: content('meta[name="robots"]'),
      canonical: content('link[rel="canonical"]'),
      ogUrl: content('meta[property="og:url"]'),
      ogTitle: content('meta[property="og:title"]'),
      jsonLd: all('script[type="application/ld+json"]').map((e) => JSON.parse(e.textContent ?? 'null') as unknown),
      lang: document.documentElement.lang,
    }
  })
}

test.describe('initial HTML (what crawlers and link previews receive before any script runs)', () => {
  test.beforeEach(async ({ page }) => {
    test.skip(!(await serverHeads(page)), 'needs PHP page handling (Docker gateway); the Vite preview serves index.html for every address')
  })

  test('a published conference has its own title, description, canonical, Open Graph and structured data', async ({ page }) => {
    const name = await conferenceName(page)
    const res = await page.request.get(`/c/${SLUG}?utm_source=newsletter`)
    expect(res.status()).toBe(200)
    const html = await res.text()
    const escaped = name.replaceAll('&', '&amp;').replaceAll('"', '&quot;').replaceAll('<', '&lt;').replaceAll('>', '&gt;')
    expect(html).toContain(`<title data-seo="1">${escaped} | Conference Details</title>`)
    expect(html).toMatch(new RegExp(`<link rel="canonical" href="https?://[^"]+/c/${SLUG}" data-seo="1" />`))
    expect(html).not.toContain('utm_source')
    expect(html).toMatch(/<meta property="og:image" content="https?:\/\/[^"]+" data-seo="1" \/>/)
    expect(html).toContain('<meta name="twitter:card"')
    const ld = /<script type="application\/ld\+json" data-seo="1">(.*?)<\/script>/s.exec(html)
    expect(ld).not.toBeNull()
    const graph = (JSON.parse(ld![1]!) as { '@graph': Array<{ '@type': string; name?: string }> })['@graph']
    expect(graph[0]).toMatchObject({ '@type': 'WebPage', name })
    expect(html).toContain('<html lang="en">')
    expect(html).toContain('<noscript data-seo="1"><main><h1>')
  })

  test('unknown pages and conferences are real 404s; old addresses move permanently', async ({ page }) => {
    expect((await page.request.get('/no-such-page')).status()).toBe(404)
    const missing = await page.request.get('/c/no-such-conference-2099')
    expect(missing.status()).toBe(404)
    expect(missing.headers()['x-robots-tag']).toContain('noindex')
    const moved = await page.request.get('/author?tab=x', { maxRedirects: 0 })
    expect(moved.status()).toBe(301)
    expect(moved.headers()['location']).toBe('/portal/author?tab=x')
    const upper = await page.request.get(`/c/${SLUG.toUpperCase()}`, { maxRedirects: 0 })
    expect(upper.status()).toBe(301)
    expect(upper.headers()['location']).toBe(`/c/${SLUG}`)
  })

  test('private pages and tokens are never indexable; a test copy blocks crawling', async ({ page }) => {
    for (const path of ['/login', '/portal/author', '/verify/AbCdEfGhIjKlMnOp1234', '/reset-password?token=synthetic-token']) {
      const res = await page.request.get(path)
      expect(res.status(), path).toBe(200)
      expect(res.headers()['x-robots-tag'], path).toBe('noindex, nofollow')
      const html = await res.text()
      expect(html, path).not.toContain('rel="canonical"')
      expect(html, path).not.toContain('synthetic-token')
      expect(html, path).not.toContain('AbCdEfGhIjKlMnOp1234')
    }
    const robots = await (await page.request.get('/robots.txt')).text()
    expect(robots).toContain('Disallow: /\n') // never production here
    expect((await page.request.get('/sitemap.xml')).status()).toBe(404)
  })
})

test.describe('metadata during client-side navigation', () => {
  test('each page replaces the previous page’s tags; nothing leaks', async ({ page }) => {
    const name = await conferenceName(page)
    const server = await serverHeads(page)

    await page.goto('/')
    await expect(page).toHaveTitle('Conference Management System | Academic Conferences')
    let h = await head(page)
    expect(h.titles).toBe(1)
    expect(h.robots).toHaveLength(1)
    if (server) expect(h.jsonLd).toHaveLength(1) // WebSite + Organization from the server

    // Client-side navigation to the conference (a real <a href>, as crawlers follow it).
    const card = page.locator(`main a[href="/c/${SLUG}"]`).first()
    await card.scrollIntoViewIfNeeded()
    await card.click()
    await expect(page).toHaveURL(new RegExp(`/c/${SLUG}$`))
    await expect(page).toHaveTitle(`${name} | Conference Details`)
    h = await head(page)
    expect(h.canonical).toHaveLength(1)
    expect(h.canonical[0]).toMatch(new RegExp(`/c/${SLUG}$`))
    expect(h.ogUrl).toEqual(h.canonical)
    expect(h.ogTitle).toEqual([`${name} | Conference Details`])
    expect(h.description).toHaveLength(1)
    expect(h.description[0]).not.toContain('Discover academic conferences')
    expect(h.jsonLd).toHaveLength(0) // the home page's structured data is gone
    expect(h.robots).toHaveLength(1)

    // Back to home (popstate) and on to the privacy policy and a private page.
    await page.goBack()
    await expect(page).toHaveTitle('Conference Management System | Academic Conferences')
    h = await head(page)
    expect(h.canonical[0]).toMatch(/\/$/)
    expect(h.description[0]).toContain('Discover academic conferences')

    await page.locator('a[href="/privacy"]').first().click()
    await expect(page).toHaveTitle('Privacy policy | Conference Management System')
    expect((await head(page)).canonical[0]).toMatch(/\/privacy$/)

    await page.locator('a[href="/login"]').first().click()
    await expect(page).toHaveURL(/\/login/)
    await expect(page).toHaveTitle('Sign in | Conference Management System')
    h = await head(page)
    expect(h.robots).toEqual(['noindex, nofollow'])
    expect(h.canonical).toHaveLength(0)
    expect(h.ogUrl).toHaveLength(0)
    expect(h.lang).toBe('en')
  })

  test('a missing conference says so and is not indexable', async ({ page }) => {
    await page.goto('/c/no-such-conference-2099')
    await expect(page).toHaveTitle('Conference not found | Conference Management System')
    const h = await head(page)
    expect(h.robots).toEqual(['noindex, nofollow'])
    expect(h.canonical).toHaveLength(0)
  })

  test('the first page keeps the server’s tags after the app starts (same for crawlers that render)', async ({ page }) => {
    test.skip(!(await serverHeads(page)), 'needs PHP page handling')
    const raw = await (await page.request.get(`/c/${SLUG}`)).text()
    const serverDescription = /<meta name="description" content="([^"]*)"/.exec(raw)![1]!
    await page.goto(`/c/${SLUG}`)
    await expect(page.locator('main, #root').first()).toBeVisible()
    await page.waitForLoadState('networkidle')
    const h = await head(page)
    const decode = (s: string) => s.replaceAll('&quot;', '"').replaceAll('&lt;', '<').replaceAll('&gt;', '>').replaceAll('&#039;', "'").replaceAll('&apos;', "'").replaceAll('&amp;', '&')
    expect(h.description).toEqual([decode(serverDescription)])
    expect(h.jsonLd).toHaveLength(1)
    expect(h.titles).toBe(1)
  })
})
