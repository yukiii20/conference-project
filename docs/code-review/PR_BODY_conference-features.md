## Summary

Conference features for the PHP backend, verified as release candidate 533e289 (FINAL_RELEASE_READINESS_REPORT.md):

- QR attendance: tickets, check-in desk with camera, upload and code entry, revoke/reissue, session attendance,
  audited corrections, exports.
- Certificates: eligibility, issue/revoke/reissue with history, public verification, Unicode names (Latin, Vietnamese,
  Greek, Cyrillic, Devanagari; other scripts refused).
- Live Q&A with moderation, session polls, projector view.
- SEO with indexing off by default (`SEO_INDEXING=false`), real 404s, noindex on private pages, sitemap and structured
  data only on a public HTTPS host.
- Database: five reviewed, additive schema changes (`database-schema/changes/`, MANIFEST checksums) and least-privilege
  feature grants. They are applied to the operational database only through `scripts/db-changes.sh`, with the owner's
  approval (OPERATIONAL_DATABASE_RELEASE.md).
- Fixes from the final verification:
  - FV-15: the test harness re-applies the schema changes;
  - FV-16: the e-mail worker claim at 100k scale;
  - FV-17/18/19: Linux `cms.sh` init and grants, and the monitoring health check.

## Verification (details in the reports)

- PHPUnit 166 (1 skip on Windows).
- Vitest 231.
- Browser suites in Chromium, Firefox and WebKit; contract 87/88 plus the documented difference.
- Trivy 0/0 on the candidate images.
- Benchmarks at 10k/50k/100k users; load at 250 users with 0 % errors.
- Linux rehearsal of `cms.sh`.

## Not in this PR

- Nothing is deployed.
- `main` and the old deployments are unchanged.
- The operational database and the live copy are unchanged.
- User acceptance and physical-device tests are prepared (UAT_GUIDE.md) but not yet done.

🤖 Generated with [Claude Code](https://claude.com/claude-code)
