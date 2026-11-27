# PHP Backend Migration Progress

Last updated: 2026-11-27

## Status

**Phase 1 HTTP foundation is verified; live DB foundation checks are blocked by test-user authentication. Phase 2 contract gates remain closed.** The configured target is the dedicated `conference_cms_php_test`; no database was selected. The Node backend and React frontend were not changed.

| Phase | Status | Evidence |
|---|---|---|
| 0 — inventory and migration plan | Complete | Route inventory and migration plan remain in `PHP_MIGRATION_PLAN.md`. |
| 1A — schema review and isolated import preparation | Prepared; import blocked | Reviewed the supplied dump: 71 tables, 14 triggers, no data/events, 71 table drops and 14 root definers. All 48 core tables listed by the active Node doctor are present by name. A test-only artifact preserves table/trigger bodies and removes/adapts only those clauses; live column/constraint compatibility is unverified. |
| 1B — Laravel HTTP foundation | Verified | 12 PHPUnit tests / 36 assertions cover HTTP compatibility, connection session initialization, and JSON shapes. |
| 1C — PHP / Composer | Verified | PHP 8.3.37; Composer 2.11.3. All 104 PHP files outside `vendor/` passed `php -l`; `composer validate --no-check-publish --no-interaction` passed. |
| 1D — validation contract probe | Verified for available auth samples | Zod probe: 1,714 generated cases, 1,714 identical Node/PHP results. The full API contract still requires running services and an isolated database. |
| 1E — database connectivity and grants | Blocked | PDO targeted only `conference_cms_php_test` as `cms_php_test`; MySQL returned error 1045 for both loopback aliases. No DB was selected; grants could not be confirmed. |
| 1F — transaction, triggers, UTC/collation and audit behavior | Blocked | Requires successful isolated database login and schema import. |
| 2 — API module migration | Gated | Auth and invitations contract tests need reviewed schema, verified scoped grants, reference data and fixtures. No route is counted as parity-equivalent before contracts pass. |

## Foundation fixes in this checkpoint

- Removed Laravel's `ValidatePostSize` middleware using its actual `Illuminate\\Http` namespace; a regression test checks the global middleware stack.
- Populated the Laravel response adapter's test-visible body and headers while preserving the raw output path for production and avoiding eager consumption of streamed bodies.
- Added database-independent PHPUnit coverage for router registration order, case-insensitive and trailing-slash matching, `HEAD`, malformed route parameters, request validation, error formatting, CORS, origin rejection, and unknown routes.
- PHPUnit uses inert test-only database settings. The foundation test suite does not make a database connection. A temporary empty `.env` was used for the run to avoid Laravel's missing-file warning; it was removed afterward.

## Remaining safe work and blocker

The existing contract harness and PHP modules can continue to be checked without a database. The `.env` connection attempt was bound to `conference_cms_php_test` and returned MySQL 1045; no database was selected. Correct the dedicated user credentials/host grant before proceeding. Historical reference data in Git is incomplete for the current API (for example, current Node routes require `audience.moderate`, absent from the base historical reference seed), so do not import that seed as canonical. The existing E2E seed hard-codes `conference_cms_test` and includes broad fixture cleanup; do not run it unchanged. Never connect to `conference_cms` or `conference_cms_test`.

This continuation fixed MySQL connection initialization by issuing UTC and `SET NAMES` statements separately. Added DB-independent tests for connection initialization and JSON serialization. Verification passed: 12 PHPUnit tests / 36 assertions; PHP lint passed for 104 files outside `vendor`; Composer validation passed; auth Zod comparison remains 1,714/1,714. Docker, qpdf, and Poppler checks are outstanding. Live health, transaction, trigger, audit and module contract checks await working isolated DB credentials.

## Email timeout safety decision

For a timed-out or connection-lost provider call with unknown delivery outcome, persist a terminal failed record using existing retry fields and an uncertainty message. Do not automatically requeue; return an explicit failed outcome. Definitive provider rejection follows the normal bounded retry policy. This avoids automatic duplicate sends when the provider accepted a message but its response was lost.
