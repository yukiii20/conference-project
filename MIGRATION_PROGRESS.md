# PHP Backend Migration Progress

Last updated: 2026-11-27

## Status

**Phase 1 foundation is verified; schema-backed migration remains blocked.** No production database was contacted. The Node backend and React frontend were not changed in this phase.

| Phase | Status | Evidence |
|---|---|---|
| 0 — inventory and migration plan | Complete | Route inventory and migration plan remain in `PHP_MIGRATION_PLAN.md`. |
| 1A — canonical SQL recovery | Blocked | Current canonical schema and later additive SQL are not available in this checkout. Historical files remain insufficient to establish current database state. |
| 1B — Laravel HTTP foundation | Verified | 10 PHPUnit tests / 33 assertions cover middleware registration, routing, HTML 404, HEAD, CORS preflight, origin guard, JSON parse errors, validation and error shapes. |
| 1C — PHP / Composer | Verified | PHP 8.3.37; Composer 2.11.3. All 103 PHP files outside `vendor/` passed `php -l`; `composer validate --no-check-publish --no-interaction` passed. |
| 1D — validation contract probe | Verified for available auth samples | Zod probe: 1,714 generated cases, 1,714 identical Node/PHP results. The full API contract still requires running services and an isolated database. |
| 2 — API module migration | Pending | No API route is counted as parity-equivalent until full request and database-effect contract checks pass. |

## Foundation fixes in this checkpoint

- Removed Laravel's `ValidatePostSize` middleware using its actual `Illuminate\\Http` namespace; a regression test checks the global middleware stack.
- Populated the Laravel response adapter's test-visible body and headers while preserving the raw output path for production and avoiding eager consumption of streamed bodies.
- Added database-independent PHPUnit coverage for router registration order, case-insensitive and trailing-slash matching, `HEAD`, malformed route parameters, request validation, error formatting, CORS, origin rejection, and unknown routes.
- PHPUnit uses inert test-only database settings. The foundation test suite does not make a database connection. A temporary empty `.env` was used for the run to avoid Laravel's missing-file warning; it was removed afterward.

## Remaining safe work and blocker

The existing contract harness and PHP modules can continue to be checked without the schema. Database-backed auth, application feature behavior, table/trigger parity, and state comparisons cannot be verified safely until the project supplies the current canonical schema, reference data, triggers, additive updates, and isolated test setup. Do not infer or restore schema from historical SQL. Never target production or push this branch.

Docker, qpdf, and Poppler checks are still outstanding; this checkpoint did not install tools or attempt a Docker build.

## Email timeout safety decision

For a timed-out or connection-lost provider call with unknown delivery outcome, persist a terminal failed record using existing retry fields and an uncertainty message. Do not automatically requeue; return an explicit failed outcome. Definitive provider rejection follows the normal bounded retry policy. This avoids automatic duplicate sends when the provider accepted a message but its response was lost.
