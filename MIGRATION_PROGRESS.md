# PHP Backend Migration Progress

Last updated: 2026-11-27

## Status

**Phases 1 and 2 are verified.** `conference_cms_php_test` retains 71 tables and the exact 14 expected triggers; database foundation checks and reference data are verified. Authentication and public invitation routes passed 71/71 contract requests across all 18 Phase 2 endpoints, plus concurrent single-use invitation acceptance and database-effect comparisons. The historical audience backfill remains an explicit blocker for legacy audience-registration backfill parity only. The Node backend and React frontend were not changed.

| Phase | Status | Evidence |
|---|---|---|
| 0 — inventory and migration plan | Complete | Route inventory and migration plan remain in `PHP_MIGRATION_PLAN.md`. |
| 1A — schema review and isolated import | Verified | Before resume: five expected tables and zero triggers. Reviewed non-destructive resume ran as `cms_php_test`; `scripts/verify-phase1-database.php` confirmed 71 tables and exact 14-trigger set. |
| 1B — Laravel HTTP foundation | Verified | 12 PHPUnit tests / 36 assertions cover HTTP compatibility, connection session initialization, and JSON shapes. |
| 1C — PHP / Composer | Verified | PHP 8.3.37; Composer 2.11.3. All 106 PHP files outside `vendor/` passed `php -l`; `composer validate --no-check-publish --no-interaction` passed. |
| 1D — validation contract probe | Verified for available auth samples | Zod probe: 1,714 generated cases, 1,714 identical Node/PHP results. The full API contract still requires running services and an isolated database. |
| 1E — database connectivity and grants | Verified | MySQL 8.0.46 at `127.0.0.1:3306`; `SHOW GRANTS` returned only global USAGE and ALL PRIVILEGES scoped to `conference_cms_php_test`. Server trust setting was verified OFF. |
| 1F — transaction, constraints, UTC/collation, audit and health | Verified | 171 FK constraints found with no missing referenced tables; enabled FK enforcement rejected an invalid reference. Transaction rollback left no probe rows. Submission history trigger recorded `@app_user_id`; audit UPDATE/DELETE triggers rejected changes; actor variable was cleared before connection reuse. UTC, utf8mb4/Unicode round-trip, `utf8mb4_unicode_ci`, and DECIMAL strings passed. `/api/health` returned 200. |
| 2 — authentication and invitations | Verified | All 18 inventory routes exercised in 71 Node/PHP contract requests: 71/71 identical. Database effect comparison passed for users, audit rows, email queue rows, role requests, memberships and sessions. Expired/revoked sessions, expired/cancelled/used invitation links, existing-account password proof, and concurrent single-use acceptance were covered. |
| 3 — me and platform settings | In progress | Next approved plan step. No routes are counted as verified until feature and contract gates pass. |
| 4–16 — remaining modules | Not started / partial existing code | Follow `PHP_MIGRATION_PLAN.md` order; each step requires contracts before advancing. |

## Foundation fixes in this checkpoint

- Removed Laravel's `ValidatePostSize` middleware using its actual `Illuminate\\Http` namespace; a regression test checks the global middleware stack.
- Populated the Laravel response adapter's test-visible body and headers while preserving the raw output path for production and avoiding eager consumption of streamed bodies.
- Added database-independent PHPUnit coverage for router registration order, case-insensitive and trailing-slash matching, `HEAD`, malformed route parameters, request validation, error formatting, CORS, origin rejection, and unknown routes.
- PHPUnit uses inert test-only database settings. The foundation test suite does not make a database connection. A temporary empty `.env` was used for the run to avoid Laravel's missing-file warning; it was removed afterward.

## Remaining safe work and blocker

The schema resume completed after the user temporarily enabled `log_bin_trust_function_creators`; it is now OFF. The pre-resume state was five expected tables and zero triggers. The restricted principal imported the reviewed resume file explicitly on `conference_cms_php_test`; the Phase 1 verifier confirmed 71 tables and all 14 expected triggers.

