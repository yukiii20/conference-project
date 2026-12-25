# UI/UX, performance and functional fixes — report

Prepared 2026-12-25 on branch **`ui-ux-fixes`** (from `mobile-ux-improvements` @ 5cd3bfb). Commits: `2968bee`
(phase 2), `1e4bd3d` (phase 3), plus the report commit. **Not pushed, not merged, not released.** The operational
copy (`cms-live`, port 8080) was not used or changed; the practice copy (UAT, 8090) was only read (GET requests,
headless browser, sign-in of the synthetic `@example.com` accounts). No database record, migration, index or e-mail.

Companion reports: [MOBILE_RESPONSIVENESS_REPORT.md](MOBILE_RESPONSIVENESS_REPORT.md),
[IMAGE_PERFORMANCE_REPORT.md](IMAGE_PERFORMANCE_REPORT.md), [UI_REGRESSION_TEST_REPORT.md](UI_REGRESSION_TEST_REPORT.md),
progress log [UI_UX_IMPROVEMENT_PROGRESS.md](UI_UX_IMPROVEMENT_PROGRESS.md).

## 1. Problems found, root causes and fixes

| # | Problem (how it was confirmed) | Root cause | Fix | Files |
|---|---|---|---|---|
| D1 | **New logo / banner / speaker photo / sponsor logo / certificate image / profile photo did not appear until a manual refresh** (code trace; e2e regression written) | `ImageUpload` sent its POST/DELETE with a raw `fetch`, bypassing the API client, so the client's 20 s GET cache was never cleared. The `load()` / `refresh()` that runs after the upload re-read the **cached pre-upload** answer (header avatar, speaker and sponsor lists, certificate templates). | `ImageUpload` uses `api.upload` / `api.del` (clears the cache, sends the view-as header, reports progress). | `src/components/ImageUpload.tsx`, `src/lib/api.ts` (`toApiPath`) |
| D2 | **Public pages showed pre-save data for minutes** after an organiser edit (measured headers on UAT) | `/api/conferences/public`, the public conference page, public programme and platform settings send `Cache-Control: public, max-age=60, stale-while-revalidate=300`; the browser's HTTP cache could reuse them up to 6 min even after the in-memory cache was cleared. Redis shared cache is **off** in both copies (`PUBLIC_CACHE_SECONDS=0`), so not the cause. | For 6 min after a successful write in this browser (any tab, via a timestamp in `localStorage`), GETs use `cache: 'no-cache'`: the server revalidates with its ETag (measured 304), so nothing is downloaded twice and caching is **not** disabled for anyone else. `fresh` reads also revalidate. | `src/lib/api.ts`, `src/lib/api.test.ts` |
| D3 | **Video pause "not working"** (reproduced in headless Chrome: after "Watch the demo", Space → `play()` again) | "Watch the demo" called `video.focus()` while the video had no `controls` attribute (not focusable), so focus stayed on the button; Space — the usual way to pause — re-pressed the button, whose handler calls `play()`. Clicking the native pause control works in Chromium, Firefox and WebKit (measured). | Controls are added first, focus moves to the player in an effect (also after the cover button); playback-failure message with a download link; pauses when the tab is hidden or the page is left; cover now says 2:20 (the real length, was "2:06"). | `src/pages/HomePage.tsx` |
| D4 | **Receipt upload showed only the browser's "Choose File / No file chosen"** | Raw `<input type=file>`. | New shared `FilePicker`: visible "Choose receipt file" button, accepted types and limit, chosen name and size, image preview, "Choose another", "Remove", inline errors, keyboard and screen-reader labels; native input kept (hidden, labelled). Used for the payment receipt and audience materials. Submission uploads (already button-based) now show the conference's per-file limit and check it before sending; image uploaders show their types and limit and a progress bar. | `src/components/ui/FilePicker.tsx`, `src/pages/conference/ReceiptUpload.tsx`, `src/pages/convenor/AudienceTab.tsx`, `src/pages/author/SubmissionDetail.tsx`, `src/pages/portal/sections/AuthorSection.tsx` |
| D5 | **Slow images** (measured with the real server code, see image report) | Uploads were re-encoded at full resolution: a 12 MP phone photo used as a logo was stored and sent at 4000×3000, **3.5 MB**, for a 36–160 px display. Public images were revalidated every hour. | Server scales on-screen images down (logo 1024, banner 2400, sponsor logo 800 px; never enlarged; transparency kept; print images unchanged); public images cached 30 days `immutable` (keys are unique per upload, so a replacement shows at once); lazy loading + async decoding for below-the-fold uploaded pictures, high priority for the conference hero banner, no lazy loading for the above-the-fold featured logo. | `backend-php/app/Storage/RasterImage.php`, `PublicImage.php`, `FileSend.php`, `Modules/Conferences/ManageRoutes.php`, `Modules/Supporters/SupporterRoutes.php`, `src/components/SafeImage.tsx`, `ConferencePage.tsx`, `ConferenceNav.tsx`, `HomeHero.tsx`, `portal/audience/SpeakersTab.tsx` |
| D6 | **Certificate signature upload always said "Upload failed"** although it was saved, and the image appeared only after a refresh (code trace) | The signature endpoint answers `{ message }` (no `path`); `ImageUpload` treated a missing `path` as failure, so `onSaved` (which reloads) never ran. | Any 2xx is success; caller re-reads. Background/signature uploads accept PNG/JPG to match their own guidance. | `ImageUpload.tsx`, `certificates/TemplatesSection.tsx` |
| D7 | **Renamed conference kept its old name in the portal header; sidebar badges (pending requests, papers needing action, missing abstract dates) updated only on navigation** | Header name comes from the session (loaded once); badge effect ran only on route change. | After saving conference details the session is re-read; badges recount after any successful save (debounced 400 ms, one request burst). | `ConferenceDetailsTab.tsx`, `ConvenorPage.tsx` |
| D8 | **Bell and Notifications page disagreed** (mark-all on the page left the bell count until its 60 s poll); "Mark all read" showed success before the server confirmed | Two independent lists; optimistic update. | Small shared event: after a **confirmed** mark-read the other list re-reads; mark-all waits for the server and cannot be sent twice. | `src/lib/notificationsSync.ts`, `NotificationBell.tsx`, `portal/NotificationsTab.tsx` |
| D9 | Repeated Enter/tap on check-in "Look up" and certificate "Verify" sent repeated requests without feedback | No busy state. | Buttons show progress and ignore repeats. | `CheckInPanel.tsx`, `VerifyCertificatePage.tsx` |
| D10 | Developer wording: "The camera only works on an HTTPS address or on **localhost**"; privacy page "stored in our own **MySQL** database" | — | "The camera needs a secure (https://) connection, and this address does not have one…"; "Account and conference records are kept in the platform's database, and uploaded documents (papers, receipts, certificates) in private file storage that is reachable only through the platform. Every request is checked against your role on the server…" — both true of the system; no claim of encryption, cloud or backups. | `CheckInPanel.tsx`, `PrivacyPage.tsx` |
| D11 | Excess whitespace on phones (measured, see mobile report) | Desktop section paddings (96–112 px top and bottom) applied on phones too; large headings and roomy empty-state boxes. | Phone/tablet paddings 56/80 px (desktop `lg:` unchanged); conference-page headings 24 px on phones; page header and empty states tighter below 640 px; profile page top. Also fixed: branding live-preview chip clipped "UAT2027". | landing components, `ConferencePage.tsx`, `PageHeader.tsx`, `EmptyState.tsx`, `ProfilePage.tsx`, `LogoTab.tsx` |

