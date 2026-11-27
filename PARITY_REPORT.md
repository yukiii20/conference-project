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
| Supplied schema artifact | Read-only audit found 71 table definitions and all 48 core table names required by the Node doctor, 14 triggers, 71 drops, 14 root definers, no events/data. Reviewed import copy removes drops and adapts definers. | Non-destructive resume import, run as `cms_php_test` explicitly on `conference_cms_php_test`, reported 71 tables and 14 triggers. |
| DB scope, session settings and transactions | MySQL 8.0.46; scoped principal verified as global USAGE plus privileges on `conference_cms_php_test`; PHP DB layer verified UTC, `utf8mb4_unicode_ci`, transaction state and `@app_user_id` set/clear. | Passed against the dedicated test DB. Trigger audit effects remain unverified. |
| Health endpoint | PHP `/api/health` returned HTTP 200, `database.ok=true`, with expected security/CORS headers. | Live HTTP check passed on port 4200. |
| Historical reference seed | Recovered 10 data-only statements from tracked historical SQL: 11 role rows, 22 permission rows, 44 role-permission relationships by SQL semantics, seven deadline types, and 21 platform templates. | Not imported. Six Node audience permissions are absent from tracked historical sources: `audience.ask_question`, `audience.download_materials`, `audience.give_feedback`, `audience.moderate`, `audience.view_accepted_abstracts`, `audience.view_content`. The expected `database/09_audience.sql` is absent from checkout and history. |
| Auth, permissions, files, exports, jobs and database effects | Feature implementations are partial; no complete Node/PHP contract or database comparison has run. | Not verified. |

## Parity gates

For each migrated module, compare representative Node and PHP requests, response status/body/headers/cookies/files, and resulting database state. Run unchanged Playwright coverage against PHP after module contract checks. Do not count a route as equivalent before those checks pass; document intentional differences.

Database-backed module checks remain gated: schema import succeeded and reports 71 tables/14 triggers, but transaction, trigger, and audit tests are paused until the user restores `log_bin_trust_function_creators=OFF`. Authentication/invitation parity also requires authoritative audience permission rows/mappings and fixtures. The DB-scoped account and PHP connection behavior are verified. Do not connect to `conference_cms` or `conference_cms_test`.

## Verification limits

- PHP 8.3.37 and Composer 2.11.3 are available. PHP syntax checks passed for all 104 files outside `vendor/`; Composer validation passed.
- PHPUnit foundation tests and the available auth validation probe passed without connecting to a database.
- The complete contract runner was not run: it requires both services and auth fixtures in a confirmed isolated database. No database target was contacted.
- `backend-php/.env` was parsed in memory without printing secrets. Connection and grant checks confirmed loopback + `conference_cms_php_test` + `cms_php_test`, with only global USAGE and database-scoped privileges.
- Resume import completed using the restricted account; database-backed trigger/audit verification remains intentionally paused pending the user's confirmation that `log_bin_trust_function_creators` is OFF. No reference seed or test fixture has been imported.
- Docker, qpdf, and Poppler verification remain outstanding.