The manually exported roles, permissions, role-permission mappings, deadlines, and templates were compared with historical SQL and Node source. The importer validates strict RFC CSV and decodes `email_templates_hex.csv` fields as UTF-8, rejects malformed/blank/sensitive-looking values, and prefers that source over the earlier malformed plaintext CSV. Five authoritative exports imported repeatably into the dedicated database: 11 roles, 28 permissions, 51 mappings, seven deadline types, and 30 global email templates. There are zero orphan links. The six audience permission codes and seven grants match the Node matrix: `attendee` has five audience self-service grants; `convenor` and `manager` have `audience.moderate`.

The missing `database/09_audience.sql` is absent from the checkout and all Git history. `audienceSignup.test.ts` documents idempotent `INSERT IGNORE INTO conference_members`; its fixture shows a confirmed legacy registration receives an active `attendee` membership and a cancelled registration does not, after running twice. It does not establish the complete SQL, treatment of pending/waitlisted statuses, joins, audit/actor fields, or conflict behavior. No SQL has been inferred. Obtain the canonical migration before implementing or claiming backfill parity.

The export directory is excluded in the tracked root `.gitignore`; never add the CSV exports. `backend-php/scripts/import-reference-data.php` strictly validates input and performs only scoped transactional upserts. See `PHP_REFERENCE_EXPORT_GUIDE.md` for export and template re-export instructions. Never connect to `conference_cms` or `conference_cms_test`.

Phase 1 database verification is reproducible with `cd backend-php; php scripts/verify-phase1-database.php`; the script refuses any database except `conference_cms_php_test` and rolls all write probes back. It confirmed MySQL 8.0.46, 71 tables, all 14 expected triggers, exactly 171 FK constraints, scoped grants, `log_bin_trust_function_creators=OFF`, FK enforcement, rollback, audit trigger protection, status history actor propagation and cleanup, UTC, utf8mb4, and DECIMAL(12,2) string compatibility. Node's mysql2 pool does not enable `decimalNumbers`; PHP preserves `1234.50` as a string, matching the existing Node JSON contract.

After template import, the complete DB foundation verifier passed again: 71 tables, 14 triggers, 171 FKs, transactions/rollback, actor audit behavior, UTC, utf8mb4, DECIMAL string compatibility, and restricted grants. Repeat import yielded the expected counts. PHPUnit passed 12 tests / 36 assertions; lint passed for 106 PHP files outside `vendor`; Composer validation passed; auth validation parity passed 1,714/1,714. PHPUnit emits the expected malformed-JSON error stack from its compatibility test. No API module is marked verified. Contract execution remains blocked until a safe isolated fixture strategy replaces the harness's hard-coded old test database target. Docker, qpdf, and Poppler checks remain outstanding.

The missing historical `database/09_audience.sql` backfill is not a prerequisite for Phase 2 authentication or invitation flows: Node's auth registration and invitation acceptance write membership rows as part of their own flows. The backfill concerns existing legacy registrations and must remain unimplemented until its canonical definition is recovered. This separate blocker does not block Phase 3.

## Email timeout safety decision

For a timed-out or connection-lost provider call with unknown delivery outcome, persist a terminal failed record using existing retry fields and an uncertainty message. Do not automatically requeue; return an explicit failed outcome. Definitive provider rejection follows the normal bounded retry policy. This avoids automatic duplicate sends when the provider accepted a message but its response was lost.

Phase 2 implementation details: added the public invitation GET/accept/decline API and its transactionally locked token service, preserving one-time use, expiry/state errors, existing-account password proof and new-account password creation. Added a safe Node/PHP contract setup path that reads credentials only from ackend-php/.env, enforces the PHP-test database and grants, and inserts isolated fixtures without deletes or overwrites. The contract scripts leave synthetic test fixtures in conference_cms_php_test; each rerun must use a fresh lowercase alphanumeric stamp.
# Phase 3 continuation checkpoint — 2026-11-27

Checkpoint at latest verified local commit `1fec4f4`; branch remains `php-backend`. The worktree contains unrelated user changes in the two npm lockfiles plus pre-existing Docker/schema artifacts. Do not stage or alter those items. The new Phase 3 PHP module and contract files are also uncommitted because the phase has not passed its mandatory verification gate.

