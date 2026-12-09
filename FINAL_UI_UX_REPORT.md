# Final UI/UX report (2026-12-09)

The earlier audit (UI_UX_AUDIT.md, UI_UX_IMPROVEMENTS.md, 2026-12-05) fixed 15 problems: empty-state lies, ended
sessions, endless loading, network errors, upload progress, stale searches, contrast and labels. This pass checked
that work again and did not redesign anything: colours, branding, typography, sidebar, navigation and routes are
unchanged.

## Checked again

| Item | How | Result |
|---|---|---|
| Loading, error, timeout, session-ended, offline and upload states | code review of `src/lib/api.ts` and the 2026-12-05 screenshots; uxResilience spec | still in place; the spec passed |
| Duplicate submissions and unsafe retries | `api.ts`: writes are never retried or timed out; shared Button loading state | in place |
| Stale search answers | write-generation and per-request guards (2026-12-05) | in place |
| Responsive layout | responsive spec, now **320, 360, 375, 390, 430, 768, 1024, 1440, 1920 px**, 54 tests | passed |
| Accessibility | axe-core 4.14.1, 19 pages, 5 kinds of visitor | 25 → **18** findings |
| All role areas | 22 browser specs (Super Admin, convenor, author, reviewer, visitor, audience) | passed |

## Fixed

**Notification bell name (98c5cf5).** On every signed-in page with unread notifications, the bell's accessible name
("Notifications (5 unread)", and "(50 unread)" while the badge showed "9+") did not contain the visible count as a
word. Voice-control users could not say what they saw (WCAG 2.5.3). The 2026-12-05 audit ran with nothing unread, so
it did not show then. The name is now "Notifications, 5 unread" or "Notifications, 9+ unread (50 in total)". Nothing
changes visually.

## Remaining findings that need your decision (unchanged from 2026-12-05)

| Finding | Where | Why it was not changed |
|---|---|---|
| Role chip text 4.28:1 (needs 4.5:1), 12 elements | header of every portal page | brand gold colours; fixing it means a darker chip text, a brand change |
| Sign-up role cards: axe wants the hint inside the name, 6 elements | sign-up page | the name is the role and the hint is its description, which meets 2.5.3 in practice; 5 browser tests use that name |
| Unsaved-changes warning only in the convenor area | author paper form, profile | entered data is kept when a save fails; adding the warning changes navigation behaviour |
| Tables scroll sideways on phones | long tables | no overflow (responsive tests); cards would be a redesign |

Screenshots: docs/images/ui-ux (before and after from 2026-12-05, still valid, because no visual change was made today).
Axe results: `docs/images/ui-ux/a11y-final-20261209.json`. Full WCAG 2.2 AA compliance is not claimed: axe finds only
part of all problems.
