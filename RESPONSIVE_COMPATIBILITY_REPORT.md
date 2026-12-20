# Responsive design and cross-device compatibility report

Audit date 2026-12-20, branch `conference-features` (local; nothing pushed, merged or released). Colours, branding,
layout structure, navigation, routes and business behaviour are unchanged. No new feature was added and nothing was
redesigned. The one new control, **Switch camera** on the check-in scanner, completes the existing camera workflow the
audit asked for (front and rear camera selection).

## Resources and what this pass could do

The computer had **1.14–1.16 GB free memory** throughout. That is below the 4 GB floor for browser tests and below the
1.2 GB floor for light test runs. As the brief requires, this pass was therefore a **source review**, plus a syntax
check of every changed file: TypeScript's single-file `transpileModule`, which does no type checking, the TypeScript
equivalent of `php -l`. **No browser, Playwright, tsc, ESLint or Vitest run was possible**, so **no new screenshots were
taken** (see "Screenshots"). Every browser check is added to FINAL_CONFERENCE_FEATURES_TEST_PLAN.md as **step 28**.

Three kinds of evidence are kept apart below:

| Kind | Meaning |
|---|---|
| **Source review** | code read in this pass |
| **Emulated (earlier)** | Playwright runs recorded in earlier reports: browser engines with a set viewport, not real devices |
| **Physical** | a real phone, tablet or browser in someone's hand. **None has been done**; the checklist below is for testers |

## 1. Page and component coverage

| Area | Files | How it was covered in this pass |
|---|---|---|
| Shared UI primitives (`components/ui`: Modal, Input, Button, Card, Table, DataTable, Tooltip, Menu, Popover) | 25 | targeted read: heights, overflow, touch size, focus, hover dependence |
| App shell (AppShell, PortalHeader, NotificationBell, ConferenceNav panel) | 4 | targeted read: drawer, Escape, outside tap, hover-gated panels, long-email truncation |
| Check-in scanner (`attendance/CheckInPanel` ScanTab) | 1 | full read of the camera code |
| Home page media (HomeHero, HomePage video, landing images) | 3 | targeted read: `srcset`, `preload`, sizes on disk |
| Charts (`analytics/ChartPrimitives`) | 1 | targeted read: `ResponsiveContainer` at 100 % width |
| Every page and component under `src/` (118 page files, all components) | all | **pattern scan only**: fixed pixel widths, `min-w-[…]` inside flex rows, raw `<table>` without a sideways scroller, hover-only reveals, `100vh`, small raw buttons, polling loops, `<img>` attributes, `env(safe-area…)` |

Every user role is reached through these shared pieces: public visitor, author, reviewer, session chair, staff,
convenor, manager, audience and super admin. The pattern scan covered all of their pages. A **page-by-page visual review
at every width was not possible without a browser**; it is part of step 28.

## 2. Device and viewport coverage

| Width (px) | Devices | Emulated earlier (`responsive.spec`, all roles) | New spec `responsiveDevices.spec` (pending) |
|---|---|---|---|
| 320 | small Android, iPhone SE (1st gen) | yes | – |
| 360 | small/medium Android, Galaxy S | yes | landscape 800×360 |
| 375 | iPhone SE 2/3, iPhone mini | yes | landscape 667×375 |
| 390 | iPhone 12–15 | yes | landscape 844×390; touch test |
| 393 | Pixel 7, Galaxy S23 | – | yes |
| 414 | iPhone Plus / XR | – | yes |
| 430 | iPhone Pro Max | yes | – |
| 480 | large Android | – | yes |
| 600 | small Android tablet | – | yes |
| 768 | iPad Mini portrait | yes | – |
| 820 | iPad Air portrait | – | yes |
| 834 | iPad Pro 11 portrait | – | yes |
| 1024 | iPad Pro 12.9 portrait, iPad Mini landscape | yes | landscape 1024×768 |
| 1280 | Chromebook, small laptop | – | yes |
| 1366 | Windows laptop | – | yes |
| 1440 | MacBook | yes | – |
| 1920 | desktop | yes | – |
| 2560 | QHD / ultrawide | – | yes |
| 640×400 | 1280×800 at 200 % browser zoom (approximation) | – | yes |

