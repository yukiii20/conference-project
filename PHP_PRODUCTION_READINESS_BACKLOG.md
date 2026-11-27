# PHP Migration Production-Readiness Backlog

Last updated: 2026-11-27

This backlog records known readiness gaps and deferred hardening. It does not claim these items are defects in the current Node production service. The Node API remains authoritative until migration and deployment gates pass.

| Priority | Item | Evidence / required follow-up | State |
|---|---|---|---|
| P0 | Incomplete route parity | 18 of 368 inventoried routes are verified. Migrate and contract-test the remaining routes before any cutover discussion. | Open |
| P0 | Remaining module verification | Phase 3 (`me`, `platformSettings`) is next; subsequent work follows the order in `PHP_MIGRATION_PLAN.md`. Existing partial PHP code must not be counted as verified. | Open |
| P1 | Legacy audience membership backfill | Canonical `database/09_audience.sql` is absent from tracked source and Git history. Do not infer pending/waitlisted behavior or actor/audit semantics. Obtain authoritative SQL before implementing this legacy-only operation. | Blocked on canonical source |
| P1 | Background worker and email delivery parity | Phase 2 used console/no-worker test processes. Verify actual queue worker retries, duplicate-delivery protection, sender configuration, five scheduled jobs and internal tick as their plan steps are migrated. Never send real mail in tests. | Not verified |
| P1 | File/PDF and export verification | qpdf and Poppler comparisons, upload/download authorization, QR, PDF, Excel and CSV behavior remain outstanding. | Not verified |
| P1 | Deployment artifacts and runtime | Docker/nginx/supervisord build, PHP-FPM behavior, durable file storage, health checks, rollback and deployment documentation remain pending. Do not deploy or switch traffic automatically. | Not verified |
| P2 | Isolated contract test fixture lifecycle | Contract seeders are insert-only and require fresh unique stamps; fixture rows are retained in `conference_cms_php_test`. Preserve the no-delete policy and use new stamps for reruns. | Operational note |
| P2 | Session expiry comparison precision | Contract DB comparison verifies each backend's documented TTL; `TIMESTAMPDIFF(SECOND)` may be one second below the target due to application-clock calculation preceding DB `created_at`. This quantization is bounded to one second and is asserted, not broadly normalized. | Verified behavior |
| P2 | Performance comparison | k6 tooling, representative safe load data and a Node/PHP comparison have not yet been run. | Not verified |

## Security and reliability constraints

- Keep `conference_cms_php_test` as the only migration test database; never use the source database or `conference_cms_test`.
- Keep email mode set to console for tests and ensure test servers do not start background workers.
- Keep the existing Node service authoritative. No traffic switch or deployment is authorized by this migration task.
- Do not change the schema, invent reference data, or weaken authorization to satisfy a contract test.
