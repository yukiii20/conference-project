# Git history audit and cleanup plan (2026-12-06)

Scope: every added line in every commit on every branch, local and remote (326 commits), plus every file ever added.
Patterns: API keys (Brevo, AWS, GitHub), private keys, URLs with passwords, assignments of `*_PASSWORD`, `*_SECRET`,
`*_KEY`, personal email providers, Nepali phone numbers; added `.env`, `.sql`, dump and backup files. Values are never
printed in this report. **Nothing has been rewritten or pushed.**

## 1. Findings

| # | Severity | Finding | Where | Pushed to GitHub? | Still in use? |
|---|---|---|---|---|---|
| H-1 | **High** | A real local database password (user `cms_app`, 12 characters) and a real 64-character `SESSION_SECRET` were committed in `server/.env.example`; the next commit replaced them with placeholders | commit `609530b` (2026-10-09) | **Yes**: in `origin/main` and every remote branch | **Yes**: both values are still in `server/.env` (the old Node setup). Not used by the operational Docker copy or by XAMPP's `backend-php\.env` |
| M-1 | Medium | A team member's full email address in documents | commits `451834e` and `d147bbd` (2026-12-06, the second by mistake in this report); masked again by the next commits | No (local only) | current files are masked |
| I-1 | Info | The project's own sender/support address `conferencemanagment4@gmail.com` in code, tests and docs | many | yes | intended (it is the public contact) |
| I-2 | Info | Package authors' email addresses in `composer.lock` | `backend-php/composer.lock` | yes | public package metadata; not personal data of the project |

Checked and **clean**: no Brevo, AWS, GitHub or private keys in any commit (also none of full length); no `.env` file
ever committed; historical `database/*.sql` and `supabase/*.sql` files contain no passwords, password hashes or real
addresses; all phone numbers are synthetic test values or digit runs inside SVG drawings and hex-encoded templates; the
committed `database-schema/` holds structure and reference rows only.

**Exposure of H-1 today:** the password belongs to the `cms_app` account of this computer's MySQL80 (the XAMPP rollback
database server). MySQL80 listens on all network interfaces (port 3306), but the Windows firewall has no inbound rule
allowing it and the network profile is Public, so other computers cannot connect at the moment. The risk is real if the
same password was ever reused elsewhere (for example the old Render/Aiven site) or if the firewall is opened.

## 2. What to do (in this order)

### Step 1 — rotate the exposed values (mandatory; rewriting history does not un-publish them)

Anyone who cloned or forked the repository, and GitHub's own caches, may keep the old commit. Rotation is the only fix.

1. Change the `cms_app` password on MySQL80 (administrator, MySQL root password asked at the prompt):
   `mysql -uroot -p -e "ALTER USER 'cms_app'@'localhost' IDENTIFIED BY '<new strong password>'"` (repeat for any other
   host entries of `cms_app`), then put the new password in `server/.env` (and nowhere in Git).
2. If the same password was ever used for the Aiven database or in Render, change it there too.
3. Generate a new `SESSION_SECRET` for `server/.env` (and for Render, if it was reused there).
4. Optional hardening: make MySQL80 listen on 127.0.0.1 only (`bind-address=127.0.0.1` in its `my.ini`), since nothing
   on the network needs it.

### Step 2 — before the first push of `php-backend`: clean the unpushed history (M-1)

`php-backend` has 179 commits that are not on GitHub. Rewriting only those changes nothing anyone else has.

```bash
git clone --mirror . ../conference-project-backup.git          # full safety copy first
pip install git-filter-repo
printf '<the full address>==>x***@gmail.com\n' > ../replacements.txt   # type the address; never commit this file
git filter-repo --refs php-backend --replace-text ../replacements.txt --force
git log --all -S '<the full address>' --oneline                    # must print nothing
```

Commits from `451834e` onwards get new ids (the commit ids quoted in the reports then refer to the old ones). Run the tests
once afterwards.

### Step 3 — optional: remove H-1 from the shared history

Only worth it together with Step 1, and only if every member agrees, because it rewrites `main` and all remote branches:
everybody must re-clone afterwards and open pull requests must be recreated.

```bash
git clone --mirror https://github.com/yukiii20/conference-project.git cms-cleanup.git
cd cms-cleanup.git
printf '<old password>==>***REMOVED***\n<old session secret>==>***REMOVED***\n' > ../h1.txt   # never commit this file
git filter-repo --replace-text ../h1.txt
git push --force --mirror          # needs the owner's approval; then ask GitHub support to purge cached views if required
```

## 3. Prevention

- `.gitignore` already excludes `.env`, `logs/`, `/backups/`, `database/`, `reference-export/`, dumps and archives;
  `.dockerignore` is an allow-list.
- Put only placeholders in `*.example` files (H-1 happened in an example file).
- Before each push: `git diff origin/<branch>... | grep -iE "password|secret|key|@gmail"`; consider a pre-commit secret
  scanner such as `gitleaks protect --staged` (local tool, nothing uploaded).
- `CONTRIBUTING.md` "Never" list covers secrets and real people's data.

## 4. Done on 2026-12-06 (late evening, with your approval)

**H-1 rotated.** Reuse search (both values, every file under the project, the old OneDrive copy,
`%LOCALAPPDATA%\ConferenceCMS`, XAMPP and MySQL data folders): found only in `server/.env` of the project and of the old
OneDrive copy. The MySQL80 account `cms_app@localhost` (rights: data in `conference_cms` and `conference_cms_test`, the old
Node databases; not the operational data) changed its own password; both `server/.env` files now hold a new password and a
new `SESSION_SECRET`, written by a script that never printed them. Verified: the new password connects, **the old password
is refused** by MySQL, neither file contains the old value. The operational Docker copy and XAMPP never used these values.

**Render and Aiven (not touched; your decision):**
- Render generates its own `SESSION_SECRET` (`render.yaml`: `generateValue: true`). Change it only if someone typed the
  leaked value into Render by hand.
- Render's `DB_PASSWORD` is the Aiven database password typed into the Render dashboard. If that password was ever the same
  as the leaked local one, reset the Aiven user's password in the Aiven console and update `DB_PASSWORD` in Render (then
  redeploy). If they were always different, nothing is needed.

**Step 2 (M-1) done:** see section 5.
