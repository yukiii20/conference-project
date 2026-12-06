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

## 5. History cleanup done (2026-12-06, with your approval)

- **Recovery copy first:** `%LOCALAPPDATA%\ConferenceCMS\git-recovery-20261206\conference-project-all-refs.bundle` (every
  branch and tag, `git bundle verify` okay), in a folder only your account, SYSTEM and administrators can open. It still
  contains the address: delete it once you are satisfied with the cleaned history.
- **Rewritten:** only the 22 unpushed commits of `php-backend` from the first one that contained the address. In each, only
  the files containing it were changed (`x***@gmail.com`). No published branch was touched; nothing was pushed.
- **Proof:** the final code is byte-identical to before (`git diff` empty); every commit keeps its message, author and date;
  `git fsck` clean; after removing Git's own backup reference and expiring the reflog, **no object in the repository**
  (reachable or not) contains the address.
- **Re-audit after the rewrite:** no keys, tokens or real-length secrets; the only secret pair is H-1 (pushed in
  `609530b`, now rotated and refused). Real names in `src/content/team.ts` are the published team credits (intended).
  This computer's public IP addresses appeared in documents and a test fixture; they are **masked in the current files**
  (example addresses), but **remain in older unpushed commits** of `php-backend` (25 lines). Removing them from history
  would need the same kind of rewrite: your decision.

**Commit ids changed by the rewrites** (sections 5 and 7; earlier reports quote the original ids):