The earlier `responsive.spec` covered 9 widths at 900 px height in portrait, with no horizontal scroll on any public
page or role portal. It passed 54/54 on Chromium, Firefox and WebKit (FINAL_TEST_REPORT.md, FINAL_HANDOVER.md,
2026-12-09 to 12-11). The new spec adds the 9 missing widths, 5 landscape or zoom viewports, a touch-only test and a
camera test (44 tests per engine).

## 3. Browser coverage

| Browser | Evidence | Kind |
|---|---|---|
| Chromium (Playwright) | all specs incl. `responsive` 54/54 (12-09/12-11) | emulated (earlier) |
| Firefox (Playwright) | main, portal, responsive 54/54, uxResilience (12-09) | emulated (earlier) |
| WebKit (Playwright, Windows build) | responsive 54/54 without retries (12-11) | emulated (earlier); WebKit on Windows is **not** Safari |
| New `responsiveDevices` spec, all three engines | not run (memory) | pending, step 28 |
| iPhone Safari, iPad Safari, Android Chrome, Samsung Internet, Microsoft Edge | none | **physical, pending** (checklist below) |

**No physical-device compatibility is claimed.** The Playwright engines approximate rendering. Engine emulation does
not reproduce iOS Safari's toolbars, the on-screen keyboard, camera permission prompts, Samsung Internet's own
behaviour or real touch.

## 4. Review results by topic

| Topic | Finding | Result |
|---|---|---|
| Viewport meta | `width=device-width, initial-scale=1.0`; zoom not disabled | correct |
| iOS zoom on focus | fields use 16 px text below `sm` (`Input.tsx`) | correct |
| Horizontal overflow | wide tables (`min-w-[480–880px]`) all sit in `overflow-x-auto` scrollers; `Table`/`DataTable` scroll sideways | correct; **R-2** fixed |
| Navigation, sidebar, mobile menu | off-canvas drawer `w-[17rem] max-w-[85vw]`; closes on navigation and Escape; labelled toggle with `aria-expanded` | correct |
| Hover dependence | conference-page preview panels open on hover only where `supportsHover`; a tap navigates. The only hover-revealed element is the decorative sort arrow in DataTable headers (the header itself is a button) | correct |
| Dialogs | focus in and back, Tab trapped, Escape, scroll lock (earlier audit); bottom sheet on phones | **R-1** fixed |
| Notification panel | outside tap closes it (compatibility `mousedown` fires after a tap), Escape closes it; polling 60 s, skipped while the tab is hidden | correct |
| Touch targets | Button sizes `min-h-10` / `min-h-11` (40–44 px); filter-chip remove button 24×24 px | meets WCAG 2.2 AA 2.5.8 (24 px); below the 44 px AAA advice, left unchanged (redesign) |
| Charts | Recharts `ResponsiveContainer` 100 % wide, 220 px high | correct |
| Images | home images have `srcset`/`sizes`, WebP, ≤ 260 KB; hero `fetchPriority="high"` with width/height (no layout shift); demo video `preload="none"` (the 5 MB file loads only on Play) | correct |
| Long text, emails | header email `truncate`; 70 wrap/truncate uses in pages | **R-3** fixed (profile email) |
| Safe area (iPhone) | no `viewport-fit=cover`, so Safari keeps content out of the notch and home-indicator areas itself; nothing is fixed to the bottom edge except the dialog sheet (R-1) | correct; physical check listed |
| Reduced motion | global `prefers-reduced-motion` rule shortens animations and transitions; the home "journey" loop does not start | correct |
| Focus | global `:focus-visible` 2 px outline in the button colour | correct |
| Contrast | earlier axe-core audit (12-09): 12 findings left, all the role-chip text (4.28:1); recorded, unchanged (brand colour) | earlier evidence |
| Polling | Q&A and moderation 5 s, projector 4 s, attendance summary 30 s → 120 s back-off, notifications 60 s; `useLivePoll` pauses in hidden tabs and backs off on errors | correct, no change |
| Bundles, lazy loading | 26 lazy routes; camera decoder, docx-preview and charts are separate lazy chunks (last build 12-09: 0.49 / 0.17 / 0.39 MB uncompressed) | no confirmed problem; re-measure in step 2 build |
| QR scanner | HTTPS/secure-context message; clear messages for refused permission, missing camera and a busy camera; `playsInline` (iOS) | **R-4** fixed (camera choice) |
| Projector, timer, verification, PDF | projector `min-h-screen`, black timer page; PDF preview in an iframe with Download beside it; `/verify` covered by the overflow tests | correct in source; projector distance check is manual |