Implemented Phase 3 slices under `backend-php/app/Modules/Me/` and `PlatformSettings/`: profile read/update, profile photo processing with the planned center crop, notifications list/read/read-all, chair sessions, certificate listing, and public/admin platform settings. New contract scenarios compare user profile/notification/read-only endpoints and platform settings with Node. Results: profile scenario 11/11 response comparisons; settings scenario 6/6 response comparisons. A profile-photo scenario remains failing (4/5); Node reported an unexpected 401 on the upload request where the test expected 200. Do not count photo upload as verified. `notifications/:id/read` has not yet been contract tested. Database-effect comparisons for Phase 3 profile/settings changes have not been added.

The profile photo implementation uses GD, validates the actual raster MIME, strips metadata by re-encoding, and center-crops to 512px as allowed by the approved plan. It has not passed upload contract verification. PHP local server compression also differs from Node for large responses; contract harness now compares decoded bodies and excludes transport compression headers (`content-encoding`, `content-length`). Production gzip remains the configured proxy's responsibility.

Latest verification: Phase 1 DB verifier passed again (71 tables, 14 triggers, 171 FKs, restricted grants, UTC/UTF-8, DECIMAL, rollback, audit actor and FK probes); Composer validation passed; PHPUnit 12 tests / 36 assertions passed; lint passed for 101 PHP files. The new settings scenario's six response comparisons passed. Do not advance to Phase 4 or mark Phase 3 complete until platform/photo/notification contracts, DB effect checks, authorization cases and PHPUnit coverage pass. Historical `database/09_audience.sql` remains independently blocked only for legacy audience registration backfill parity.

## Phase 3 continuation — 2026-11-28

Recovered the uncommitted Phase 3 implementation and tests at `1fec4f4` on `php-backend`. The previous upload 401 did not recur with a fresh, explicitly checked login. Both APIs returned 200 for upload, served a 512 × 512 PNG, cleared the stored photo path, and returned 404 for the removed image. PHP photo removal now passes the relative storage key to the storage driver. The Node and PHP scenarios use distinct synthetic accounts to avoid cross-backend effects on the shared test database.

The Phase 3 HTTP contracts passed 38/38 requests with matched test mode and client origin. Database comparisons matched one profile row, four profile/photo audit rows, three notification rows, and one audited platform settings update per backend. PHPUnit passed 23 tests / 58 assertions, including 11 protected-route cases. Composer validation and PHP lint for the Phase 3 files passed. The unchanged Playwright platform settings test passed through Vite and the PHP API.

Platform settings passed its module gate (three endpoints). The unchanged notification browser spec timed out before author signup rendered. PHP returns 404 for `GET /api/conferences/e2e-conf`, which the signup screen needs. The spec also exercises role approval and email views from later phases. The nine `me` endpoints remain outside the verified count because the browser gate cannot pass in plan order with those dependencies missing. Verified total is 21/368. The canonical historical audience backfill SQL is still unavailable.

## Approved notification dependency checkpoint — 2026-11-28

Implemented and verified six prerequisite endpoints in the approved order. The notification spec passed unchanged against PHP (22.3 s) after the original 404 was resolved by the two public conference reads. One earlier run reached the signup conference picker before preselection completed. The new contract passed 31/31, including draft and missing lookup, anonymous denials, incorrect-conference sessions, insufficient roles, invalid filters, duplicate approval, and a two-server PHP approval race with one 200 and one 400. Separate Node/PHP fixture rows matched for approval, membership, audit, email and notification effects.

Verified coverage is 27/368. The `me` browser gate has passed for listing and single-read through the unchanged notification test. Broader Phase 3 browser coverage and final regression checks are pending. For a contract rerun, start Node on 4100 and PHP on 4200 and 4201 with test mode, the same client origin, and isolated loopback database settings. Use a fresh `STAMP`, seed `zn<STAMP>0` and `zp<STAMP>0` using `seed-notification-dependencies-contract.php`, set `PHP_PEER_BASE=http://127.0.0.1:4201`, run scenario `34-notification-dependencies.mjs`, then run `dbcompare.mjs` with those two markers and `notificationDependencies`.

