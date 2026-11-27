# PHP Backend Migration Progress

Last updated: 2026-11-27

## Status

**Phase 1 is verified against the isolated PHP database and existing PHP suite.** `conference_cms_php_test` has 71 tables and the exact 14 expected triggers; scoped grants, 171 foreign keys, FK enforcement, transaction rollback, trigger actor propagation, audit immutability, UTC, utf8mb4, and DECIMAL serialization passed. Four validated reference catalogs are imported. Phase 2 remains gated on a valid email-template export; audience-module parity additionally needs the missing canonical backfill SQL. The Node backend and React frontend were not changed.

| Phase | Status | Evidence |
|---|---|---|
| 0 — inventory and migration plan | Complete | Route inventory and migration plan remain in `PHP_MIGRATION_PLAN.md`. |
| 1A — schema review and isolated import | Verified | Before resume: five expected tables and zero triggers. Reviewed non-destructive resume ran as `cms_php_test`; `scripts/verify-phase1-database.php` confirmed 71 tables and exact 14-trigger set. |
| 1B — Laravel HTTP foundation | Verified | 12 PHPUnit tests / 36 assertions cover HTTP compatibility, connection session initialization, and JSON shapes. |
| 1C — PHP / Composer | Verified | PHP 8.3.37; Composer 2.11.3. All 106 PHP files outside `vendor/` passed `php -l`; `composer validate --no-check-publish --no-interaction` passed. |
| 1D — validation contract probe | Verified for available auth samples | Zod probe: 1,714 generated cases, 1,714 identical Node/PHP results. The full API contract still requires running services and an isolated database. |
| 1E — database connectivity and grants | Verified | MySQL 8.0.46 at `127.0.0.1:3306`; `SHOW GRANTS` returned only global USAGE and ALL PRIVILEGES scoped to `conference_cms_php_test`. Server trust setting was verified OFF. |
| 1F — transaction, constraints, UTC/collation, audit and health | Verified | 171 FK constraints found with no missing referenced tables; enabled FK enforcement rejected an invalid reference. Transaction rollback left no probe rows. Submission history trigger recorded `@app_user_id`; audit UPDATE/DELETE triggers rejected changes; actor variable was cleared before connection reuse. UTC, utf8mb4/Unicode round-trip, `utf8mb4_unicode_ci`, and DECIMAL strings passed. `/api/health` returned 200. |
| 2 — API module migration | Gated | Auth/invitations contracts still require validated global email templates. Audience module parity additionally requires the canonical backfill definition. No route is counted as parity-equivalent before contracts pass. |

## Foundation fixes in this checkpoint

- Removed Laravel's `ValidatePostSize` middleware using its actual `Illuminate\\Http` namespace; a regression test checks the global middleware stack.
- Populated the Laravel response adapter's test-visible body and headers while preserving the raw output path for production and avoiding eager consumption of streamed bodies.
- Added database-independent PHPUnit coverage for router registration order, case-insensitive and trailing-slash matching, `HEAD`, malformed route parameters, request validation, error formatting, CORS, origin rejection, and unknown routes.
- PHPUnit uses inert test-only database settings. The foundation test suite does not make a database connection. A temporary empty `.env` was used for the run to avoid Laravel's missing-file warning; it was removed afterward.

## Remaining safe work and blocker

The schema resume completed after the user temporarily enabled `log_bin_trust_function_creators`; it is now OFF. The pre-resume state was five expected tables and zero triggers. The restricted principal imported the reviewed resume file explicitly on `conference_cms_php_test`; the Phase 1 verifier confirmed 71 tables and all 14 expected triggers.

The manually exported roles, permissions, role-permission mappings, deadlines, and templates were compared with historical SQL and Node source. Four structurally valid catalogs were imported idempotently: 11 roles, 28 permissions (22 historical plus six audience permissions), 51 mappings (44 historical plus seven audience grants), and seven deadline types. Node source and `audienceMatrix.test.ts` support the exact audience mapping: `attendee` has five audience self-service grants; `convenor` and `manager` have `audience.moderate`. No orphan links were found. `email_templates.csv` fails strict RFC CSV parsing because HTML quote escaping is malformed; its apparent 30 records were not imported. Re-export with proper CSV string quoting as described in `PHP_REFERENCE_EXPORT_GUIDE.md`.

The missing `database/09_audience.sql` is absent from the checkout and all Git history. `audienceSignup.test.ts` documents idempotent `INSERT IGNORE INTO conference_members`; its fixture shows a confirmed legacy registration receives an active `attendee` membership and a cancelled registration does not, after running twice. It does not establish the complete SQL, treatment of pending/waitlisted statuses, joins, audit/actor fields, or conflict behavior. No SQL has been inferred. Obtain the canonical migration before implementing or claiming backfill parity.

The export directory is excluded in the tracked root `.gitignore`; never add the CSV exports. `backend-php/scripts/import-reference-data.php` strictly validates input and performs only scoped transactional upserts. See `PHP_REFERENCE_EXPORT_GUIDE.md` for export and template re-export instructions. Never connect to `conference_cms` or `conference_cms_test`.

Phase 1 database verification is reproducible with `cd backend-php; php scripts/verify-phase1-database.php`; the script refuses any database except `conference_cms_php_test` and rolls all write probes back. It confirmed MySQL 8.0.46, 71 tables, all 14 expected triggers, exactly 171 FK constraints, scoped grants, `log_bin_trust_function_creators=OFF`, FK enforcement, rollback, audit trigger protection, status history actor propagation and cleanup, UTC, utf8mb4, and DECIMAL(12,2) string compatibility. Node's mysql2 pool does not enable `decimalNumbers`; PHP preserves `1234.50` as a string, matching the existing Node JSON contract.

After catalog import, the full PHP suite passed: 12 tests / 36 assertions; lint passed for 106 PHP files outside `vendor`; Composer validation passed; auth validation parity passed 1,714/1,714. PHPUnit emits the expected malformed-JSON error stack from its compatibility test. The Phase 1 DB verifier passed after import with no residual transaction probes. Auth/invitations contracts remain gated on a valid global template export. Audience parity separately requires the canonical backfill definition. No API module is marked verified. Docker, qpdf, and Poppler checks remain outstanding.

## Email timeout safety decision

For a timed-out or connection-lost provider call with unknown delivery outcome, persist a terminal failed record using existing retry fields and an uncertainty message. Do not automatically requeue; return an explicit failed outcome. Definitive provider rejection follows the normal bounded retry policy. This avoids automatic duplicate sends when the provider accepted a message but its response was lost.
