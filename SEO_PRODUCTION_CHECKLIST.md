# SEO production checklist

For the day the system runs on a real public HTTPS domain (PUBLIC_DEPLOYMENT_PLAN.md). **Nothing here has been done**:
each step needs the owner's approval. Updated 2026-12-23 (final candidate; verified there: indexing off everywhere,
and `SEO_INDEXING=true` has no effect without a public HTTPS `APP_URL`).

**Gates, in this order:**
1. Public HTTPS hosting works (PUBLIC_HOSTING_CHECKLIST.md A–G).
2. Privacy verification is complete (§A below, PRIVACY_NOTICE_DRAFT.md, no synthetic data).
3. UAT is signed off (UAT_SIGNOFF_FORM.md).
4. The owner approves "public indexing".

Until then `SEO_INDEXING=false` stays in production.env. Analytics stay off unless the owner approves them (§F).
`APP_URL` is not set by hand on the server: `SITE=<host>` in production.env makes `APP_URL` and `CLIENT_ORIGIN`
`https://<host>` (compose.production.yaml). Do not activate indexing on localhost, the operational copy, the test copy or the
old Vercel/Render deployment (that one is on `main` and stays unchanged).

## A. Before switching indexing on

- [ ] Domain chosen; decide **one** host name (recommended: the bare domain, e.g. `https://conference.example.org`) and
      redirect the other (`www.`) to it permanently in Caddy (`redir https://{labels.1}.{labels.0}{uri} permanent` or
      an explicit site block). One hop only.
- [ ] Valid certificate (Caddy obtains it automatically); `http://` → `https://` is Caddy's default (301/308). Check:
      `curl -sI http://<domain>/` → one redirect to `https://<domain>/`.
- [ ] `production.env`: `SITE=<domain>` (so `APP_URL` and `CLIENT_ORIGIN` become `https://<domain>`), then the
      production configuration check passes (`cms.sh health`).
- [ ] Content accuracy: every **published** conference has its real name, dates, venue/city/country, organiser
      (supporter tier "organizer"), description and banner. Unfinished conferences stay in **draft** (draft = not
      public, 404, not in the sitemap). Demonstration or test conferences: either delete, keep as draft, or list them in
      `SEO_EXCLUDE_SLUGS`.
- [ ] No synthetic data on the public server (`@example.com` accounts, `e2e-conf`, `feat-*`, `seo-*` fixtures).
- [ ] Privacy policy and terms reviewed by someone qualified (the source carries a "not reviewed by a lawyer" notice);
      decide whether `/SYPN` (team names) should be indexable — if not, move it to the private list in both route tables.
- [ ] Do not change published conference slugs after launch: no slug history exists, so old links would 404 (a
      redirect table would need an approved schema change).

## B. Switch on

1. `SEO_INDEXING=true` in `production.env` (approval: "public indexing").
2. `cms.sh` update/restart of app, worker, scheduler (the setting is read per request; a restart applies the new
   environment).
3. Verify from outside (any machine):
   ```bash
   curl -s https://<domain>/robots.txt          # Allow: / ... Sitemap: https://<domain>/sitemap.xml
   curl -s https://<domain>/sitemap.xml | head  # only https://<domain>/... URLs, no localhost
   curl -sI https://<domain>/ | grep -i x-robots-tag            # (nothing) on public pages
   curl -s https://<domain>/ | grep -o '<meta name="robots"[^>]*>'   # index, follow, max-image-preview:large
   curl -s https://<domain>/c/<a-published-slug> | grep -o '<link rel="canonical"[^>]*>'   # https://<domain>/c/<slug>, no query string
   curl -s -o /dev/null -w '%{http_code} %{redirect_url}\n' 'https://<domain>/C/<A-PUBLISHED-SLUG>/'   # 301 to the canonical address
   curl -s https://<domain>/ | grep -c 'application/ld+json'                     # 1 or more (WebSite, Organization)
   curl -s https://<domain>/c/<a-published-slug> | grep -o '"@type":"[A-Za-z]*"' | sort -u   # WebPage; Event when venue and dates are real
   curl -sI https://<domain>/login | grep -i x-robots-tag       # noindex, nofollow
   curl -sI https://<domain>/verify/AbCdEfGhIjKlMnOp1234 | grep -i x-robots-tag   # noindex, nofollow
   curl -s -o /dev/null -w '%{http_code}\n' https://<domain>/c/does-not-exist    # 404
   curl -s -H 'Host: evil.example' https://<domain>/ | grep -c evil.example      # 0
   ```
