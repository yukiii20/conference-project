# Contributing

Setup: `TEAM_SETUP.md`. Code conventions and architecture rules: `AGENTS.md` (it also applies to people).

## Branches

| Branch | Purpose |
|---|---|
| `php-backend` | the working branch: PHP backend + React frontend. Base every change on it |
| `main` | the old Node deployment (`vercel.json`, `render.yaml`). Do not merge `php-backend` into it until the project owner decides to deploy |
| `feature/<short-name>`, `fix/<short-name>`, `docs/<short-name>` | one change each, created from `php-backend` |

```bash
git switch php-backend && git pull
git switch -c feature/reviewer-bidding-filter
# ... work, commit in small steps ...
git fetch origin && git rebase origin/php-backend   # keep up to date; or merge if you prefer
git push -u origin feature/reviewer-bidding-filter  # then open a pull request into php-backend
```

## First publication of `php-backend` (project owner, once)

The GitHub repository `yukiii20/conference-project` is **public** today (checked 2026-12-06). Make it private before
publishing this branch, otherwise every document and commit becomes public.

1. Repository owner, on github.com: *Settings > General > Danger Zone > Change repository visibility > Private*.
2. Check the local branch once more (`GIT_HISTORY_AUDIT.md` section 8), then publish it:

   ```bash
   cd C:/Users/ADMIN/Projects/conference-project
   git fetch origin
   git push -u origin php-backend
   ```

3. Make `php-backend` the default branch, so pull requests target it: *Settings > General > Default branch*
   (or `gh repo edit yukiii20/conference-project --default-branch php-backend` after `gh auth login`).
4. Protect it: *Settings > Branches > Add branch protection rule* for `php-backend`: require a pull request with one
   approval; no force pushes; no deletion.
5. Invite each member: *Settings > Collaborators > Add people* (GitHub username or email; role **Write**), or
   `gh api -X PUT repos/yukiii20/conference-project/collaborators/<github-username> -f permission=push`.
   Each member accepts the invitation from their email or github.com/notifications, then follows `TEAM_SETUP.md`.

Never push with `--force` to a shared branch. After the first push, delete the local recovery bundles only when the
published branch has been checked (`REMAINING_TASKS.md`).

## Pull requests

1. One topic per pull request; under about 400 changed lines where possible.
2. The description says **what** changed, **why**, and **how it was tested** (the commands from `TEAM_SETUP.md` section 6
   and their result). Screenshots for visible changes, made with synthetic data.
3. At least one other member reviews. The reviewer runs the tests for the changed area.
4. Checklist:
   - [ ] permissions are checked in the backend (`Guards`, conference scope), not only hidden in the page
   - [ ] input validated with the `Z` schemas; SQL only with `?` parameters
   - [ ] user-visible text is plain English; dates use the conference time zone helpers
   - [ ] no colours, fonts or navigation changed without agreement
   - [ ] no `.env`, keys, real names, addresses or dumps in the diff
   - [ ] tests added or updated for new behaviour; existing ones still pass
5. Squash or keep commits as you like, but every commit must build.

## Merge conflicts

- `package-lock.json` / `composer.lock`: never edit by hand. Take the target branch's file, then run `npm install` /
  `composer update <only the package you changed>` again and commit the result.
- Generated files (`dist/`, screenshots, reports in `logs/`): not in Git; delete and regenerate.
- `deploy/scalable/monitoring/dashboard.json`: keep both sides' panels; panel `id`s must stay unique.
- Code: resolve, then run the tests of both changes. When unsure, ask the author of the other change.

## Database changes

The schema is plain MySQL 8 SQL; Laravel migrations are **not** used.

1. Discuss the change first (issue or message to the project owner).
2. Write a numbered, additive SQL file (new tables or columns with defaults; no data loss), e.g.
   `database-schema/changes/2026-12-20_add_track_colour.sql` (committed with the pull request). No `GRANT` statements: the application accounts get rights from the setup
   scripts. Keep foreign keys, unique keys, checks and triggers.
3. The project owner reviews it, applies it to the operational database **after a backup**, then refreshes the copy in
   Git (structure only, never data):
   `mysqldump --no-data --triggers --routines ... conference_cms_local > current_schema.sql`, then
   `sed -E 's/ AUTO_INCREMENT=[0-9]+//' current_schema.sql > database-schema/current_schema.sql`.
   Changed reference rows (roles, permissions, templates) go to `database-schema/reference/` in the same CSV format.
4. Update the code, the validation schemas (client and server) and the tests in the same pull request.
5. Never run schema changes or tests against the operational database (`conference_cms_local`).

## Commit messages

Short summary line in plain English (what the change does for users), a blank line, then details if needed:

```
Reviewers can filter bids by track

The bidding page loaded every paper at once; it now filters on the server.
```

## Never

- push to `main` or force-push shared branches;
- commit secrets, `.env` files, real data or `reference-export/`;
- weaken a permission check, rate limit, origin check or email guard to make a test pass;
- send real email from a test (the guards prevent it; do not bypass them).
