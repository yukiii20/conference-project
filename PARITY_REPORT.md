# PHP Backend API Parity Report

Last updated: 2026-11-27

## Current status

**No API parity is claimed.** The target inventory is 368 routes; verified equivalent routes remain **0/368**. Foundation tests and schema-validation comparisons verify shared infrastructure only; they do not establish endpoint parity.

| Scope | PHP status | Verification |
|---|---|---|
| Laravel routing and compatibility bridge | Catch-all delegates to the Express-compatible kernel; route order, case-insensitive matching, trailing slash, and `HEAD` behavior have unit coverage. | PHPUnit foundation suite passed: 10 tests, 33 assertions. |
| Global middleware | Laravel CORS, body-size, and body-transform middleware are excluded where the compatibility kernel owns that behavior. A namespace mismatch for `ValidatePostSize` was fixed and regression-tested. | Middleware-stack assertion plus HTTP feature checks. |
| CORS and request guards | Preflight headers and state-changing cross-origin rejection are covered. | PHPUnit feature tests. |
| Validation and error responses | Validation middleware data replacement, field-level 400 shape, malformed JSON 500 shape, and HTML 404 behavior are covered. | PHPUnit unit and feature tests. |
| Auth validation schemas | Available `samples.auth.json` inputs were expanded to 1,714 cases; PHP and Node outcomes matched in all cases. | `1714/1714` identical. |
| Supplied schema artifact | Read-only audit found 71 table definitions, 71 `DROP TABLE IF EXISTS` statements, no insert/reference fixture rows, and a dump header naming `conference_cms`. No database was contacted and the dump was not imported. | Node query/schema and deployed trigger compatibility remain unverified. |
| Auth, permissions, files, exports, jobs and database effects | Feature implementations are partial; no complete Node/PHP contract or database comparison has run. | Not verified. |

## Parity gates

For each migrated module, compare representative Node and PHP requests, response status/body/headers/cookies/files, and resulting database state. Run unchanged Playwright coverage against PHP after module contract checks. Do not count a route as equivalent before those checks pass; document intentional differences.

Database-backed checks remain gated until a fresh isolated test database is prepared with the matching schema, reference data, trigger SQL and fixture setup. The supplied `current_schema.sql` names `conference_cms` and is not safe to import as-is. It was not connected to or imported. Do not connect to `conference_cms`; do not reset or overwrite `conference_cms_test` without approval.

## Verification limits

- PHP 8.3.37 and Composer 2.11.3 are available. PHP syntax checks passed for all 103 files outside `vendor/`; Composer validation passed.
- PHPUnit foundation tests and the available auth validation probe passed without connecting to a database.
- The complete contract runner was not run: it requires both services and auth fixtures in a confirmed isolated database. No database target was contacted.
- Local MySQL rejected the `root` connection attempt; no isolated database credentials were available. `backend-php/.env.example` now names a distinct migration test database, but no real `.env` or database was created.
- Docker, qpdf, and Poppler verification remain outstanding.
