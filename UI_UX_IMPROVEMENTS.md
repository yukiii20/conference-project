# UI/UX improvements, 2026-12-05

The application looks the same and behaves better when things are slow or go wrong. No colours, fonts, layouts, navigation,
routes, API contracts or permissions were changed, and no dependency was added. Problems and priorities: `UI_UX_AUDIT.md`.

## Is the look unchanged? (measured)

Seven normal pages, photographed from the build before these changes and from the current one, using the same data
(`scripts/ui-ux/visual-compare.mjs`). Pixels that differ:

| Home | Conference page | Sign-in | Convenor dashboard | Papers | Author papers | Profile (phone) |
|---|---|---|---|---|---|---|
| 0.00% | 0.10% | 0.00% | 0.11% | 0.11% | 0.08% | 0.00% |

The differences are the slightly stronger secondary text (contrast fixes). Pictures: `docs/images/ui-ux/visual/`.

## What changed, with before and after

| Situation | Before | After |
|---|---|---|
| No connection while a page loads | ![](docs/images/ui-ux/before-offline-dashboard.png) "Could not load the dashboard." | ![](docs/images/ui-ux/after-offline-dashboard.png) "Could not reach the server. Check your connection and try again." with Retry |
| Server restarting (502 from the load balancer) | ![](docs/images/ui-ux/before-server-restarting.png) generic message | ![](docs/images/ui-ux/after-server-restarting.png) "The server is busy or restarting. Please try again in a moment." |
| No answer for 35 seconds | ![](docs/images/ui-ux/before-no-answer-35s.png) skeletons forever, "Waking up the server…" over the header | ![](docs/images/ui-ux/after-no-answer-35s.png) after 30 s: "The server took too long to answer." with Retry |
| Session ended | ![](docs/images/ui-ux/before-session-expired.png) error **and** "No one has submitted yet" | ![](docs/images/ui-ux/after-session-expired.png) the error with Retry, one notice with Sign in (new tab), the page untouched |
| Paper upload on a slow connection | ![](docs/images/ui-ux/before-upload-in-progress.png) a spinner only | ![](docs/images/ui-ux/after-upload-in-progress.png) file name, 29% · 896 KB of 3.0 MB, then "Uploaded …" |

### Implemented and verified

1. **Clear messages without an answer** (`src/lib/api.ts`): no connection, offline, timeout, and 502/503/504 proxy pages
   each have their own message. A write that was cut off says it *may not* have been saved, instead of claiming either.
   The server's own messages (validation, 429 limits) are unchanged.
2. **Reads time out after 30 seconds** and the page offers Retry. Writes never time out and are never retried
   automatically.
3. **Ended sessions:** one notice, shown only after the server confirms the session is over, with a sign-in link that
   opens in a new tab. The page and anything typed stay as they were; the notice clears after the next successful save.
   Rate limits and permissions are untouched.
4. **Failed loads no longer look empty** on 8 pages (sweep: 8 pages → 0). They show the error once, with Retry.
5. **Upload progress** for papers, materials and receipts: real bytes from the browser, an indeterminate bar while the size
   is unknown, then "Checking the file…" while the server processes it. Errors appear next to the button used.
6. **Newest search answer wins** (`src/lib/useLatestRequest.ts`) in 6 searchable lists.
7. **Slow-request note** at the bottom, without covering anything, with accurate wording.
8. **Crash page** shows the technical message only in development builds.
9. **Accessibility** (axe: 104 findings → 18, and the 18 are the two items in `UI_UX_AUDIT.md` awaiting your decision):
   contrast raised with the same colours at a higher opacity; 21 labels connected to their fields; 12 unnamed dropdowns and
   inputs named; search button and notification bell names fixed; administrator password toggle 32 px wide.
10. **Spinners** on five more save and create buttons; a confirmation after a paper upload.

Animations use the existing `slide-up` effect (220 ms) and the existing reduced-motion rule.

## Tests

| Test | Result |
|---|---|
| Browser tests on the test copy (final build) | 124 of 124: 118 existing and 6 new in `e2e/uxResilience.spec.ts`; no retries |
| New browser tests | no connection with Retry; 502; failed list not shown as empty; ended session; upload progress; slow-request note |
| Frontend unit tests | 152 of 152 (8 new for the API client) |
| Lint and type check | clean |

**Frontend size:** all JavaScript and CSS 2,372 → 2,382 KB (651 → 654 KB gzipped); the first-load bundle 352 → 356 KB.
No change in how pages load; the work was about behaviour, not speed.

## Not done

- No unsaved-changes warning outside the convenor area.
- Table layouts on phones were not changed (they scroll sideways inside their frame).
- Browsers other than Chromium, and real screen readers, were not tested. axe finds part of all accessibility problems; this
  is not a claim of WCAG compliance.
- The live copy (http://localhost:8080) still runs the earlier build. It gets these changes with
  `scripts\scalable.ps1 -Live update`; the XAMPP application has them already, because it serves the source directly.