Reviewed and **found already correct** (no change): payment QR image (`no-store`, cache-busted for the organiser);
Redis live caches (invalidated after commit, short TTL); organiser action buttons (`disabled={busy}` throughout);
private files (`private, no-store`); static marketing images (already responsive WebP 20–260 KB with dimensions); the
other `<video>` (QR camera preview, not a player); multi-replica consistency (state lives in MySQL; Redis holds only
rate limits and short caches; the fixes are client-side or per-upload keys, so both PHP copies behave the same).

Kept as is, by your instructions: the super-admin-only setup diagnostic "…run database/07_super_admin.sql" (an
administrative message on a misconfigured install), test-environment notices, demo watermarks, `noindex`.

## 2. Before and after screenshots

`docs/evidence/ui-ux/compare/` (synthetic UAT data):
- `home-390-top.jpg` — home page at 390 px, before (5cd3bfb) / after: tighter section boundaries, same content.
- `branding-upload-390.jpg` — logo/banner uploaders now state types and limit; preview chip no longer clipped.
- `author-empty-390.jpg` — page header and empty state on a phone.
Measurements: `docs/evidence/ui-ux/whitespace-before|after/*.json` (all pages, 390 and 1280 px; regenerate the
screenshots with `node scripts/whitespace-audit.mjs`).