4. Validate the XML: `xmllint --noout sitemap.xml` (or the Search Console sitemap report).

## C. Google Search Console (owner's Google account)

1. Add a **Domain property** for `<domain>`; verify with the TXT record Google shows (DNS change: owner approval). DNS
   verification needs no file or script on the site.
2. Sitemaps → submit `https://<domain>/sitemap.xml`.
3. URL Inspection → inspect `/` and one conference page → "Test live URL" → check the **rendered HTML** and the
   screenshot show the conference content (the page needs JavaScript; Google renders it) and that "Indexing allowed".
4. Inspect `/verify/<a real ID>` and `/login`: expect "Excluded by noindex".
5. Rich results: run the Rich Results Test on a conference page (Event). Fix warnings only with real data (never invent
   prices, performers or images). Structured data does not guarantee rich results.
6. Watch: Pages (indexing) report, Core Web Vitals report (needs real traffic; field data), HTTPS, Security issues,
   Manual actions, Performance (queries, clicks). Check weekly for the first month.
7. Optional: Bing Webmaster Tools → import from Search Console (same sitemap).

## D. Link previews

After launch, with **public** URLs only (never localhost or private pages):

- Facebook / Messenger / WhatsApp: Meta Sharing Debugger → scrape `/` and a conference page (title, description, banner
  or the fallback `og-image.png`).
- LinkedIn: Post Inspector.
- X: compose a post (the card validator was retired); `summary_large_image`.
- Slack/Teams/Telegram/Discord read the same Open Graph tags.
- Banners: recommend 1200×630 or larger, under 5 MB, JPEG/PNG/WebP; the platform's fallback is used otherwise.

## E. Monitoring after launch

- Core Web Vitals from real users: Search Console CWV report (CrUX). Optional own measurement needs analytics approval
  (below). The lab figures in SEO_TEST_REPORT.md are not field data.
- Broken links: monthly crawl of the public site, e.g. `npx linkinator https://<domain> --recurse` from a developer
  machine (not on the server), or Search Console "Not found (404)".
- Uptime: `/api/health` and `/` from an external monitor; the existing Prometheus alerts cover the stack.
- Sitemap freshness: it is generated on request (cached ≤ `PUBLIC_CACHE_SECONDS`), so publishing, unpublishing,
  deleting or renaming a conference is reflected at once.

## F. Analytics (optional; off; owner decision)

Not installed. If wanted:
- Preferred: cookieless, self-hosted (Plausible CE or Umami in its own container), no consent banner needed in most
  jurisdictions; send page paths **without query strings**; exclude `/verify/*`, `/reset-password`, `/set-password`,
  `/invitations/*`, `/c/*/ticket`, dashboards and all `/api` calls.
- Google Analytics 4: only with a consent banner, IP anonymisation, no user IDs, no e-mail addresses, no query strings,
  data-sharing settings off.
- Never collect passwords, e-mail addresses, session tokens, submission contents, private conference data, reviewer
  identities, certificate verification tokens or personal data in URLs.
- Implementation sketch (not built): a setting such as `ANALYTICS_SCRIPT_URL` read by the server and injected into the
  head block by `SeoHead` only on indexable pages; CSP stays as it is (no inline script needed).

## G. CDN (only if traffic needs it)

Not needed at the current scale. If added later: cache only `/assets/*` (immutable) and `/files/public/*`; never cache
pages with `Set-Cookie`, `/api/*` or anything with a session cookie; keep `APP_URL` as the canonical host; purge on
deploy is unnecessary for fingerprinted assets.

## H. Rollback of SEO

`SEO_INDEXING=false` + restart → robots.txt disallows everything and every page says noindex again. To remove URLs
already indexed quickly: Search Console → Removals (temporary), while noindex removes them permanently.
