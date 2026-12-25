# UI regression test report

2026-12-25, branch `ui-ux-fixes`. Memory available during the session: 0.7–3.6 GB (live copy, practice copy, VS Code
and Chrome running). Per your rule, heavy suites need ≥ 4 GB, so the Playwright lab suites were **not run**; everything
else below was.

## Passed

| Check | Result |
|---|---|
| TypeScript (`tsc -p tsconfig.app.json`) | clean |
| ESLint (`src`, new spec, new script) | 0 problems |
| Vitest | 28 files, 234 tests pass (new: revalidation after write, upload clears cached reads, `toApiPath`) |
| Production build (`npm run build`) | OK |
| PHPUnit (full) | **173 tests, 793 assertions, OK** — run inside `conference-cms:candidate` with the source mounted read-only, `--network none`, clean environment (this Windows PHP lacks `pdo_sqlite`; there 4 unrelated `FailedLoginCounterTest` cases cannot run). New: `RasterImageMaxSideTest` (5), `PublicFileCacheTest` (2). |
| Video probe, headless Chrome, before fix (practice copy) | defect reproduced: focus stayed on BUTTON; Space → second `play()` |
| Video probe, dev build after fix (1280 and 390 px) | focus on VIDEO; Space → `pause` event, no second `play()` |
| Native pause control click (practice copy) | pauses in Chromium (desktop + Pixel 5 emulation), Firefox, WebKit for Windows; MP4 playable in all three |
| Public API ETag revalidation | 304 for an unchanged `/api/conferences/public` |
| Whitespace audit, 21 screens × 2 widths, before/after | see MOBILE_RESPONSIVENESS_REPORT.md |

## Written, not yet executed (needs the test lab and ≥ 4 GB RAM)

`e2e/uiUx.spec.ts` — one regression per functional defect:
- D3 "Watch the demo" focuses the player; Space never calls `play()` a second time.
- D3 failure message + download link when the MP4 cannot load; cover shows 2:20.
- D1 new profile photo appears in the header without refresh (then removed again).
- D4 audience materials picker: visible button, name, size, preview, Remove; native input labelled and hidden.
- D8 "Mark all read" on the Notifications page clears the bell at once.

To run (Git Bash, repository root, one browser at a time):
```bash
bash scripts/test-lab/lab.sh sync && bash scripts/test-lab/lab.sh build
export LAB_SCHEMA_CHANGES="2026-12-16_schema_changes 2026-12-15_attendance 2026-12-15_certificates 2026-12-15_live_qa_polls 2026-12-15_feature_indexes"
E2E_BROWSERS=chromium bash scripts/test-lab/lab.sh e2e     # then firefox, then webkit
bash scripts/test-lab/lab.sh contract
```
The full suites also re-check existing workflows, cross-conference isolation and role permissions (main, portal,
registration, submissions, audience, responsive, mobileUx, usabilityAudit…). The logo upload test in `main.spec.ts`
already covers the changed `ImageUpload` path ("Logo updated.").

## Not covered

D6 (signature false failure) and D7 (renamed conference header, badge recount) have no automated browser test yet;
they are in the manual checklist of the main report. No physical device testing.
