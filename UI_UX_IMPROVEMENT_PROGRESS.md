# UI/UX improvement — progress log

Branch `ui-ux-fixes` (from `mobile-ux-improvements` @ 5cd3bfb). Not pushed, not merged, not released.
Untouched and preserved: `docs/university-submission/`, `MOBILE_UX_IMPROVEMENT_REPORT.md` (untracked), the
uncommitted `PRODUCTION_READINESS_PROGRESS.md` change. Operational copy (`cms-live`, :8080) not used.

## Phase 1 — audit and reproduction (2026-12-25)

Environment: UAT practice copy (`cms-scalable`, 127.0.0.1:8090, image `conference-cms:candidate`) used read-only
(GET requests and a headless browser on public pages only). Memory at start: 0.7–0.9 GB available (live + UAT
running, VS Code, Chrome), later 3.6 GB.

Confirmed defects (root cause found):

1. **Stale data after image upload** — `src/components/ImageUpload.tsx` sent its POST/DELETE with raw `fetch`, not the
   API client, so the client's 20 s GET cache was never cleared. After a logo/banner/speaker photo/sponsor logo/
   certificate background/profile photo upload, the `load()` / `refresh()` that follows re-read the **cached
   pre-upload** answer (e.g. the header avatar kept the old photo; speaker and sponsor lists kept the old picture).
2. **Stale public pages after edits** — `/api/conferences/public`, `/api/conferences/:slug` (public),
   `/api/conferences/:id/sessions/public`, `/api/platform-settings` answer
   `Cache-Control: public, max-age=60, stale-while-revalidate=300`; the browser may reuse them for up to 6 minutes
   after the organiser saved a change. Redis shared cache is off (`PUBLIC_CACHE_SECONDS=0` in both copies); the
   server's ETag revalidation works (304 measured).
3. **Video "pause does not work"** — reproduced in headless Chrome: "Watch the demo" calls `video.focus()` while the
   video has no `controls` (not focusable), so focus stays on the button; Space (keyboard pause) re-activates the
   button, whose handler calls `play()` again. Mouse clicks on the native pause control work in Chromium, Firefox and
   WebKit (measured). The cover also claims 2:06; the video is 2:20.
4. **Receipt upload** used the browser's raw file input ("Choose File / No file chosen").

## Phase 2 — fixes (commit 2968bee)

Stale data (D1, D2), video (D3), file picker (D4), image sizes and cache (D5), wording, signature false failure (D6).

## Phase 3 — stale shared state, loading feedback, whitespace (2026-12-25)

- Conference renamed → session re-read (header/breadcrumb); sidebar badges recount after any save (debounced 400 ms).
- Notifications: bell and page re-read each other after a confirmed "mark read"; "Mark all read" waits for the server.
- Check-in code lookup and certificate Verify show busy state and ignore repeats.
- Whitespace: tool `scripts/whitespace-audit.mjs`; phone home page 16,147 → 15,395 px, desktop unchanged.
- Regression spec `e2e/uiUx.spec.ts` (written; lab run pending ≥ 4 GB RAM).
- Checks: tsc clean, eslint 0, vitest 28/234, build OK, PHPUnit 173/173 (in the app image, no network).

## Phase 4 — reports (2026-12-25)

UI_UX_IMPROVEMENT_REPORT.md, MOBILE_RESPONSIVENESS_REPORT.md, IMAGE_PERFORMANCE_REPORT.md,
UI_REGRESSION_TEST_REPORT.md written; PARITY_REPORT.md records the two intentional differences (public image cache
header, image downscaling). Evidence trimmed to JSON + 3 comparison JPGs (476 KB).

## Next (resume here)

1. Free ≥ 4 GB RAM (memory was 0.7 GB at the end), then run the lab: Chromium, Firefox, WebKit one at a time, incl.
   `e2e/uiUx.spec.ts`; then `lab.sh contract`. Commands in UI_REGRESSION_TEST_REPORT.md.
2. Fix anything found; update UI_REGRESSION_TEST_REPORT.md.
3. With the owner's approval: separate image tag for UAT (never touch :candidate/:local), backup, switch UAT.
