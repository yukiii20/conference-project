# Code review coverage (file by file)

Audit date 2026-12-20, branch `conference-features` (local; nothing pushed or merged). It records which source files have
and have not received a direct code review, and what each review found and fixed. Per-file state lives in
`docs/code-review/coverage.tsv`; this file is generated from it by `python scripts/docs/code-review-coverage.py render`.

**Resources:** the computer had 0.6–0.9 GB free memory throughout, below the 1.2 GB floor for even light test runs.
Every fix was checked with `php -l` (backend) only. **No PHPUnit, tsc, ESLint, Vitest, contract or browser run was
possible.** All of them are pending in FINAL_CONFERENCE_FEATURES_TEST_PLAN.md (steps 2–6, 12, 14–16, 21).

## Scope and method

- **Active scope** (the percentage below): backend runtime (`backend-php/app`, bootstrap, config, routes, entry), frontend
  runtime (`src/`, `index.html`), database (`database-schema/`), configuration, infrastructure (Docker, compose, CI,
  monitoring) and Docker operations automation.
- **Listed separately, not in the percentage:** test code ({{TESTS}} files: PHPUnit, Playwright, Vitest, lab and contract
  tooling).
- **Excluded:** retired code (`server/`, Node/VPS deployment files, `start.bat`), the stopped XAMPP fallback, generated
  JSON, reference data, fonts and placeholders, documentation and the demo-video tooling, plus `node_modules`, `vendor`,
  build output and backups (not tracked). Counts: {{OTHER}}.
- **Status values:**
  - `full`: every line read in this audit.
  - `targeted`: security- and data-relevant code located by search and read in context. Applies to long UI files and
    configuration; the remainder was not read.
  - `earlier-full`: a line-by-line review documented earlier (2026-12-19 or 2026-12-20), with the file unchanged since
    apart from noted fixes.
  - `earlier-partial`: an earlier review covered only parts.
  - `not-reviewed`: covered only by a pattern or safety scan, or by automated evidence.

  Only `full`, `targeted` and `earlier-full` count as **directly reviewed**. A passing test or scanner never counts.

## Coverage

{{SUMMARY}}

Of the directly reviewed lines, **27,932 were read in full** (34.5 % of active lines). 16,580 were targeted reads.
By scope:

| Scope | Files directly reviewed |
|---|---|
| Backend | **243 of 243 (100 %)**; 214 in full |
| Frontend | 72 of 261 (27.6 %): all of `src/lib`, the guards, auth/token pages, the upload/viewer components, every page with an HTML/iframe/storage/open sink |
| Infrastructure | 21 of 27 |
| Configuration | 4 of 8 |
| Database | 1 of 19 (the schema; the change files are covered by automated rehearsal evidence only) |
| Automation | 0 of 26 (safety scan only) |

**Residual (not reviewed):**
- 185 frontend pages and components (30,767 lines), covered by a pattern scan only. The scan checked: no HTML sinks; no
  writes outside the API client; no unencoded route parameters in API paths; balanced listeners, intervals, observers
  and object URLs. React 19.3 also blocks `javascript:` URLs.
- The operations scripts (`scalable.ps1`, `cms-common.ps1`, `db-hardening.ps1` and others), covered by a safety scan only.
- The 15 database change files, covered by checksums, rehearsal and round-trip evidence.

These are the remaining review risk; frontend authorization is display-only (the server enforces it).

## Findings (24; fixes applied for 20)

| ID | Severity | File(s) | Defect | Fix |
|---|---|---|---|---|
| CR-2 | Medium | Me/MeRoutes | `photo_path` is client-settable; replacing or removing a photo deleted the named public file (any logo, speaker photo or avatar) | delete only `avatars/<own id>/…` |
| CR-3 | Medium | Invitations/InvitationService | accepting an invitation did not verify the address, so a new account was refused at its next sign-in | `markVerified` in the accept transaction |
| CR-8 | Medium | Storage/RasterImage | 268M-pixel cap: a small PNG could exhaust worker memory (two at once over the container limit) | refuse > 25 MP before decoding |
| CR-18 | Medium | Announcements/AnnouncementService | public announcement feed (home page, no sign-in) listed announcements addressed only to reviewers, staff or the audience, and those of draft/archived conferences | audience `all`, published, non-archived only |
| CR-19 | Medium | Certificates/CertificateService | template `signature_path` accepted any key; replacing or removing a signature deleted that public file (cross-conference); lost update on signatures | own-prefix keys only; template row `FOR UPDATE` |
| CR-21 | Medium | FileViewerModal (+ lib/docxLinks) | stored XSS on click: `javascript:` links in an author's Word file ran in a convenor's or reviewer's session (page CSP has no `script-src`) | only http(s)/mailto/# links kept |
| CR-10 | Low/Medium | Submissions/DocumentMetadata | Office metadata stripping decompressed every part with no size check (zip bomb) | refuse parts > 64 MB |
| CR-17 | Low/Medium | Schedule/ScheduleService, Routes | a session chair could mark other sessions' talks presented or absent (changes paper status) | presentation must belong to the authorised session |
| CR-1 | Low | AuthRoutes, RateLimit | `/change-password` had no rate limit | 10 per 15 min per user |
| CR-9 | Low | Submissions/SubmissionService | per-author submission limit could be exceeded by simultaneous creates | author row `FOR UPDATE` |
| CR-11 | Low | Registration/RegistrationCore | a removed attendee could re-register through `POST /:id/register` and get a ticket | refusal on every path |
| CR-12 | Low | Admin/AdminUserMutationRoutes | anonymisation left the user's photo publicly served | own avatar deleted after commit |
| CR-13 | Low | Admin/AdminUserMutationRoutes | any administrator could reactivate an administrator a super administrator had locked | same super-admin rule as locking |
| CR-14 | Low | AdminRoutes, ManageValidation | unknown time zone stored (later 500s); impossible dates gave 500 | known zone, real `YYYY-MM-DD` |
| CR-15 | Low | Analytics/AnalyticsRoutes, Service | unbounded date range (memory) and impossible dates (500) | real dates, ≤ 3 years |
| CR-16 | Low | Schedule/ScheduleService | a session could reference another conference's slot (FK not composite) | slot checked against the conference |
| CR-20 | Low | Audience/AudienceReport | "certificate eligible" ignored required sessions | same evidence as issuance |
| CR-22 | Low | lib/authContext | sign-out left the offline ticket copy (QR credential) on shared devices | sign-out clears saved tickets |
| CR-23 | Low | pages/SessionTimerPage | decoded route params in API paths (client-side path traversal) | UUID-only params |
| CR-24 | Low | components/ImageUpload | the only writes outside the API client lacked the view-as header, so read-only view-as could change images | header added |
| CR-4 | Info | Auth/AuthValidation | `PATCH /api/auth/profile` clears omitted text fields (Node contract; the UI uses `/api/me/profile`) | none |
| CR-5 | Info | Auth/AuthService | any platform admin is super admin while no super_admin exists (bootstrap) | none |
| CR-6 | Info | Auth/AuthService | forgot-password timing differs for existing accounts (rate-limited) | none |
| CR-7 | Info | Support/ConferenceEnded | conferences end at midnight Nepal time, not in their own zone (documented rule) | owner decision |

