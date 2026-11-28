# PHP Backend API Parity Report

Last updated: 2026-11-28

## Current status

**Phases 2–4, Phase 5 role requests, tracks, deadlines and settings, and both email-log reads are verified (55/368).**

| Scope | PHP status | Verification |
|---|---|---|
| Laravel routing and compatibility bridge | Catch-all delegates to the Express-compatible kernel; route order, case-insensitive matching, trailing slash, and `HEAD` behavior have unit coverage. | PHPUnit foundation suite passed: 12 tests, 36 assertions (including DB-independent session-init and JSON tests). |
| Global middleware | Laravel CORS, body-size, and body-transform middleware are excluded where the compatibility kernel owns that behavior. A namespace mismatch for `ValidatePostSize` was fixed and regression-tested. | Middleware-stack assertion plus HTTP feature checks. |
| CORS and request guards | Preflight headers and state-changing cross-origin rejection are covered. | PHPUnit feature tests. |
| Validation and error responses | Validation middleware data replacement, field-level 400 shape, malformed JSON 500 shape, and HTML 404 behavior are covered. | PHPUnit unit and feature tests. |
| Auth validation schemas | Available `samples.auth.json` inputs were expanded to 1,714 cases; PHP and Node outcomes matched in all cases. | `1714/1714` identical. |
| Phase 2 authentication | PHP auth routes and service preserve bcrypt verification, registration, login/admin login, account lockout, session creation/revocation, profile updates, password reset, role requests and invitation-token acceptance. | 58/58 auth contract requests identical; database effect comparison passed for user, audit, email queue, role-request, membership and session records. |
| Phase 2 public invitations | Implemented token preview, accept and decline against `conference_invitations`; locked re-check and state/expiry handling are transactional. New-account password setup and existing-account password proof are covered. | 13/13 invitation contract requests identical; database effects matched. Concurrent acceptance yielded one 200 and one identical 410 single-use response per backend. |
| Phase 3 `me` | Verified GET/PATCH profile, POST/DELETE photo, GET notifications, POST single read and read-all, GET chair sessions and GET certificates. Photos use the planned GD center crop. | 35/35 profile, photo, notification and scoped-read comparisons. Profile, audit and notification DB effects matched. The original notifications browser test and the nine-route browser verification passed. |
| Phase 3 `platformSettings` | Verified `GET /api/platform-settings`, `GET /api/admin/platform-settings` and `PATCH /api/admin/platform-settings`. | 10/10 HTTP requests, including invalid fields and forbidden staff reads/writes. Persisted settings and audit values matched. Unchanged Playwright settings spec passed against PHP. |
| Notification prerequisites | Verified `GET /api/conferences/public`, `GET /api/conferences/:slug`, `GET /api/conferences/:id/role-requests`, `POST /api/role-requests/:id/approve`, `GET /api/conferences/:id/email-log`, and `GET /api/admin/email-log`. | 31/31 contract steps, including a concurrent approval against two PHP servers. Approval, membership, audit, email and notification rows matched. Unchanged notification browser test passed. |
| Phase 4 additional conference routes | Verified public deadlines, public track count and public stats, management details/update, and logo/banner upload and removal. | 39/39 steps, conference row and seven audit rows matched. Browser checked homepage aggregates and deadlines, and the unchanged edit and logo upload tests passed. Image files were checked for format, dimensions, EXIF orientation/stripping and removal. |
| Phase 5 role-request rejection | Verified `POST /api/role-requests/:id/reject`, completing the module. | 14/14 steps. Locked concurrent rejection yielded one successful review. The review record, audit, email, notification and absence of membership matched. The browser People tab reflected the rejection. |
| Phase 5 tracks | Verified list, create, reorder, update and set-active routes. | 19/19 steps including concurrent edits, duplicate names, invalid payloads, conference scope and visibility. Two track rows and five audit rows matched. Browser creation and deactivation passed. |
| Phase 5 deadlines | Verified `GET` and `PUT /api/conferences/:id/deadlines`. | 18/18 steps. UTC serialization, permissions, scope, invalid dates, constraint rollback, repeat saves and public visibility matched. Two deadline and three audit rows matched. Unchanged key dates Playwright test passed. |
| Phase 5 settings | Verified `GET` and `PATCH /api/conferences/:id/settings`. | 20/20 steps. Manager and wrong-conference denial, admin bypass, parallel updates, validators and database date behavior matched. One settings row and three audit rows matched. Browser save and reload passed. |
| Supplied schema artifact | Read-only audit found 71 table definitions and all 48 core table names required by the Node doctor, 14 triggers, 71 drops, 14 root definers, no events/data. Reviewed import copy removes drops and adapts definers. | Dedicated database contains 71 tables and the exact 14 expected triggers. |
| DB scope, constraints, transactions and audit effects | MySQL 8.0.46; exact grant set is global USAGE plus `conference_cms_php_test` privileges; 171 FK constraints reference present tables. | Dedicated verification script passed FK rejection, clean rollback, submission history actor capture, audit UPDATE/DELETE protection, and `@app_user_id` reset. No probe rows remain. |
| DB session and value compatibility | PHP connection sets UTC, `utf8mb4`, `utf8mb4_unicode_ci`; MySQL2 Node pool uses UTC and leaves `decimalNumbers` unset. | UTC and Unicode round-trip passed. PHP returned `DECIMAL(12,2)` `1234.50` as a string, matching mysql2's string behavior for DECIMAL. |
| Health endpoint | PHP `/api/health` returned HTTP 200, `database.ok=true`, with expected security/CORS headers. | Live HTTP check passed on port 4200. |
| Authoritative reference exports | CSVs contain 11 roles, 28 permissions, 51 role mappings, seven deadline types, and 30 global templates. Role/permission/deadline keys match historical SQL; audience keys and mappings match Node authorization. | Five exports imported repeatedly into the isolated DB with zero orphan mappings. HEX subject/body values decoded as valid UTF-8 and persisted-template hashes matched source. Audience grants: attendee has five self-service codes; convenor and manager have `audience.moderate`. `database/09_audience.sql` remains absent from checkout and history. |
| Remaining modules, files, exports and background jobs | Incomplete or not yet verified. The historical audience legacy-registration backfill remains intentionally unimplemented because its canonical SQL is unavailable. | Not verified. |

