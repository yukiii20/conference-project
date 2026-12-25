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

## Next

Phase 2: fixes for 1–4 plus shared file picker; then wording audit, image measurements, whitespace, loading states.