## 5. Problems discovered and fixes applied

| ID | Severity | Where | Problem | Fix |
|---|---|---|---|---|
| R-1 | Medium | `components/ui/Modal.tsx` | On phones the dialog is a bottom sheet limited to `92vh`. On iOS Safari and Android Chrome, `vh` is the height with the toolbars hidden. With the toolbars shown, a tall dialog (forms, file preview) is taller than the screen. Because it is anchored to the bottom, its **title and × button go off the top of the screen**. | `max-sm:max-h-[92dvh]` (dynamic viewport height) on phones; browsers without `dvh` ignore it and keep `92vh`; tablets and desktops unchanged |
| R-2 | Low | `convenor/SpeakersTab`, `SupportersTab`, `certificates/IssueSection` (×2), `programme/SessionManagePanel` (×2) | Fields in wrapping rows had fixed minimum widths (160–240 px). Inside nested cards at 320–360 px the available width is smaller, so the field pushes past its card and the page scrolls sideways. Found by width arithmetic (320 px minus page, card and row padding is less than the minimum), not seen in a browser; the overflow tests do not open every one of these panels. | `min-w-[min(Npx,100%)]`: the minimum never exceeds the row; layout identical where it already fitted |
| R-3 | Low | `pages/ProfilePage.tsx` | A long email address with no break points ran out of its box on narrow phones | `wrap-anywhere` on that box only |
| R-4 | Low | `attendance/CheckInPanel.tsx` (ScanTab) | The scanner always asked for the rear camera with no way to change it. A tablet on a stand facing the attendee, a laptop, or a phone that picked the wrong lens could not scan. | **Switch camera** button, shown only while the camera is on; restarts the scan with the other camera (preference, not requirement, so one-camera devices keep working); start/stop race guards unchanged |

Changed files: the syntax check passed for all eight (7 source files and the new spec). Types, lint and behaviour are
**unverified** until steps 2–4 and 28.

## 6. Screenshots

**None were taken in this pass**, because a browser could not be started within the memory limit. Earlier
screenshots, before these fixes, are in `docs/images/ui-ux/`. Step 28 takes the before and after pairs into
`docs/evidence/responsive/`, using the test lab with synthetic `@example.com` data only:

- R-1: a long dialog on a 375×667 phone with the toolbar shown
- R-2: the Speakers, Supporters, Certificates → Issue and Session panels at 320 px
- R-3: Profile with a 60-character email at 320 px
- R-4: the check-in desk with the camera on

## 7. Tests

