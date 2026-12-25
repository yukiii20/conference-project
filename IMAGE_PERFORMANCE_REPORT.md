# Image performance report

2026-12-25, branch `ui-ux-fixes`. Summary in [UI_UX_IMPROVEMENT_REPORT.md](UI_UX_IMPROVEMENT_REPORT.md) (D5).

## What was measured

1. **Static marketing images** (`public/images`): 20 files, all WebP, responsive variants (800/1200/1600/2400 w) with
   `srcset`, `width`/`height` and `loading="lazy"` below the fold: 20–260 KB. No change needed.
2. **Uploaded images** — the real `App\Storage\RasterImage::process` run locally (PHP 8.3, GD) on a photo-like
   4000×3000 JPEG (3,535,765 B, the size of an ordinary 12 MP phone photo):

| Use | Before (stored and sent) | After | Time |
|---|---|---|---|
| Conference logo (shown at 36–160 px) | 3,542,684 B, 4000×3000 | 146,532 B, 1024×768 | 468 ms |
| Banner (full-width hero) | 3,542,684 B | 1,122,038 B, 2400×1800 | 786 ms |
| Sponsor logo (shown at ≤ 160×64 px) | 3,542,684 B | 81,473 B, 800×600 | 384 ms |
| Certificate background (print) | 3,542,684 B | unchanged by design | 160 ms |

   Profile photos were already 512 px (cropped in the browser) and speaker photos 400 px (server).
3. **Caching** (UAT, headers measured with curl): public images `public, max-age=3600` + ETag; each lookup through PHP
   and storage took 9–86 ms locally (more over a mobile network). Private files `private, no-store` (correct).
   The practice copy holds no uploaded conference images yet, so a page-level before/after load time of uploaded
   images could not be measured there; the byte counts above are the measured effect.
4. **Replacement visibility**: every upload gets a new UUID key, so a replaced image always has a new URL — browser
   caching was never the reason for a stale logo. The cause was the client's stale JSON (D1/D2 in the main report).

## Changes

- Server: `RasterImage::process(..., $maxSide)` + `fitWithin()` (aspect kept, never enlarges, alpha kept). Logo 1024,
  banner 2400 (`ManageRoutes`), sponsor logo 800 (`SupporterRoutes` via `PublicImage::replace`). Same formats as before
  (PNG/JPEG/WEBP re-encode, unchanged quality settings); WebP/AVIF conversion was not added (uploads already keep
  WebP when given; converting PNG logos could change transparency handling in PDFs).
- `FileSend::PUBLIC_FILE_CACHE_CONTROL` = `public, max-age=2592000, immutable` (keys unique per upload; test checks
  every public upload path uses a UUID). Private documents untouched — never publicly cached.
- Frontend: `SafeImage` (speaker photos, sponsor logos, avatars) lazy + async decoding by default; conference hero
  banner `fetchPriority="high"`; featured conference logo in the home hero no longer lazy (it is above the fold);
  audience speaker photos with explicit 56×56 dimensions. Layout shift: card banners and the QR already reserve space
  (mobile pass); logos sit in fixed-height boxes.

## Tests

`RasterImageMaxSideTest` (5), `PublicFileCacheTest` (2) — pass in the full PHPUnit run (173/173).

## Not done / limits

Existing stored images are not resized retroactively. No thumbnail variants (one size per use is enough at these
limits). A browser that already cached a since-removed public image may keep it up to 30 days (unlinked).
