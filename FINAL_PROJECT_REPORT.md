# Final Project Report (in progress)

Progress log for the final audit / hardening / working-database pass (started 2026-12-02).
Rollback checkpoint: tag `checkpoint/pre-final-pass-20261202` (= `20ded04`).

## Current phase
Working database tooling done; next: email worker opt-in, remaining security items, verification, docs.

## Commits so far
| Commit | What |
|---|---|
| `00b7b27` | npm: react-router 7.18.7 (2 high advisories), cross-spawn, minimatch (frontend) |
| `b6740ca` | npm: dev-tooling advisories in the frozen Node reference |
| `9fd969f` | Vite dev server no longer serves files outside the frontend (private uploads, logs, dumps were readable) |
| `0425634` | Working database `conference_cms_local` tooling, Super Admin CLI, pin/guards, backups |

## Blocked (needs the user)
- Creating `conference_cms_local` needs the MySQL admin password: run `backend-php\scripts\local-db\provision.ps1`.
- First Super Admin needs the user's email and password: `create-super-admin.ps1`.
- Real SMTP needs a provider, credentials and one approved test recipient.