| Test | State |
|---|---|
| Syntax of the 8 changed files (`ts.transpileModule`) | **passed** |
| `responsive.spec` 54 tests × 3 engines (earlier) | passed 12-09/12-11; re-run in step 28 after these fixes |
| New `e2e/responsiveDevices.spec.ts` (44 per engine): 9 extra widths and 5 landscape/zoom viewports × (public pages incl. `/verify` and the ticket page; author and staff sections incl. all 3 check-in tabs; drawer inside the viewport), touch-only tapping through the drawer, and the camera test (stubbed camera: rear first, then front after **Switch camera**, Stop works) | **pending** (step 28) |
| `npx tsc -b`, `npm run lint`, `npm test` | pending (steps 2–4) |
| Manual emulated checks: a dialog at 667×375, the on-screen keyboard over forms (DevTools device mode does not show one; real device only), 200 % zoom in a real browser, projector at 1920×1080 and 2560×1440, reduced motion | pending (step 28) |
| Physical devices | pending (checklist below) |

The spec runs one browser at a time with one worker, against the test lab only. It uses `playwright.config.ts`
(`workers: 1`) and `E2E_BROWSERS`.

## 8. Physical-device testing checklist

The tester records, for each device: model, OS version, browser and version, and the result of each point (pass, fail
or not applicable), with a photo or screenshot of any failure. **Synthetic test accounts only.** Use the test copy over
`adb reverse` or local-CA HTTPS (QR_ATTENDANCE_GUIDE.md); never a public tunnel and never live data.

| # | Check | iPhone Safari | iPad Safari | Android Chrome | Samsung Internet | Edge (Windows/Android) |
|---|---|---|---|---|---|---|
| 1 | Home, conference page, sign-in: no sideways scroll in portrait and landscape; rotate twice | | | | | |
| 2 | Menu button opens and closes the sidebar; every link reachable by tapping; nothing needs hover | | | | | |
| 3 | Tapping a field does not zoom the page; the on-screen keyboard does not cover the field being typed in or the Submit button | | | | | |
| 4 | A long dialog (e.g. a file preview or the submission form) shows its title, × and buttons with the browser toolbar shown and hidden (R-1) | | | | | |
| 5 | Paper submission: choose a file from Files/Photos/Drive, upload progress shows, file listed | | | | | |
| 6 | PDF preview opens; Download saves or opens the file | | | | | |
| 7 | My ticket: QR shown sharp and full width; works offline after one visit; Sign out removes it | | | | | |
| 8 | Check-in desk: camera permission prompt appears; refusing shows the help message; rear camera scans a printed ticket; **Switch camera** changes to the front camera and back (R-4) | | | | | |
| 9 | Certificate verification `/verify`: valid, revoked and unknown codes readable | | | | | |
| 10 | Live Q&A: ask, upvote, see an approved question appear within ~5 s; poll: vote and see the result | | | | | |
| 11 | Reviewer dashboard and a review form usable on a phone; a long table scrolls sideways inside its box | | | | | |
| 12 | Programme schedule readable; session times in the conference time zone | | | | | |
| 13 | Projector page full screen on a TV or projector at 1920×1080: readable from 5 m | | | | | |
| 14 | Browser zoom 200 % (desktop) or largest text size (phone): no clipped or overlapping text | | | | | |
| 15 | iPhone with a notch or Dynamic Island, landscape: no content under the notch or home indicator | | | | | |
| 16 | Reduce Motion (iOS) / Remove animations (Android) on: no sliding animations | | | | | |
| 17 | Screen reader (VoiceOver / TalkBack): sign in, open the menu, open and close a dialog; every button announced by name | | | | | |

Devices to cover where available: a small Android (~360 px), a large Android, a Samsung Galaxy, iPhone SE, a standard
and a large iPhone, iPad Mini, iPad Air or Pro, an Android tablet, a Chromebook, a Windows laptop, a MacBook, a desktop
and a large or ultrawide monitor.

## Residual risk

- The Medium fix (R-1) and the camera control (R-4) are untested in a browser.
- 185 frontend files have had a pattern scan only (CODE_REVIEW_COVERAGE.md).
- The role-chip contrast (4.28:1) and the 24 px chip buttons remain as recorded.
- Physical-device behaviour is entirely unverified.