| Original id (quoted in earlier reports) | Id now | Commit |
|---|---|---|
| `ba93f90` | `e0e1052` | Docker cutover: keep live-copy work, single email worker, verified backu |
| `4ff1254` | `3c1449d` | Email queue: wait out provider-wide refusals, clear Brevo diagnostics, c |
| `50b801f` | `65594dc` | Email page: worker, provider and quota status; search, filters, details  |
| `83a5fb1` | `d2bbd42` | Email monitoring panels and a 101-check email verification on the test c |
| `a73e091` | `c921eb6` | Email documentation: system guide, troubleshooting, test report; cutover |
| `4460f6a` | `2ca6cfc` | Cutover readiness recheck: everything ready except Brevo IP authorisatio |
| `af9869b` | `3a8e026` | Brevo accepts this computer's IPv4 address; cutover check passes |
| `451834e` | `094d475` | Cutover to the live Docker copy done; non-interactive cutover confirmati |
| `da9d2bd` | `aaf9a56` | XAMPP backups: keep every backup unless -Keep N is given |
| `a966c80` | `2a5d266` | Docs: mask a team member's email address |
| `5c6d24b` | `af754a8` | Daily operation: logs and queue commands, backup copy to another disk, b |
| `da4eaa2` | `82599c3` | Team setup, contribution rules, current architecture, backup strategy; r |
| `2f68033` | `6c6129d` | Public deployment plan (mandatory vs optional), supervisor demo guide, v |
| `bdd90c4` | `7303196` | Home page: decide which conferences have finished by the platform date,  |
| `c5f6b6b` | `fd6de24` | Sign-up: skip the conference picker once the preselected conference has  |
| `2dca698` | `4245e76` | Contract suite: compare email-log answers without the intentional PHP-on |
| `29849d6` | `5d7c504` | Security probe: Fetch Metadata check, app-page fallback and the 5-per-15 |
| `bd37e9c` | `d8d8bcf` | Gateway also on IPv6 loopback: 'localhost' connections no longer wait ~2 |
| `1b44a6f` | `bc3bb63` | Final verification report, verified daily commands, current open decisio |
| `e512f75` | `8b89401` | Email: open recipients for the operational copy only; convenor invitatio |
| `1bb6b44` | `c72fc5f` | Docker: recipient policy setting (test copy always allow-list; live copy |
| `e7425c7` | `82beb5f` | Database structure and non-sensitive reference rows in Git (database-sch |
| `2b5efef` | `009b664` | Team setup: database structure comes from Git, server/ packages needed f |
| `d147bbd` | `701b065` | Git history audit: one pushed secret pair (rotate), one unpushed persona |
| `48d946d` | `0a9eded` | Git history audit: mask the address that the previous commit repeated by |
| `25f9277` | `621aced` | Docs: real delivery confirmed, recipient policy, invitation retry, IP ch |
| `090f547` | `e136fdf` | Backups: recovery information, file-archive verification, 14-day retenti |
| `4f6eb6a` | `daee7f9` | AGENTS.md: sanitized schema and non-sensitive reference rows may be comm |
| `9b4c56c` | `a0598d6` | Docs: credentials rotated (Render/Aiven decision documented), automatic  |
| `027f905` | `e8ee66e` | Mask this computer's public IP addresses in documents and a test fixture |
| `d202982` | `e73f466` | Docs: history cleanup record with commit id mapping, final tasks status, |
| `022d28f` | `b7f0ace` | Git history audit: how to check Render and Aiven for the leaked values w |
| `b809f01` | `9674f14` | Git history audit: fix variable syntax in the comparison snippet |

## 6. How to check Render and Aiven yourself (nothing there was changed)

The comparison below never shows either value: you paste the value from Render or Aiven at a hidden prompt, and it only
prints whether it equals the leaked one from commit `609530b`.

```powershell
cd C:\Users\ADMIN\Projects\conference-project
$leaked = @{}; git show 609530b:server/.env.example | ForEach-Object { if ($_ -match '^(DB_PASSWORD|SESSION_SECRET)=(.*)$') { $leaked[$Matches[1]] = $Matches[2].Trim() } }
function Test-Leaked([string]$Name) {
  $s = Read-Host "Paste the ${Name} value from Render/Aiven (hidden)" -AsSecureString
  $plain = [Runtime.InteropServices.Marshal]::PtrToStringAuto([Runtime.InteropServices.Marshal]::SecureStringToBSTR($s))
  if ($plain -ceq $leaked[$Name]) { "${Name}: SAME as the leaked value - change it" } else { "${Name}: different - nothing to do" }
}
Test-Leaked DB_PASSWORD      # value from Render > your service > Environment > DB_PASSWORD (or Aiven > service > Users)
Test-Leaked SESSION_SECRET   # value from Render > your service > Environment > SESSION_SECRET
```

Where to find the values:

1. **Render:** dashboard > the old backend service > *Environment*: reveal `DB_PASSWORD` and `SESSION_SECRET` and paste each
   into the prompt. (`SESSION_SECRET` is generated by Render from `render.yaml`, so it is normally different.)
2. **Aiven:** console > the MySQL service > *Users*: show the password of the user named in Render's `DB_USER` and paste it.
   Also note whether that user is called `cms_app`; the leaked password belonged to a local account of that name.
3. If anything prints **SAME**: reset it in Aiven (*Users > Reset password*) and put the new value in Render's
   `DB_PASSWORD`, then redeploy; or generate a new `SESSION_SECRET` in Render. Ask before anyone does this on the shared
   services, and never paste the values into chat, Git or documents.

## 7. Public IP addresses removed from history (2026-12-06, with your approval)

- Second recovery bundle first: `git-recovery-20261206\conference-project-before-ip-cleanup.bundle` (verified; the first
  bundle is kept unchanged until you have checked the cleaned repository).
- Rewritten: the 33 unpushed commits of `php-backend` from the first one that contained this computer's public IPv4/IPv6
  addresses (5 December). They are replaced by documentation examples (`198.51.100.17`, `198.51.100.28`, `2001:db8:...`),
  the same as in the current files. Nothing published was touched; nothing was pushed.
- Verified: final code identical (`git diff` empty); messages, authors and dates identical; 33 commits before and after;
  `git fsck` clean; after expiring the reflog, **no object** in the repository contains the addresses, and none contains
  the team member's personal email address. (The published merge commit of pull request #1 keeps that member's GitHub
  *no-reply* author address, which is public GitHub metadata, not a personal address.)

## 8. Final verification before collaboration (2026-12-06)

Every object in the repository (all commits, files and tags, reachable or not) was searched:

| Check | Result |
|---|---|
| Current `cms_app` password, every password/secret/key in `live.env` | in **no** object |
| Real-length Brevo keys, private keys, AWS keys | none (`xkeysib-` appears only as the synthetic test key) |
| Team member's personal address, this computer's public IPs | none |
| Leaked pair H-1 (`609530b`, published) | still in published history, **rotated and refused**; check Render/Aiven (section 6) |
| Owner's own email address | in two early `README.md` versions of the **published** first commits (4 and 9 October); removed since. Not rewritten (published history) |
| Real names | only the published team credits (`src/content/team.ts`) |
| Ignored, never tracked | `.env` files, `live.env` (outside the project), `logs/`, `database/`, `reference-export/`, root `current_schema.sql`, `/backups/`, dumps |

**Ready for collaboration** once you are satisfied: `php-backend` (unpushed) contains no credential or private data of
its own; the remaining items are in published history and are either rotated (H-1) or your own address. The recovery
bundles in `%LOCALAPPDATA%\ConferenceCMS\git-recovery-20261206` are kept until you have checked the cleaned repository.

## 9. Pre-publication audit for the public repository (2026-12-06)

Decision: the repository stays **public** (portfolio). Audited: the current files, and every object (commit, file) that a
push of `php-backend` would add to GitHub (203 commits, 2,639 objects, all scanned including this audit; `origin/php-backend` is an ancestor, so the push
is a fast-forward and overwrites nothing).

| Check | Result |
|---|---|
| API keys, private keys, cloud keys, GitHub tokens | none |
| Current secrets: live copy, test copy, XAMPP and old Node settings (every password/secret/key value) | none found in any object to publish |
| Previously leaked pair H-1 | rotated; the old password is refused by MySQL (re-checked); Render/Aiven check pending (section 6) |
| Personal email addresses | none of real people; the project's own contact address (intended); synthetic test addresses only |
| Public or private IP addresses | none (documentation examples only: `198.51.100.x`, `2001:db8::`) |
| Real user records, password hashes, dumps | none (the only hash is a fixed timing constant; `scripts/test-lab/load-seed.sql` creates synthetic `load-N@example.com` users) |
| Private documents, uploads, backups, logs, `.env` | none tracked; `.gitignore` covers them (tested on 23 sample paths); `.dockerignore` is an allow-list and the image contains no `.env` (CI check run locally) |
| Screenshots | synthetic test data only (checked visually) |
| Operational names in reports | replaced by neutral labels in the current files; **older versions in the commits to publish still mention** two real conference names, one first name and masked addresses (`x***@gmail.com`), about 45 lines: low sensitivity, no credentials or full addresses. Removing them needs one more rewrite of unpushed commits (your decision) |
| Already public before this work | the rotated pair H-1 (`609530b`) and the owner's address in two early `README.md` versions (October); not rewritten (published history) |

Fixed during this audit: `reports/` in `.gitignore` hid new files in both Reports modules (now anchored to `/reports/`);
generated schema files and the worker stop file under `backend-php/storage` are ignored; Vercel no longer builds
`php-backend`; the CI route inventory lists the email page routes.

## 10. Operational names removed; publication audit (2026-12-06, with your approval)

- Third recovery bundle first: `git-recovery-20261206\conference-project-before-name-cleanup.bundle` (verified).
- Rewritten: the 204 unpublished commits. In Markdown reports only, real conference names, a first name and masked
  addresses became neutral labels (`conference A`, `conference B`, `the invitee`, `x***@gmail.com`); one commit message
  was neutralised. No code file changed; authors, dates and subjects identical; `git fsck` clean.
- Published team credits (`src/content/team.ts`, the site footer) keep the team members' names on purpose.
- Audit of everything a push would publish (204 commits, 2,642 objects): no keys, tokens or private keys; none of 20
  current secret values (live copy, test copy, XAMPP, old Node settings, test lab); no personal addresses (only package
  authors' public addresses in `composer.lock` and synthetic test addresses); no IP addresses of this computer; no
  operational names.
- **Open before publishing:** the Render/Aiven comparison (section 6) can only be done by you; GitHub settings need you
  signed in.

The mapping table in section 5 now shows the ids after this rewrite.