## 3. Measurements (summary)

| What | Before | After |
|---|---|---|
| 12 MP photo uploaded as conference logo (stored and sent) | 3,542,684 B, 4000×3000 | 146,532 B, 1024×768 (−96 %) |
| same as banner | 3,542,684 B | 1,122,038 B, 2400×1800 (−68 %) |
| same as sponsor logo | 3,542,684 B | 81,473 B, 800×600 (−98 %) |
| Public image revalidation after 1 h | 1 round trip per image (9–86 ms locally, more on mobile) | none for 30 days |
| Public API answer reused after a save | up to 360 s (max-age 60 + swr 300) | revalidated (304 when unchanged) |
| Header avatar after a new photo | old photo up to 20 s / until refresh | new photo on the session re-read |
| Phone home page height (390 px) | 16,147 px | 15,395 px (−752 px) |
| Desktop home / dashboard height (1280 px) | 11,120 / 1,786 px | 11,120 / 1,786 px (unchanged) |
| Bundle (`npm run build`) entry JS | 373.5 KB raw | 377.3 KB raw / 112.0 KB gzip (+3.8 KB: picker, sync) |

## 4. Test results

See [UI_REGRESSION_TEST_REPORT.md](UI_REGRESSION_TEST_REPORT.md). Passed: `tsc`, ESLint (0), Vitest 28 files / 234
tests (2 new), production build, PHPUnit **173/173** (7 new; run in the application image, no network), headless
video probes in Chromium/Firefox/WebKit, whitespace audit. **Not yet run:** the Playwright lab suites (including the new
`e2e/uiUx.spec.ts`) in Chromium, Firefox and WebKit, and the contract comparison — available memory was 0.7–2.4 GB,
below your 4 GB floor. No physical phone or tablet was tested.

## 5. Remaining limitations

- Browser suites and contract run pending (above). The new spec is written but **not yet executed**.
- The 30-day public image cache means a removed image stays in the cache of browsers that already loaded it (it is no
  longer linked anywhere). Images that are already stored are not resized retroactively; re-upload to benefit.
- The HTTP-cache revalidation after a write applies to the browser that made the write; other visitors still see a
  public page up to 6 min old (by design of the existing `max-age=60, swr=300`; unchanged for crawlers and visitors).
- The "will be announced soon" placeholders on a new conference page are still shown (content decision, not spacing).
- Tabs open on another device do not update by themselves (no polling or WebSocket added, as requested); they update
  on their next navigation or reload.

## 6. Manual checks for you

1. Branding: upload a large phone photo as logo → appears at once; open the public page in the same browser → new logo
   without refresh. Replace it again → the newer one shows.
2. Profile: new photo → header avatar changes at once. Certificates → template → upload a signature → "updated", no error.
3. Rename the conference in Details → header/breadcrumb show the new name.
4. As a participant with a paid category: receipt form shows "Choose receipt file", name/size/preview, Remove; upload.
5. Home page: "Watch the demo", then Space pauses and resumes; tap pause on a phone; switch tabs → video pauses.
6. Notifications page "Mark all read" → bell count clears at once.
7. On a real Android phone and an iPhone: the receipt picker opens the gallery/files chooser; the video plays inline.

## 7. Release and rollback

Not released. When you approve:
1. Free ≥ 4 GB RAM, then run `bash scripts/test-lab/lab.sh build` and
   `LAB_SCHEMA_CHANGES="2026-12-16_schema_changes 2026-12-15_attendance 2026-12-15_certificates 2026-12-15_live_qa_polls 2026-12-15_feature_indexes" bash scripts/test-lab/lab.sh e2e`
   with `E2E_BROWSERS=chromium`, then `firefox`, then `webkit` (one at a time), and `lab.sh contract`.
2. Build separate images (as for the mobile pass: a new tag such as `:uiux-candidate`; never rebuild or re-tag
   `:candidate`/`:local`), back up the practice copy (`scalable.ps1 backup`), switch UAT with `UAT_IMAGE_TAG`.
3. After UAT acceptance, release to the operational copy only with your approval, following
   `DOCKER_RELEASE_PROCEDURE.md` (backup first). No database change is involved.

Rollback: switch `UAT_IMAGE_TAG` back (practice copy) or `scalable.ps1 -Live rollback` (operational copy) — the
change is code only; stored images remain valid with either version (resized images are ordinary PNG/JPG/WEBP).
Git: the branch can be dropped; `mobile-ux-improvements` and `conference-features` are untouched.
