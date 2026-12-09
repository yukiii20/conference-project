# Legacy Node.js backend: dependency vulnerabilities (2026-12-09)

Scope: `server/` (the old Node.js API). It is kept as the migration reference on `php-backend` and is **the code the
old public site runs**: Render builds `server/` from `main` (`render.yaml`: `autoDeploy: true`), and Vercel deploys
the frontend from `main` and sends `/api` to that Render service. The PHP application and its image do not contain
`server/`. Nothing was changed. `main` and the old deployments were not touched.

## Findings (`npm audit`, 2026-12-09): 8 = 2 high, 6 moderate

All 8 come from **one direct dependency, `exceljs` 4.4.0** (the latest release). Of the 8, three are real advisories;
the other five are the packages in between that carry them. `main` pins exactly the same versions as `php-backend`
(checked in both lockfiles).

| Package (version) | Severity | Advisory | Path | Fixed in |
|---|---|---|---|---|
| unzipper 0.10.14 | **High** (CVSS 8.1) | Zip Slip: arbitrary file write while **extracting** a zip (GHSA-2756-j7rr-9464) | exceljs → unzipper | 0.12.4+ (latest 0.12.5) |
| exceljs 4.4.0 | High (inherited) | carries unzipper, uuid and archiver | direct | no fixed exceljs release; npm's "fix" is a downgrade to 1.7.0 (unusable) |
| uuid 8.3.2 | Moderate (CVSS 7.5) | missing bounds check in v3/v5/v6 **when a buffer is passed** (GHSA-w5hq-g745-h8pq) | exceljs → uuid | 11.1.1+ |
| glob 7.2.3 | Moderate | absolute `ignore` pattern bypassed when the root path contains braces (GHSA-c6wh-w8c3-cv3g) | exceljs → archiver → archiver-utils → glob | 14.0.6+ |
| archiver, archiver-utils, zip-stream, rimraf | Moderate (inherited) | carry glob | | |

## Is the vulnerable code reachable?

The Node app uses exceljs **only to write** workbooks: analytics, feedback and report exports (`new ExcelJS.Workbook()`
in `src/modules/analytics/export.ts`, `feedback/export.ts`, `reports/service.ts`). Nothing reads or loads a
spreadsheet: there is no `xlsx.read`, `xlsx.load` or `csv.read`, and no other direct use of these packages.

- **unzipper (high):** it runs only when exceljs **reads** an .xlsx. The app never does, and users cannot upload
  spreadsheets for import. **Not reachable.**
- **uuid:** exceljs uses `uuid.v4()` without a buffer; the flaw is in v3/v5/v6 with a caller-supplied buffer. **Not
  reachable.**
- **glob / rimraf:** used by archiver's directory helpers and fstream; writing a workbook from memory does not glob
  user-controlled paths. **Not reachable in practice.**

**Effect on the old public deployment:** it runs these versions, but no code path reaches the flaws; the exports
need a signed-in organiser or administrator. Risk: **low**. It is still a finding in any automated scan of the
public repository and service.

## Options

| Option | Effect | Compatibility risk | Needs |
|---|---|---|---|
| **A. Switch off the old Render Node service and the Vercel project once the PHP version is public (recommended)** | removes the exposure completely; no code change | none for the PHP system | your decision; Render/Vercel dashboards |
| B. Leave as is until then | low risk (not reachable), documented | none | nothing |
| C. On `main`: npm `overrides` `unzipper` ^0.12.5 and `uuid` ^11.1.1, then test every Excel export | clears the high and one moderate finding | low to medium: exceljs 4.4.0 declares unzipper ^0.10 and uuid ^8; it only writes, so unzipper is unused, and uuid 11 still offers `v4` to CommonJS. Must be proven by tests | separate approval; a change to `main` **redeploys Render and Vercel** |
| D. Also override `glob` to 14.0.6+ | clears the rest | **high**: archiver-utils uses glob 7's callback API, which glob 9+ removed, so exports may break | not recommended |

**Recommendation:** A, with B until then. If the old site must stay public for a long time, C (with export tests on a
branch first) is the only change worth making. Do not do D.
