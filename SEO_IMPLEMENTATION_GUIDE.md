# SEO implementation guide

Date 2026-12-23, branch `conference-features` (commits f78f79d, 3eacecb, 8d07f1c and the documentation commit).
No new dependency, no new service, no change to the React/PHP/nginx architecture or the database schema.

## 1. How a page reaches a crawler

```
browser / crawler ──► nginx gateway (site.conf)
                        ├─ /assets/*, /logo.png, /og-image.png, /images/*  → built file (unchanged)
                        ├─ /api/*, /files/*                                 → PHP (unchanged; + X-Robots-Tag: noindex on /api)
                        ├─ /robots.txt, /sitemap.xml                        → PHP (SeoRoutes)
                        └─ any other address (was: index.html, always 200)  → PHP (SeoRoutes::page)
                                                                               │ PHP unreachable → index.html, 503, noindex
PHP SeoRoutes::page
  1. classify the address (SeoRouteTable): index / conference / private / redirect / not found
  2. conference: one indexed lookup (SeoData), same visibility rule as the public API
  3. fill the built index.html: the block between <!--seo:start--> and <!--seo:end--> becomes the page's own tags,
     <!--seo:body--> becomes a <noscript> summary; status 200 / 301 / 404 / 503
  4. behind the gateway (FastCGI parameter CMS_SSI_ASSETS=1): the page's <script>/<link> asset tags are replaced by
     <!--# include virtual="/_shell-assets.html" -->, which nginx (ssi on, @page only) fills from its own copy made at
     build time — so the page always names assets that this gateway serves, even when the gateway and the PHP copies
     run different releases for the minute of a rolling update (scalable.ps1 Switch-Version updates the gateway last)
React starts → SeoRouteManager leaves the server's tags alone on the first page; from the first client-side
navigation on, every managed tag is reset for the new address, and pages refine them (usePageMeta).
```

Why this approach (evidence, SEO_AUDIT_REPORT.md §3): before, every address returned the same index.html with HTTP 200,
so conference pages carried the home page's title and an image URL on the retired Vercel domain, unknown conferences
were soft 404s, and link-preview crawlers (which do not run JavaScript) saw no conference information. Google renders
JavaScript, but Facebook, LinkedIn, WhatsApp, X, Slack and Teams do not. Server-filled head tags fix all three with
~10 ms per HTML document (measured: median 12.3 ms vs 2.4 ms for the static file) and no Node service, prerender step
or framework change. Visitors and crawlers receive the same HTML and the same app.

## 2. Files

| File | Role |
|---|---|
| `backend-php/app/Modules/Seo/SeoRoutes.php` | `/robots.txt`, `/sitemap.xml`, page answers; page security headers (the values nginx used to add) |
| `SeoRouteTable.php` | classification of every App.tsx route, titles/descriptions of static pages, redirects, `safeLocation()` (no off-site redirect) |
| `SeoHead.php` | head tags, JSON-LD (`Event`, `WebPage`, `WebSite`, `Organization`), plain-text descriptions, escaping |
| `SeoData.php` | conference facts and sitemap list (lean SELECTs; cached with `SharedCache` when `PUBLIC_CACHE_SECONDS` > 0) |
| `SeoShell.php` | reads the built `index.html` (once per worker, again only if it changes) and fills the markers |
| `Sitemap.php` | sitemaps.org 0.9 writer, W3C dates |
| `SeoConfig.php` | `APP_URL` base, indexing switch, excluded slugs, shell location |
| `backend-php/docker/site.conf` | `try_files $uri @page`; `@shell` fallback (503); `X-Robots-Tag: noindex` on `/api`; gzip for XML/text |
| `index.html` | the markers and plain defaults (used only when the file is served directly) |
| `Dockerfile` (web stage) | writes `dist/_shell-assets.html` (the built asset tags; the build fails if none are found); `location = /_shell-assets.html` is `internal` |
| `src/lib/seo.ts` | `SeoRouteManager`, `usePageMeta`, `applyPageMeta`, `absoluteUrl` |
| `src/lib/seoRoutes.ts` | client copy of the route table |
| `src/lib/prefetch.ts` | conference chunk and data start together on a direct landing (performance) |
| Tests | `backend-php/tests/Feature/SeoTest.php`, `src/lib/seoRoutes.test.ts`, `e2e/seo.spec.ts` |

