# GitHub integration plan: `conference-features` → `php-backend`

Prepared 2026-12-23. **Done on 2026-12-23 with the owner's approval** (push and merge after CI):
- `vercel.json` first got `"conference-features": false` (5293b1a). Vercel is connected to the repository and would
  otherwise have built a public preview of the branch; `php-backend` was already excluded.
- `conference-features` was pushed.
- PR #3 was created; CI passed 8/8 (frontend, node-reference, php, image: push run and pull-request run). No Vercel or
  other deployment was created.
- The merge was a fast-forward: `php-backend` = `conference-features` = **5293b1a** on GitHub; PR #3 is marked merged.
- `main` (fc03d12), the default branch and every setting are unchanged.

The plan below is kept for reference.

## 1. Checks done on 2026-12-23 (read only; nothing sent to GitHub except `git ls-remote`)

| Check | Result |
|---|---|
| Branch compatibility | `php-backend` (fa80de4, the same locally and on GitHub) is an **ancestor** of `conference-features`: the merge is a **fast-forward**. The branch is 97 commits ahead at 533e289 and 0 behind (plus the documentation commits made after it) |
| Merge safety | A fast-forward creates no merge commit and changes no file beyond what was verified. The tree after the merge is exactly the tested branch. A merge test in a separate worktree passed on 12-21; nothing has changed on `php-backend` since |
| `main` | fc03d12 (GitHub = local), untouched; the old Node site deploys from it. Do not merge into `main` |
| GitHub Actions: `ci.yml` (every push and PR) | 4 jobs: **frontend** (npm ci, lint, Vitest, build), **node-reference** (tsc, lint of `server/`), **php** (composer validate/install, `php -l`, PHPUnit with pdo_sqlite + hb-shape, route inventory, composer audit), **image** (build, 4 processes running, `.env` not served, **Trivy HIGH/CRITICAL fixable must be 0**, compose files valid). Locally on 12-23: everything they run passed (PHPUnit 166/1 skip, Vitest 231, build, route inventory exit 0, compose config valid, Trivy 0/0 on the same code) |
| GitHub Actions: `tick.yml` | Scheduled; GitHub runs schedules only from the default branch (`main`), so pushing this branch starts nothing. It skips itself without its secrets |
| Dependency security (2026-12-23 evening) | npm production 0, npm all 0, composer 0 advisories. `server/` (reference only, not deployed from this branch): 8 known advisories, unchanged and documented as unreachable (LEGACY_NODE_VULNERABILITIES.md) |
| Tracked credentials | No tracked `.env`, key, certificate or credential file. No API-key, token or private-key pattern (Brevo `xkeysib-`, GitHub `ghp_`/`github_pat_`, AWS `AKIA…`, `PRIVATE KEY`, Stripe, Google) in the tracked files or in the 97 commits' added lines. The local `.env*` files exist but are ignored by Git |
| Personal information | No real person's e-mail, phone or document in tracked files. Present on purpose: the project's own support address (GIT_HISTORY_AUDIT.md I-1) and blocked example addresses in e-mail safety tests. **Commit metadata:** the 97 commits carry the author's university address, which is already public in 291 commits on `php-backend` (nothing new is revealed; a GitHub "noreply" address could be used for future commits). Seeds and fixtures use `@example.com` only |
| Repository cleanliness | Working tree: only the owner's uncommitted `PRODUCTION_READINESS_PROGRESS.md` and the untracked `docs/university-submission/`, **both deliberately left out**. Never `git add -A` or `git add .` |

## 2. Push the branch — APPROVAL "push"

Git Bash, project folder:
```bash
git switch conference-features
git status --short                    # only " M PRODUCTION_READINESS_PROGRESS.md" and "?? docs/university-submission/"
git log --oneline -1                  # the final documentation commit after 533e289
git fetch origin                      # read only
git merge-base --is-ancestor origin/php-backend conference-features && echo "fast-forward possible"
git push -u origin conference-features
```
If `--is-ancestor` fails, someone pushed to `php-backend` since 2026-12-23. Stop, and do not force anything: the new
commits must be reviewed and the branch re-verified first.

## 3. Pull request and CI

```bash
gh pr create --base php-backend --head conference-features \
  --title "Conference features: QR attendance, certificates, live Q&A and polls, SEO, release preparation" \
  --body-file docs/code-review/PR_BODY_conference-features.md   # or paste the summary from FINAL_RELEASE_READINESS_REPORT.md
gh pr checks --watch                  # frontend, node-reference, php, image: all green
```
- If a body file is not wanted, use `--body "See FINAL_RELEASE_READINESS_REPORT.md and FINAL_DEPLOYMENT_HANDOVER.md."`.
- **If the image job's Trivy step fails:** a vulnerability was published after 2026-12-23. That is a genuine finding:
  - rebuild the candidate images;
  - re-scan, and re-run the image checks of FINAL_RELEASE_READINESS_REPORT.md requirement 16 and the Docker-candidate browser specs;
  - the new images replace the IDs in DOCKER_RELEASE_PROCEDURE.md.
- Do not change GitHub settings (branch protection, Dependabot, secret scanning) as part of this. Each is a separate
  owner decision.

## 4. Merge — APPROVAL "merge"

Use a fast-forward, so the commits on `php-backend` are exactly the verified ones (a GitHub "squash" or "rebase"
merge would create new, untested commit IDs):
```bash
git fetch origin
git switch php-backend
git merge --ff-only origin/php-backend       # local php-backend = GitHub's
git merge --ff-only conference-features      # fails instead of creating a merge commit
git push origin php-backend
git rev-parse php-backend origin/php-backend conference-features    # all three the same
git switch conference-features
```
GitHub then marks the pull request as merged. Optional, later: `git push origin --delete conference-features`.

## 5. What stays unchanged

- `main` (fc03d12) and the old Vercel and Render services deploying from it (`vercel.json`, `render.yaml`). Switch them
  off or repoint them only at the public move (REMAINING_TASKS.md §7.3–7.4).
- The GitHub default branch (`main`).
- Repository settings, secrets and Actions permissions.

## 6. If something goes wrong

- **Pushed, but should not have been:** nothing is deployed from `conference-features`. Leave it, or delete the remote
  branch with approval (`git push origin --delete conference-features`). Rewriting published history needs a separate
  approval.
- **Merged, and a problem is found:** `php-backend` deploys nothing automatically either. Fix forward with a new commit
  (after approval), or revert the merge on GitHub (a revert commit). Never force-push `php-backend` without approval.
