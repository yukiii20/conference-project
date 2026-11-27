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
| Supplied schema artifact | Read-only audit found 71 table definitions and all 48 core table names required by the Node doctor, 14 triggers, 71 `DROP TABLE IF EXISTS` statements, 14 `DEFINER=root@localhost` clauses, no events, and no insert/reference fixture rows. A separate test-only SQL artifact removes/adapts those clauses without altering table or trigger bodies. | Not imported: dedicated PDO login fails with MySQL 1045. No database was selected. Column/constraint compatibility and grants remain unverified. |
| Database connection initialization / JSON | Fixed separate MySQL UTC and `SET NAMES` session statements; added tests for session setup and JS-compatible JSON date/object shapes. | PHPUnit unit tests passed; live MySQL settings remain unverified. |
| Auth, permissions, files, exports, jobs and database effects | Feature implementations are partial; no complete Node/PHP contract or database comparison has run. | Not verified. |

## Parity gates

For each migrated module, compare representative Node and PHP requests, response status/body/headers/cookies/files, and resulting database state. Run unchanged Playwright coverage against PHP after module contract checks. Do not count a route as equivalent before those checks pass; document intentional differences.

Database-backed checks remain gated until the dedicated user authenticates to `conference_cms_php_test`, its grants are confirmed, and current reference rows/fixtures are prepared. The supplied schema names `conference_cms` and is not safe to import as-is; the reviewed isolated import artifact has not been executed. Do not connect to `conference_cms` or `conference_cms_test`.

## Verification limits

- PHP 8.3.37 and Composer 2.11.3 are available. PHP syntax checks passed for all 104 files outside `vendor/`; Composer validation passed.
- PHPUnit foundation tests and the available auth validation probe passed without connecting to a database.
- The complete contract runner was not run: it requires both services and auth fixtures in a confirmed isolated database. No database target was contacted.
- `backend-php/.env` was parsed in memory without printing secrets. Host/database/user fields were checked against loopback + `conference_cms_php_test` + `cms_php_test`; PDO returned MySQL 1045 for `127.0.0.1` and `localhost`. Grants are unverified; no database was selected.
- Docker, qpdf, and Poppler verification remain outstanding.
