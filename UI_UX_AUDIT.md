# UI/UX audit, 2026-12-05

How it was done: the frontend code was read where problems could be located statically, and measured where they could
not. Three repeatable tools run against the **test copy** (synthetic data, http://localhost:8090):

| Tool | What it checks |
|---|---|
| `scripts/ui-ux/probe.mjs before\|after` | Screenshots of six failure or slow situations (simulated in the browser; the server is not changed) |
| `scripts/ui-ux/failure-sweep.mjs` | Opens every menu page for convenor, author, reviewer and super admin while every data request fails, and lists pages that then claim there is nothing to show |
| `scripts/ui-ux/a11y-audit.mjs` | axe-core 4.14 (WCAG 2.0, 2.1 and 2.2 A and AA rules) on 19 pages for 5 kinds of visitor |

The existing frontend was already in good shape on much of the checklist, so those items were left alone: skeleton loaders
(45 components), a loading state on the shared Button (108 uses), debounced server searches, a request cache with
deduplication, accessible modals (focus moves in and back, Tab stays inside, Escape, scroll lock, cannot be closed while a
confirmed action runs), confirmation dialogs for destructive actions (34 components), an unsaved-changes guard in the
convenor area, and sign-in limit messages.

## Problems found

| # | Problem | Where | Priority |
|---|---|---|---|
| 1 | A list that failed to load showed the error **and** "No ... yet" underneath, which is false | 8 pages: papers, rooms, time slots, sessions, announcements, certificates, notifications (author and reviewer) | High |
| 2 | An ended session gave each page its own "sign in" error, with no way to sign in again | Every signed-in page | High |
| 3 | A request without an answer kept skeletons or a spinner forever | Every page that loads data | High |
| 4 | No connection, or a server restart (502/503/504 from the load balancer), produced only "Something went wrong" or "Failed to fetch" | Every page; some screens showed the browser's raw text | High |
| 5 | Paper, material and receipt uploads showed no progress (papers up to 20 MB, materials 25 MB) | Author papers, organiser materials, participant receipts | High |
| 6 | A failed full-paper or slides upload showed its error under the abstract field, far from the button; abstract errors appeared twice | Author paper page | Medium |
| 7 | A slower, older search answer could replace a newer one | Members, registrations, users, reviewer bidding, abstracts, audience feedback | Medium |
| 8 | The slow-request banner said "Waking up the server…" (from a free hosting plan the app no longer uses) and covered the page header | Every page | Medium |
| 9 | The crash page showed the raw exception text to visitors | Error page | Medium |
| 10 | Text contrast below 4.5:1: sidebar headings (3.2:1), footer credit (3.2:1), conference page secondary text (3.0-3.9:1) | Every signed-in page; public conference page | Medium |
| 11 | Form fields without a name for screen readers (labels not connected, or no label) | Papers filters, event page (rooms, time slots, sessions, chairs), announcements, paper review panel | Medium (axe: critical) |
| 12 | Spoken names that leave out the visible text: search button, notification bell | Every signed-in page | Low |
| 13 | Show-password button on the administrator sign-in only 18 px wide | Administrator sign-in | Low |
| 14 | Five save or create buttons showed no spinner while working | Rooms, time slots, sessions, certificate templates, certificate generation | Low |
| 15 | A successful paper upload gave no confirmation | Author paper page | Low |

axe before the changes: 104 findings in 5 rules (contrast 57, name mismatch 27, unlabelled fields 13, unnamed selects 6,
small target 1). Detail: `docs/images/ui-ux/a11y-before.json`.

## Not changed, needs your decision

- **Role chip in the header** ("Convenor", "Author"): gold-ink text on gold-soft background, 4.28:1 at 12 px (4.5:1
  needed). Fixing it means changing those brand colours, for example darker text on the chip. Not changed.
- **Sign-up role cards:** axe asks for the hint text to be part of the button's name. The name is the role ("Author") and
  the hint is read as its description, which meets WCAG 2.5.3; five browser tests rely on that name. Kept.
- The unsaved-changes warning exists in the convenor area only. Other long forms (author paper, profile) keep what was typed
  when a save fails, but do not warn when leaving.
- Tables on phones scroll sideways rather than turning into cards (the responsive tests confirm there is no page overflow at
  320-1440 px).