## Parity gates

For each migrated module, compare representative Node and PHP requests, response status/body/headers/cookies/files, and resulting database state. Run unchanged Playwright coverage against PHP after module contract checks. Do not count a route as equivalent before those checks pass; document intentional differences.

Phase 1 database checks pass with `log_bin_trust_function_creators=OFF`; the validated global templates are imported. Phase 2 passed its route and DB-effect contracts. The historical audience backfill is not a Phase 2 auth/invitation prerequisite: registration and invitation acceptance create memberships directly; legacy-registration backfill parity still requires the canonical SQL. Contract fixtures were inserted only into `conference_cms_php_test`; no source DB or `conference_cms_test` was accessed.

## Verification limits

- PHP 8.3.37 and Composer 2.11.3 are available. PHP syntax checks passed for all 106 files outside `vendor/`; Composer validation passed.
- Existing PHP suite passed: 12 tests / 36 assertions. The Phase 1 database verifier passed against the dedicated test DB and rolled its probes back.
- Phase 2 auth and invitation contracts passed 71/71 response comparisons, with separate DB-effect comparisons and a concurrent single-use acceptance test. Full 368-route contract coverage remains pending.
- Phase 3 contracts passed 38/38 HTTP requests. Photo verification compares format and 512 × 512 dimensions, with a follow-up GET confirming removal. PHPUnit passed 23 tests / 58 assertions, including 11 new route authorization cases.
- Phase 3 final regression passed 45/45 requests, including the positive scoped chair-session and certificate cases, and invalid photo field, MIME and size cases. Photo upload at the size limit reaches MIME validation. One byte over the limit is rejected by the size check. The original upload 401 cause remains unconfirmed.
- `backend-php/.env` was parsed in memory without printing secrets. Connection and grant checks confirmed loopback + `conference_cms_php_test` + `cms_php_test`, with only global USAGE and database-scoped privileges.
- Schema import and Phase 1 database verification completed. Five authoritative reference exports are imported, including all 30 global templates. Synthetic auth/invitation contract fixtures are present in the isolated PHP test database; seed scripts are insert-only and require fresh stamps. The source database was not accessed by this agent.
- Docker, qpdf, and Poppler verification remain outstanding.
