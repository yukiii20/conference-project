import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'
import { classifyRoute, INDEXABLE_PAGES } from './seoRoutes'
import { routeDefaults } from './seo'

const root = new URL('../../', import.meta.url)
const appSource = readFileSync(new URL('src/App.tsx', root), 'utf8')
const phpTable = readFileSync(new URL('backend-php/app/Modules/Seo/SeoRouteTable.php', root), 'utf8')

/** A concrete address for each `<Route path=...>` in App.tsx (parameters and splats filled in). */
function appPaths(): string[] {
  const paths = [...appSource.matchAll(/path=\s*"([^"]+)"/g)].map((m) => m[1]!).filter((p) => p !== '*')
  return paths.map((p) => p.replace(/:[A-Za-z]+/g, 'x1').replace(/\/\*$/, '/section'))
}

describe('every App.tsx route is classified for search engines', () => {
  it('finds the routes', () => {
    expect(appPaths().length).toBeGreaterThan(25)
  })

  it.each(appPaths())('%s is not treated as an unknown page', (path) => {
    expect(classifyRoute(path).kind).not.toBe('notfound')
  })
})

describe('classifyRoute', () => {
  it('indexes only the public pages and conferences', () => {
    expect(classifyRoute('/').kind).toBe('index')
    expect(classifyRoute('/privacy').kind).toBe('index')
    expect(classifyRoute('/c/ai-summit-2027')).toEqual({ kind: 'conference', path: '/c/ai-summit-2027', slug: 'ai-summit-2027' })
  })

  it.each([
    '/login', '/signup', '/forgot-password', '/reset-password', '/verify-email', '/invitations/accept', '/set-password',
    '/change-password', '/profile', '/super-admin', '/super-admin/login', '/super-admin/view-as/abc/overview',
    '/convenor/submissions', '/manager/x', '/portal/author', '/moderate/a/b', '/display/a/b', '/timer/a/b',
    '/verify', '/verify/AbCdEfGh12345678', '/c/conf/ticket', '/c/conf/login', '/c/conf/reset-password',
  ])('%s is private (never indexed)', (path) => {
    expect(classifyRoute(path).kind).toBe('private')
    expect(routeDefaults(path).noindex).toBe(true)
    expect(routeDefaults(path).canonicalPath).toBeUndefined()
  })

  it('treats unknown addresses as not found', () => {
    expect(classifyRoute('/does-not-exist').kind).toBe('notfound')
    expect(classifyRoute('/c/a/b/c').kind).toBe('notfound')
    expect(routeDefaults('/nope')).toEqual({ title: 'Page not found | Conference Management System', noindex: true })
  })

  it('gives a loading conference no canonical address yet', () => {
    expect(routeDefaults('/c/x')).toEqual({ title: 'Conference Management System', noindex: true })
  })

  it('maps case and trailing-slash variants to the one canonical path', () => {
    expect(routeDefaults('/PRIVACY/').canonicalPath).toBe('/privacy')
    expect(routeDefaults('/sypn').canonicalPath).toBe('/SYPN')
  })
})

describe('client and server tables agree', () => {
  it('has the same indexable pages, titles and descriptions as SeoRouteTable.php', () => {
    const block = /public const PAGES = \[(.*?)\n {4}\];/s.exec(phpTable)![1]!
    const constants: Record<string, string> = {
      'self::HOME_TITLE': /HOME_TITLE = '([^']+)'/.exec(phpTable)![1]!,
      'self::HOME_DESCRIPTION': /HOME_DESCRIPTION = '([^']+)'/.exec(phpTable)![1]!,
    }
    const value = (v: string) => (v.startsWith("'") ? v.slice(1, -1) : constants[v]!)
    const php: Record<string, { title: string; description: string }> = {}
    for (const m of block.matchAll(/'([^']+)' => \[((?:'[^']*'|self::\w+)), ((?:'[^']*'|self::\w+))\]/g)) {
      php[m[1]!] = { title: value(m[2]!), description: value(m[3]!) }
    }
    expect(php).toEqual(INDEXABLE_PAGES)
  })

  it('has the same private routes as SeoRouteTable.php', () => {
    const exact = [...(/PRIVATE_EXACT = \[(.*?)\];/s.exec(phpTable)![1]!).matchAll(/'([^']+)' =>/g)].map((m) => m[1]!)
    for (const path of exact) expect(classifyRoute(path).kind).toBe('private')
  })

  it('titles fit in search results (at most 65 characters for static pages)', () => {
    for (const { title, description } of Object.values(INDEXABLE_PAGES)) {
      expect(title.length).toBeLessThanOrEqual(65)
      expect(description.length).toBeGreaterThanOrEqual(50)
      expect(description.length).toBeLessThanOrEqual(200)
    }
  })
})
