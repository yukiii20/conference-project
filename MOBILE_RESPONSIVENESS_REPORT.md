# Mobile responsiveness report (UI/UX pass)

2026-12-25, branch `ui-ux-fixes`, building on the mobile-first pass of 2026-12-24
([MOBILE_UX_IMPROVEMENT_REPORT.md](MOBILE_UX_IMPROVEMENT_REPORT.md): touch targets, record cards, drawer, bottom bar,
timeline, check-in, forced dark mode, 13 widths × 3 engines of emulation).

**Honest scope:** browser emulation only (Playwright Chromium; video probes also in Firefox and WebKit for Windows).
**No physical phone or tablet was tested.**

## Measured in this pass

Tool `scripts/whitespace-audit.mjs` (new): for every page, the largest empty vertical bands between visible content,
at 390 and 1280 px, 21 screens across public, participant, author, reviewer, convenor, manager and super admin
(`docs/evidence/ui-ux/whitespace-before|after/whitespace.json`; before = branch start 5cd3bfb in a temporary
worktree, after = this branch, both on the practice copy's data).

| Page | 390 px before → after | 1280 px before → after |
|---|---|---|
| Home | 16,147 → 15,395 | 11,120 → 11,120 |
| Conference page | 2,661 → 2,565 | 2,444 → 2,444 |
| Participant programme | 951 → 903 | 900 → 900 |
| Convenor dashboard | 3,361 → 3,361 | 1,786 → 1,786 |
| Branding (uploaders) | 1,234 → 1,278 (+ types/limit lines) | 1,030 → 1,090 |
| Profile | 1,675 → 1,665 | 1,434 → 1,472 (+ types/limit line) |

No band larger than ~180 px inside content remained; the larger values left are short pages ending above the bottom of
the screen (empty states, sign-in) and the sidebar's space above "Collapse" — normal.

## Changes

- Landing sections: 96–112 px vertical padding on phones → 56 px (80 px from 640 px; `lg:` desktop values unchanged);
  section intro margins 80 → 48 px on phones.
- Conference page: section headings 24 px on phones (30 px from 640 px); "announced soon" boxes slightly shorter.
- Shared page header and empty states tighter below 640 px; profile page top padding.
- File picker: full-width button on phones, filename truncates, Remove/Choose another share a row; ≥ 40 px (44 px on
  touch) like other buttons. Video: focus/keyboard fixed; native controls kept (they are the most reliable on iOS and
  Android: inline `playsInline`, fullscreen, volume).
- Branding live preview: conference-code chip grows to fit (was clipped).

## Still to check on real devices

The checklist in MOBILE_UX_IMPROVEMENT_REPORT.md §10, plus: receipt picker opening the gallery/camera/files chooser
(Android Chrome, Samsung Internet, iOS Safari); product tour inline playback, pause and fullscreen on iOS; keyboard
not covering the receipt form fields.
