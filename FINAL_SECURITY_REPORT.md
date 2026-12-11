# Final security report (2026-12-09)

This builds on SECURITY_AUDIT.md (2026-12-04/05) and DATABASE_SECURITY_REPORT.md (2026-12-08). It does not repeat them.
Tests were run only against the test copy and throwaway containers, with nothing aimed at external services.

## Verified today (candidate image, test copy)

| Area | Evidence | Result |
|---|---|---|
| Access control, conference isolation, CSRF/origin, SQL injection, mass assignment, sessions, rate limits, headers, path traversal, error disclosure, reset and invitation token guessing | `scripts/security-probe.mjs` | 38/38 |
| Role boundaries across a whole conference lifecycle (anonymous, author, other author, reviewer, convenor, Super Admin) | `scripts/lifecycle-check.mjs` | 75/75; every refusal checked (403/404/401) |
| Invitation links: correct environment URL, single use | invite check and lifecycle check | passed |
| Private files: 401 without sign-in, storage refuses unsigned requests, disguised file refused | scalable-test | passed |
| Public images can carry no script | `RasterImage::process` decodes and re-encodes PNG/JPEG/WebP with GD; SVG is not accepted; nginx runs only `public/index.php` | reviewed |
| Downloads | `nosniff`, `attachment` by default, API CSP `default-src 'none'` | reviewed |
| No unsafe retries | nginx retries only GET/HEAD on 502/504; the browser client never retries or times out writes | reviewed |
| Containers | no internet from the app network, no Brevo key in the test copy, loopback-only ports | scalable-test |
| Image | no compiler or `-dev` headers; Trivy 0 fixable HIGH/CRITICAL; config cache made at start, 0600 www-data, never in the image | f6e4723 |
| Dependencies | composer audit 0; frontend `npm audit` 0 (re-run today); **Node reference `server/`: 8 (6 moderate, 2 high, incl. `unzipper`)**. That was 2 moderate earlier; new advisories since. It is not in the PHP image, but it is what the old Render service built from `main` runs. Not changed (historical reference, `main` untouched). Analysis in LEGACY_NODE_VULNERABILITIES.md: all 8 come from `exceljs` (write-only use), none reachable; risk low | npm audit 2026-12-09 |
| Public repository | tracked files: no API-key, token, private-key or AWS-key shapes; the one bcrypt string is the timing-equaliser constant (a hash of a value no account uses); no dumps or `.env` | grep scan of `git ls-files` |

## Changes with a security aspect

- **f6e4723:** the runtime image no longer has a compiler, so less attack surface and fewer CVE-bearing packages.
- **546ee22:** test tools clear only the **test copy's** rate-limit counters, and they refuse the live file. The
  limits themselves are unchanged.
- **6149314:** backup retention can no longer push verified backups out early (an availability fix).

## Not changed, still open (owner decisions; details in REMAINING_TASKS.md)

- Credentials rotation for Render and Aiven: the hidden-value comparison in GIT_HISTORY_AUDIT.md §6 is still to be
  done by you. No rotation is claimed.
- `root@'%'` on the operational MySQL (F8), the read-only monitoring account on live (F6), binlog/PITR (F5), log
  retention and erasure (P1).
- `POST /api/auth/register` still reveals existing accounts (accepted trade-off, rate-limited).
- Production edge (HTTPS, domain, Brevo webhook): prepared, not deployed.

No dynamic fuzzing or external penetration test was run. Authorization inside all 374 handlers was sampled by the
suites above, not proven route by route.

## Addendum 2026-12-11

Applied on live (owner-approved): root@% removed (root only inside the MySQL container), application DELETE right limited
to the 21 tables the code deletes from (payments, registrations, certificates, decisions, reviews protected), restricted
monitoring accounts (no access to personal data), binary log for point-in-time recovery. 13 PHP advisories closed by patch
updates (composer audit 0, CI green). Webhook reviewed: bearer secret, constant-time compare, idempotent status updates.