## Phase 3 verified — 2026-11-28

Commit `1dcd009` verified the six prerequisites. The nine `me` routes have passed their gate, bringing verified coverage to 36/368. The Phase 3 HTTP regressions passed 42/42, plus 3/3 nonempty chair-session and certificate checks confirming conference scope, cancelled-session exclusion and certificate release gating. Profile, audit, notification and platform settings database checks matched. PHPUnit passed 23 tests / 58 assertions. Composer validation passed. The unchanged notifications and platform settings Playwright tests passed, along with the separate browser contract for all nine `me` routes.

For the Phase 3 browser contract, seed a fresh lowercase marker with `php backend-php/scripts/seed-me-notifications-contract.php <marker> --read-fixtures`. Set `PHP_ME_BROWSER_STAMP` to that marker. Run scenario `35-me-read-scope.mjs` against the paired APIs and `npm exec -- playwright test --config=backend-php/tests/browser/playwright.config.ts --output=test-results/php-me` through Vite on port 5273. Resume the remaining Phase 4 conference routes. The historical audience backfill remains independently blocked.

## Phase 4 verified — 2026-11-28

Phase 3 was committed at `e976df2`. Phase 4 is complete and verified coverage is 45/368. The remaining nine conference endpoints passed 39/39 contract steps, including invalid filters and uploads, wrong-conference denial, parallel duplicate edits, image replacement/removal, stored path removal, dimensions and JPEG orientation with EXIF stripped. The conference and seven audit records matched. The public homepage browser contract and the two original conference edit/logo Playwright tests passed. The shared raster processor also passed the 12-step profile photo regression.

For a Phase 4 rerun, seed a fresh marker pair with `seed-notification-dependencies-contract.php` and use the same two-server PHP setup as the notification prerequisites. Run contract scenarios `40-*` and `41-*` and `dbcompare.mjs` with the marker pair and `conferenceManage`. Next, complete the Phase 5 role requests, members, tracks, deadlines and settings. Role-request list and approval already passed in `1dcd009`.

## Phase 5 role requests and tracks verified — 2026-11-28

Phase 4 was committed at `63c34df`. Role-request rejection and all five track routes passed, bringing verified coverage to 51/368. Rejection matched 14/14 contract steps, including simultaneous review through two PHP processes, wrong-conference denial, invalid reasons, and an approval attempt after rejection. The request, absence of membership, audit, email and notification effects matched. Tracks matched 19/19 steps, including parallel duplicate edits, validation, isolation, order, activation and public visibility. Two track rows and five audit rows matched. Dedicated browser tests passed for the People tab's reject workflow and the Tracks tab's create/deactivate workflow.

To rerun, create separate fresh fixture pairs for scenarios `50-*` and `51-*` with `seed-notification-dependencies-contract.php`. Compare with `dbcompare.mjs` using `roleRejection` and `tracks` respectively. For the browser tests, seed two fresh PHP-only fixtures, set their full public slugs in `PHP_ROLE_BROWSER_SLUG` and `PHP_TRACK_BROWSER_SLUG`, and run the matching specs under `backend-php/tests/browser/playwright.config.ts`. Continue with deadlines, settings and members within Phase 5.

## Phase 5 deadlines verified — 2026-11-28

Role-request rejection and tracks were committed in `f8a50c6`. Both deadline routes now pass, taking verified coverage to 53/368. The deadline contract passed 18/18, including permission and scope checks, invalid input, UTC conversion with a Nepal offset, millisecond truncation, parallel repeat saves, and full rollback when a later row violates the database's strict closing-date constraint. Two deadline rows and three audit rows matched. The unchanged Playwright key dates test passed through the homepage's public statistics.

Rerun scenario `52-deadlines.mjs` with a fresh marker pair from `seed-notification-dependencies-contract.php` and the usual two PHP processes. Compare with `dbcompare.mjs` mode `deadlines`. Phase 5 settings and members are next.