Removed: per-page `document.title` effects whose clean-up restored the *previous* title after the next page had set its
own (React runs passive clean-ups after the next page's layout effects), the home page's body JSON-LD (it called every
listed conference "offline" and "scheduled" without data for either), duplicate robots tags (`lib/noindex.ts`, the
verification and admin sign-in pages), `public/robots.txt` and the unused `SITE.seo` copy.

## 3. Settings

| Variable | Default | Effect |
|---|---|---|
| `APP_URL` | (required) | the only source of absolute URLs (canonical, og:url, og:image, sitemap, robots `Sitemap:`). The request's `Host` and `X-Forwarded-*` headers are never used |
| `SEO_INDEXING` | `false` | `true` only on the approved public server. Effective only if `NODE_ENV=production` **and** `APP_URL` is `https://` with a public host name (`SeoConfig::isPublicHttpsUrl`) |
| `SEO_EXCLUDE_SLUGS` | empty | comma list of published conferences to keep out of search and the sitemap (noindex) |
| `PUBLIC_CACHE_SECONDS` | `0` | existing setting; also caches SEO lookups and the sitemap list in Redis for this many seconds |
| `SEO_SHELL_FILE` | `/var/www/web/index.html` | location of the built page (tests and development only) |

Both SEO variables are passed to every PHP container in `deploy/scalable/compose.yaml`; the production template
(`deploy/production/production.env.example`) has `SEO_INDEXING=false`.

## 4. Indexing policy

| Copy | robots.txt | Pages | sitemap.xml |
|---|---|---|---|
| Operational copy (localhost:8080), test copy, lab, development | `Disallow: /` | `noindex, nofollow` meta + `X-Robots-Tag` on every page | 404 |
| Public production with `SEO_INDEXING=true` | `Allow: /`, Disallow machine and token paths, `Sitemap:` | public pages `index, follow, max-image-preview:large`; private pages noindex | 200, published conferences + 4 static pages |

robots.txt is not access control. Private data stays private because the pages require sign-in and the API enforces
permissions (unchanged). noindex is used where a crawler must be able to read it (certificate verification, sign-in
pages); `Disallow` only for machine endpoints and token-bearing links that must never be fetched.

## 5. Metadata rules

- Title: static pages from the table (≤ 65 characters, tested); conferences `<name> | Conference Details`; private pages
  `<page> | Conference Management System`. One `<title>` per page.
- Description: tagline or theme, dates, venue/city/country, then the start of the description, as plain text (Markdown
  and HTML removed), ≤ 160 characters, cut at a word.
- Canonical: `APP_URL` + path, never the query string (tracking parameters do not create duplicates). None on
  private pages; public pages keep it on every copy (on a non-production copy the page is noindex as a whole).
- Open Graph / X: type, site name, title, description, URL, image (conference banner, else `/og-image.png` 1200×630),
  image alt; `summary_large_image`.
- JSON-LD: home = `WebSite` + `Organization`; conference = `WebPage` + `Event` with name, URL, dates, offline attendance,
  `Place`/`PostalAddress` from the stored venue, address, city and country, banner image, organisers (supporters with
  tier "organizer", website only if `http(s)`), keynote speakers as performers. No Event without a physical location
  (none is invented; the system stores no online location). No price, rating, availability or status claims.
  Structured data never guarantees rich results.
- Language: `<html lang="en">` (all content is English); no `hreflang` (no translated pages exist).

## 6. Adding a public page

1. Add the route in `src/App.tsx`.
2. Add it to `SeoRouteTable::PAGES` (title, description) **and** `INDEXABLE_PAGES` in `src/lib/seoRoutes.ts` with the
   same text; the parity test fails otherwise. A private page goes in the private lists of both files.
3. The sitemap picks up `PAGES` automatically.
4. Run `npx vitest run src/lib/seoRoutes.test.ts` and `php vendor/bin/phpunit --filter SeoTest`.

A page whose content comes from the database (like `/c/<slug>`) needs a case in `SeoRoutes::page` that looks it up with
the same visibility rule as its public API route and answers 404 when it is not public.

## 7. Security properties (tested)

- Every convenor-written value is escaped for its context (`htmlspecialchars` in attributes/text; JSON with `<`,
  `>`, `&`, `'`, `"` in JSON-LD). A conference named `</title><script>…` produces no markup.
- No query string, token or request header is echoed into the head; redirects are built only from the route table or
  the stored slug, and `safeLocation()` refuses anything that is not a same-site path.
- Pages set no cookies and read no session: the HTML is identical for every visitor and safe for shared caches, while
  `Cache-Control: no-cache` keeps browsers revalidating. PHP sends an ETag, but nginx drops it when it processes the SSI
  include, so through the gateway a page is re-sent in full (about 1.3 kB gzip) rather than answered with 304.
- SSI is enabled only for page answers, and PHP HTML-escapes every value it writes, so `<!--#` can only come from the
  built shell (tested with a conference named `<!--# echo var="http_cookie" -->`).
- The sitemap and page lookups read only public conference columns; drafts, deleted conferences, non-public speakers and
  announcements not addressed to "all" never appear. The sitemap is capped at 50,000 URLs, is rate-limited like the
  other machine endpoints and answers 503 (never a partial list) if the database is unavailable.

## 8. Analytics (prepared, off)

No analytics code was added. If the owner later approves analytics, the recommended option is a cookieless,
self-hostable tool (for example Plausible or Umami) loaded only when an `ANALYTICS_*` setting is present, recording
paths without query strings (tokens) and never on `/verify/*`, `/reset-password`, `/invitations/*`, dashboards or API
calls. Google Analytics 4 is possible but needs a consent banner under GDPR-style rules. Search Console needs no script
(DNS verification). See SEO_PRODUCTION_CHECKLIST.md.
