# PHP Backend Migration Progress

Last updated: 2026-11-27

## Status

**Phase 1 HTTP foundation is verified. Phase 2 database-backed contracts are gated on a safe isolated fixture.** No database was contacted. The Node backend and React frontend were not changed.

| Phase | Status | Evidence |
|---|---|---|
| 0 — inventory and migration plan | Complete | Route inventory and migration plan remain in `PHP_MIGRATION_PLAN.md`. |
| 1A — canonical SQL recovery | Blocked | Current canonical schema and later additive SQL are not available in this checkout. Historical files remain insufficient to establish current database state. |
| 1B — Laravel HTTP foundation | Verified | 10 PHPUnit tests / 33 assertions cover middleware registration, routing, HTML 404, HEAD, CORS preflight, origin guard, JSON parse errors, validation and error shapes. |
| 1C — PHP / Composer | Verified | PHP 8.3.37; Composer 2.11.3. All 103 PHP files outside `vendor/` passed `php -l`; `composer validate --no-check-publish --no-interaction` passed. |
| 1D — validation contract probe | Verified for available auth samples | Zod probe: 1,714 generated cases, 1,714 identical Node/PHP results. The full API contract still requires running services and an isolated database. |
| 1E — supplied schema artifact audit | Inspected; compatibility not established | `current_schema.sql` declares source database `conference_cms`, defines 71 tables, contains 71 destructive `DROP TABLE IF EXISTS` statements, and has no reference/fixture inserts. It was not imported or connected to. Static SQL-name scanning is inconclusive and does not prove schema/query compatibility. |
| 2 — API module migration | Gated | Auth and invitations contracts need a fresh isolated schema plus reference and fixture data. `conference_cms_test` was not reset or used. |

## Foundation fixes in this checkpoint

- Removed Laravel's `ValidatePostSize` middleware using its actual `Illuminate\\Http` namespace; a regression test checks the global middleware stack.
- Populated the Laravel response adapter's test-visible body and headers while preserving the raw output path for production and avoiding eager consumption of streamed bodies.
- Added database-independent PHPUnit coverage for router registration order, case-insensitive and trailing-slash matching, `HEAD`, malformed route parameters, request validation, error formatting, CORS, origin rejection, and unknown routes.
- PHPUnit uses inert test-only database settings. The foundation test suite does not make a database connection. A temporary empty `.env` was used for the run to avoid Laravel's missing-file warning; it was removed afterward.

## Remaining safe work and blocker

The existing contract harness and PHP modules can continue to be checked without a database. Database-backed auth, application feature behavior, table/trigger parity, and state comparisons cannot be verified until a fresh isolated database is prepared with the approved schema, matching reference rows, triggers, and fixture setup. The supplied `current_schema.sql` is a schema-only dump naming `conference_cms`; it was inspected but not imported. A local MySQL connection attempt as `root` was rejected, so no database was selected or contacted. No isolated DB credentials are configured. Do not use `server/.env` to discover or select a target. Never connect to `conference_cms`, and do not reset or overwrite `conference_cms_test` without explicit approval.

Docker, qpdf, and Poppler checks are still outstanding; this checkpoint did not install tools or attempt a Docker build. The verified Phase 1 rerun passed 10 PHPUnit tests / 33 assertions with a temporary empty `.env`, all 102 PHP files under `app`, `bootstrap`, `config`, `routes`, and `tests` passed `php -l`, Composer validation passed, and the auth Zod comparison passed 1,714/1,714 cases.

## Email timeout safety decision

For a timed-out or connection-lost provider call with unknown delivery outcome, persist a terminal failed record using existing retry fields and an uncertainty message. Do not automatically requeue; return an explicit failed outcome. Definitive provider rejection follows the normal bounded retry policy. This avoids automatic duplicate sends when the provider accepted a message but its response was lost.