## Phase 5 conference settings verified — 2026-11-28

Deadlines were committed in `713f149`. Both conference settings routes passed, bringing verified coverage to 55/368. The settings contract passed 20/20, including manager denial, cross-conference denial, admin access, missing settings, payload normalization, bidding date order and simultaneous updates. A Node comparison established that an invalid date accepted by the original schema is written as SQL NULL. The PHP port reproduces that behavior. One settings row and three audit rows matched. The review-settings browser test saved a change and read it back after reload.

For a settings rerun, seed a fresh pair with `seed-notification-dependencies-contract.php <marker> --manager`. Run `53-conference-settings.mjs` with two PHP processes and compare with `dbcompare.mjs` mode `conferenceSettings`. Set `PHP_SETTINGS_BROWSER_SLUG` to a fresh PHP-only fixture's full slug for the review-settings browser spec. Complete Members next. Its invitation send and resend flows require the planned synchronous email delivery subset from Phase 12.

## Phase 5 verified — 2026-11-28

Settings were committed at `49f5437`. All ten member routes passed, bringing verified coverage to 65/368. The membership contract passed 25/25 and matched two member rows, the reviewer-track association and four audit rows. It exercised status changes, role constraints, literal search, a rollback on duplicate reviewer tracks and parallel role change/removal. The invitation contract passed 20/20 and matched two invitations, three redacted delivery rows and four audit rows. It covered pending membership isolation, duplicate invite, new/existing accounts, resend, conflict after cancellation and parallel cancellation. The Node reference console transport used its test hook to acknowledge messages silently. The PHP test environment used console mode without printing links. The SMTP and Brevo delivery paths still need provider integration verification, tracked in the production-readiness backlog.

The unchanged member invitation browser test and dedicated member edit and invitation resend/cancel tests passed. The invite browser test completed after enabling OPcache for the local PHP servers and distributing browser requests over the two existing loopback PHP processes. There was no change to the browser expectations. PHPUnit passed 25 tests / 62 assertions.

Rerun `54-members.mjs` with a fixture pair seeded with `--manager` and use `dbcompare.mjs` mode `members`. Run `55-member-invitations.mjs` with a different fresh pair and compare in `memberInvitations` mode. Keep both contract PHP processes and the reference process in test/console mode. Start Phase 6 with committees, followed by speakers and supporters. The scheduled email worker, retries and other email routes remain assigned to Phase 12.

## Phase 6 committees verified — 2026-11-28

Phase 5 was committed at `a453a49`. All ten committee routes passed, bringing verified coverage to 75/368. The committee contract passed 30/30 steps, including exact-email lookup, visibility, duplicate rejection, wrong-conference denial, reorder validation and concurrent seat removal. One committee, one retained seat and eleven audit records matched. The unchanged convenor committee test confirmed that an added seat appears on the public page. Rerun `60-committees.mjs` using a fresh dependency fixture pair and `dbcompare.mjs` mode `committees`. Speakers and supporters remain in Phase 6.

## Phase 6 verified — 2026-11-28

Committees were committed at `1f43c87`. The seven speaker routes passed 25/25 contract steps, with one speaker and nine audit rows matching. The eight supporter routes passed 26/26, with two supporter and ten audit rows matching. Both modules passed authenticated and wrong-conference cases, update and reorder validation, concurrent edits/removals, published visibility, image format/dimensions and cleanup after removal. Dedicated browser tests confirmed that adding each kind of entry in the convenor workspace makes it visible on a fresh public page. Verified coverage is 90/368.

For regression, run `61-speakers.mjs` and `62-supporters.mjs` with independent fixture pairs and `dbcompare.mjs` modes `speakers` and `supporters`. Set `PHP_SPEAKER_BROWSER_SLUG` and `PHP_SUPPORTER_BROWSER_SLUG` to fresh PHP fixture slugs when running the browser specs. Continue with Phase 7 submissions. The local `qpdf` and `pdftoppm` executables were still absent when checked. Begin with the independent submission metadata and workflow routes, and hold file anonymization and PDF verification at their respective gates.