Further informational notes (not defects requiring change) are in the per-file rows:
- `email.read` can retry failed email
- committee user lookup by email
- `support_email` hard-coded default
- floating Caddy tag
- no `script-src` in the page CSP
- the internal fpm-status relay
- badge `ids` filter not limited to confirmed registrations
- abstract-book time zone
- orphaned PDFs on rollback

Behavioural differences from the Node reference are recorded in PARITY_REPORT.md (CR-1, 2, 3, 8, 11, 14, 15, 17, 18).

**Regression tests added** (not yet run):
- `FailedLoginCounterTest` (DBE-1, earlier)
- `OwnAvatarGuardTest`
- `RasterImagePixelLimitTest`
- `src/lib/docxLinks.test.ts`
- `src/lib/forgetSavedTickets.test.ts`

## Critical workflows traced across layers

1. **Sign-in and sessions.** Hashed cookie session (`Session`) → `Guards`/`SessionScope` (conference-bound paths) →
   permission → audit. Gaps found: rate limit CR-1; invitation verification CR-3.
2. **Submission to decision.** Upload (type sniffed, metadata stripped, private key) → reviewer download (active
   assignment, blind names) → decision (row lock) → `EmailQueue` → worker (`SKIP LOCKED` claim, quota) → provider.
   Gaps found: CR-9, CR-10.
3. **Registration to certificate.** Counter-numbered registration → QR ticket → check-in (`txRetry`, unique keys) →
   LiveCache summary (Redis, falls back to MySQL) → eligibility → PDF in private storage → public verification
   (rate-limited). Gaps found: CR-11, CR-20, CR-22.
4. **Live Q&A and polls.** Write → `LiveCache::forget` after commit; 2 s shared entries holding approved/aggregate data
   only (reviewed 12-19, re-checked).
5. **Public images.** `RasterImage` re-encode → public bucket → `/files/public` (no SVG). Gaps found: CR-2, CR-8,
   CR-12, CR-19.
6. **Admin view-as.** Header on every client write → refused by the kernel. Gap found: CR-24.
7. **Programme.** Sessions and chairs → presentation marking. Gaps found: CR-16, CR-17, CR-23.
8. **Public data.** Conference page, announcement feed, abstracts, archive. Gap found: CR-18.

## Dependencies (audited separately)

Direct dependencies:
- frontend: React 19.3, react-router-dom 7.18, zod 4, docx-preview 0.3.6, zxing, recharts
- backend: Laravel 12, TCPDF 7, php-qrcode 6, PhpSpreadsheet 5, symfony/html-sanitizer 7.4, flysystem-s3 3

docx-preview does not sanitise hyperlink targets; CR-21 handles that in the app.

Not run (memory/network): `composer audit`, `npm audit --omit=dev`, and Trivy on fresh images (plan step 8). Last
recorded results: composer audit 0, npm audit 0 (12-02/12-08). Images were pinned 12-19 (A-2); the production Caddy
image is not pinned.

## Pending verification (all fixes)

| Fix | Check | Plan step |
|---|---|---|
| backend fixes | PHPUnit (expected 108 + 3 new tests = 111) | 6 |
| backend fixes | feature API suite | 12 |
| backend fixes | contract suite with the PARITY notes | 21 |
| frontend fixes | `npx tsc -b`, `npm run lint`, `npm test` | 2–4 |
| all | browser specs | 14–16 |
| CR-21 | preview a DOCX containing a `javascript:` link | 17 (manual) |
| CR-8 | upload a > 25 MP image | 17 (manual) |
| CR-24 | change an image in view-as (expect 403) | 17 (manual) |

## Per-file table
