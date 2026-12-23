import { useEffect, useLayoutEffect, useRef } from 'react'
import { useLocation } from 'react-router-dom'
import { classifyRoute, INDEX, NOINDEX, SITE_NAME } from './seoRoutes'

/**
 * Page metadata (title, description, canonical address, robots, Open Graph, X/Twitter) during client-side navigation.
 *
 * The first page load comes from the server with the right tags already (backend-php/app/Modules/Seo); those are
 * left exactly as they are, so search engines see the same tags before and after the app starts. From the first
 * navigation on, <SeoRouteManager> resets every managed tag for the new address (nothing from the previous page
 * survives) and a page may refine them with usePageMeta() once its data has loaded.
 *
 * robots meta is tidiness only, never access control: private pages are protected by sign-in and the API.
 */
export type PageMeta = {
  title: string
  description?: string | null
  /** Path of the canonical address (no query string); omitted for pages that must not be indexed. */
  canonicalPath?: string | null
  noindex?: boolean
  /** Absolute or site-relative image for link previews. */
  image?: string | null
  imageAlt?: string | null
}

const SEO_ATTR = 'data-seo'

function readServerState() {
  if (typeof document === 'undefined') return { serverPath: null as string | null, base: '', indexing: false }
  const canonical = document.head.querySelector<HTMLLinkElement>(`link[rel="canonical"][${SEO_ATTR}]`)
  const robots = document.head.querySelector<HTMLMetaElement>(`meta[name="robots"][${SEO_ATTR}]`)
  const hasServerTags = document.head.querySelector(`[${SEO_ATTR}]`) !== null
  let base = window.location.origin
  if (canonical) {
    try {
      base = new URL(canonical.href).origin // APP_URL, from the server's configuration
    } catch {
      /* keep the page's own origin */
    }
  }
  return {
    serverPath: hasServerTags ? window.location.pathname : null,
    base,
    // The server only says "index" on a production copy that is open to search engines.
    indexing: (robots?.content ?? '').startsWith('index'),
  }
}

const server = readServerState()
let navigated = false

/** Absolute public address for a site path, from the server's configured public URL. */
export function absoluteUrl(path: string): string {
  if (/^https?:\/\//i.test(path)) return path
  return `${server.base}${path.startsWith('/') ? path : `/${path}`}`
}

function upsert(selector: string, create: () => HTMLElement, attr: string, value: string) {
  let el = document.head.querySelector<HTMLElement>(selector)
  if (!el) {
    el = create()
    el.setAttribute(SEO_ATTR, '1')
    document.head.appendChild(el)
  }
  el.setAttribute(attr, value)
}

function meta(attr: 'name' | 'property', key: string, value: string | null | undefined) {
  const selector = `meta[${attr}="${key}"]`
  if (value === null || value === undefined || value === '') {
    document.head.querySelectorAll(selector).forEach((el) => el.remove())
    return
  }
  upsert(
    selector,
    () => {
      const m = document.createElement('meta')
      m.setAttribute(attr, key)
      return m
    },
    'content',
    value,
  )
}

/** Replaces every managed tag. Anything the previous page set is removed or overwritten. */
export function applyPageMeta(m: PageMeta) {
  const canonical = !m.noindex && m.canonicalPath ? absoluteUrl(m.canonicalPath) : null
  const description = m.description?.trim() || null
  const image = canonical ? absoluteUrl(m.image || '/og-image.png') : null
  document.title = m.title
  meta('name', 'description', description)
  meta('name', 'robots', m.noindex || !server.indexing ? NOINDEX : INDEX)
  if (canonical) {
    upsert(
      'link[rel="canonical"]',
      () => {
        const l = document.createElement('link')
        l.setAttribute('rel', 'canonical')
        return l
      },
      'href',
      canonical,
    )
  } else {
    document.head.querySelectorAll('link[rel="canonical"]').forEach((el) => el.remove())
  }
  meta('property', 'og:type', canonical ? 'website' : null)
  meta('property', 'og:site_name', canonical ? SITE_NAME : null)
  meta('property', 'og:title', canonical ? m.title : null)
  meta('property', 'og:description', canonical ? description : null)
  meta('property', 'og:url', canonical)
  meta('property', 'og:image', image)
  meta('property', 'og:image:alt', image ? m.imageAlt || m.title : null)
  meta('property', 'og:image:width', null)
  meta('property', 'og:image:height', null)
  meta('name', 'twitter:card', canonical ? 'summary_large_image' : null)
  meta('name', 'twitter:title', canonical ? m.title : null)
  meta('name', 'twitter:description', canonical ? description : null)
  meta('name', 'twitter:image', image)
  meta('name', 'twitter:image:alt', image ? m.imageAlt || m.title : null)
}

/** Default metadata for an address, before the page has loaded anything. */
export function routeDefaults(pathname: string): PageMeta {
  const route = classifyRoute(pathname)
  switch (route.kind) {
    case 'index':
      return { title: route.title, description: route.description, canonicalPath: route.path }
    case 'conference':
      // Until the conference has loaded: no canonical, so nothing half-known is presented as final.
      return { title: SITE_NAME, noindex: true }
    case 'private':
      return { title: `${route.title} | ${SITE_NAME}`, noindex: true }
    default:
      return { title: `Page not found | ${SITE_NAME}`, noindex: true }
  }
}

/** Mounted once inside the router. Layout effects run before every page's own effects. */
export function SeoRouteManager() {
  const { pathname } = useLocation()
  const first = useRef(true)
  useLayoutEffect(() => {
    if (first.current) {
      first.current = false
      if (server.serverPath === pathname) return // the server's tags for this exact address are already right
    } else {
      navigated = true
      // Structured data describes the page the server rendered; it must not stay for the next one.
      document.head.querySelectorAll(`script[type="application/ld+json"][${SEO_ATTR}]`).forEach((el) => el.remove())
      document.querySelectorAll(`noscript[${SEO_ATTR}]`).forEach((el) => el.remove())
    }
    applyPageMeta(routeDefaults(pathname))
  }, [pathname])
  return null
}

/**
 * Refines the current page's metadata (for example once its conference has loaded). Pass null while loading.
 * Skipped on the server-rendered first load, whose tags already describe this address.
 */
export function usePageMeta(m: PageMeta | null) {
  const { pathname } = useLocation()
  const key = m ? JSON.stringify(m) : null
  useEffect(() => {
    if (!m) return
    if (!navigated && server.serverPath === pathname) return
    applyPageMeta(m)
    // eslint-disable-next-line react-hooks/exhaustive-deps -- key is the serialised value of m
  }, [key, pathname])
}
