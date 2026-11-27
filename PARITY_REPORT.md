# PHP Backend API Parity Report

Last updated: 2026-11-27

## Current status

**No API parity is claimed.** The target inventory is 368 routes; verified equivalent routes remain **0/368**. Foundation tests and schema-validation comparisons verify shared infrastructure only; they do not establish endpoint parity.

| Scope | PHP status | Verification |
|---|---|---|
| Laravel routing and compatibility bridge | Catch-all delegates to the Express-compatible kernel; route order, case-insensitive matching, trailing slash, and `HEAD` behavior have unit coverage. | PHPUnit foundation suite passed: 12 tests, 36 assertions (including DB-independent session-init and JSON tests). |
| Global middleware | Laravel CORS, body-size, and body-transform middleware are excluded where the compatibility kernel owns that behavior. A namespace mismatch for `ValidatePostSize` was fixed and regression-tested. | Middleware-stack assertion plus HTTP feature checks. |
| CORS and request guards | Preflight headers and state-changing cross-origin rejection are covered. | PHPUnit feature tests. |
| Validation and error responses | Validation middleware data replacement, field-level 400 shape, malformed JSON 500 shape, and HTML 404 behavior are covered. | PHPUnit unit and feature tests. |
| Auth validation schemas | Available `samples.auth.json` inputs were expanded to 1,714 cases; PHP and Node outcomes matched in all cases. | `1714/1714` identical. |
| Supplied schema artifact | Read-only audit found 71 table definitions and all 48 core table names required by the Node doctor, 14 triggers, 71 drops, 14 root definers, no events/data. Reviewed import copy removes drops and adapts definers. | Dedicated database contains 71 tables and the exact 14 expected triggers. |
| DB scope, constraints, transactions and audit effects | MySQL 8.0.46; exact grant set is global USAGE plus `conference_cms_php_test` privileges; 171 FK constraints reference present tables. | Dedicated verification script passed FK rejection, clean rollback, submission history actor capture, audit UPDATE/DELETE protection, and `@app_user_id` reset. No probe rows remain. |
| DB session and value compatibility | PHP connection sets UTC, `utf8mb4`, `utf8mb4_unicode_ci`; MySQL2 Node pool uses UTC and leaves `decimalNumbers` unset. | UTC and Unicode round-trip passed. PHP returned `DECIMAL(12,2)` `1234.50` as a string, matching mysql2's string behavior for DECIMAL. |
| Health endpoint | PHP `/api/health` returned HTTP 200, `database.ok=true`, with expected security/CORS headers. | Live HTTP check passed on port 4200. |
| Authoritative reference exports | CSVs contain 11 roles, 28 permissions, 51 role mappings, seven deadline types, and 30 global templates. Role/permission/deadline keys match historical SQL; audience keys and mappings match Node authorization. | Five exports imported repeatedly into the isolated DB with zero orphan mappings. HEX subject/body values decoded as valid UTF-8 and persisted-template hashes matched source. Audience grants: attendee has five self-service codes; convenor and manager have `audience.moderate`. `database/09_audience.sql` remains absent from checkout and history. |
| Auth, permissions, files, exports, jobs and database effects | Feature implementations are partial; no complete Node/PHP contract or database comparison has run. | Not verified. |

## Parity gates

For each migrated module, compare representative Node and PHP requests, response status/body/headers/cookies/files, and resulting database state. Run unchanged Playwright coverage against PHP after module contract checks. Do not count a route as equivalent before those checks pass; document intentional differences.

Phase 1 database checks now pass with `log_bin_trust_function_creators=OFF`. The validated global templates are imported. The historical audience backfill is not a Phase 2 auth/invitation prerequisite: signup and invitation acceptance create memberships directly; audience parity for legacy-registration backfill still requires the canonical SQL. Full auth/invitation contract parity has not yet run because the available scenario harness/seed path targets the forbidden old `conference_cms_test`; a safe PHP-test-only fixture strategy is needed. No source DB or old test DB was accessed.

## Verification limits

- PHP 8.3.37 and Composer 2.11.3 are available. PHP syntax checks passed for all 106 files outside `vendor/`; Composer validation passed.
- Existing PHP suite passed: 12 tests / 36 assertions. The Phase 1 database verifier passed against the dedicated test DB and rolled its probes back.
- The complete API contract runner was not run: the current scenario runner requires fixtures and the existing seed/harness contains a hard-coded `conference_cms_test` target, which is prohibited. The HEX templates now satisfy the data prerequisite. Only `conference_cms_php_test` was contacted by PHP tools.
- `backend-php/.env` was parsed in memory without printing secrets. Connection and grant checks confirmed loopback + `conference_cms_php_test` + `cms_php_test`, with only global USAGE and database-scoped privileges.
- Schema import and Phase 1 database verification completed. Five authoritative reference exports are imported, including all 30 global templates. No synthetic module fixtures have been created. The source database was not accessed by this agent.
- Docker, qpdf, and Poppler verification remain outstanding.
