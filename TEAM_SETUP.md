# Team setup

How a project member gets the Conference CMS running on their own Windows computer, with **synthetic data only**. Nobody
on the team needs, or should receive, the real database, the Brevo key or anyone's password. Rules for changes:
`CONTRIBUTING.md`.

## 1. What runs where

| Part | Folder | Technology | Used for |
|---|---|---|---|
| Frontend | `src/` | React 19, TypeScript, Vite, Tailwind | every page |
| Backend (authoritative) | `backend-php/` | PHP 8.2+ (8.3 used), Laravel 12 kernel, MySQL 8 | the API under `/api`, email worker, scheduler |
| Old backend (reference only) | `server/` | Node/Express | frozen; only for comparison tests. Do not add features |
| Docker environments | `deploy/scalable/`, `Dockerfile` | nginx, PHP-FPM ×2, MySQL, Redis, S3 store, Mailpit | test copy (8090) and the owner's operational copy (8080) |
| Tests | `backend-php/tests`, `src/**/*.test.ts`, `e2e/`, `scripts/` | PHPUnit, Vitest, Playwright, Node scripts | see section 6 |

## 2. Install the tools (once)

| Tool | Version | Notes |
|---|---|---|
| Git for Windows | current | includes Git Bash, used by `scripts/test-lab/lab.sh` |
| Node.js | 24 (22+ works) | `node -v` |
| PHP | 8.2 or newer, with `pdo_mysql`, `mbstring`, `openssl`, `curl`, `fileinfo`, `zip`, `gd` | XAMPP's PHP is fine |
| Composer | 2.x | |
| MySQL Server | 8.0 | only its programs are needed: the test lab starts its own throwaway server on port 3399 |
| Docker Desktop | current, WSL 2 backend | for the Docker test copy (option B). Install, choose "Use WSL 2", restart, wait for "Engine running". 8 GB RAM recommended; *Settings > Resources* may limit it |

**Operating system:** the helper scripts (`*.bat`, `scripts\*.ps1`, `scripts/test-lab/lab.sh` in Git Bash) are written for
Windows 10/11. On macOS or Linux the application itself runs, but those scripts do not; use Docker Compose and the
commands inside the scripts by hand.

## 3. Get the code and install packages

```bash
git clone <repository URL> conference-project
cd conference-project
git switch php-backend          # the working branch; main still holds the old Node deployment
npm ci                          # frontend and test tools (exact versions from package-lock.json)
cd backend-php && composer install && cd ..
cd server && npm ci && cd ..    # the frozen Node reference: the test lab's account seed and the contract tests use it
npx playwright install chromium # browser for the end-to-end tests
```

Do not run the project from a OneDrive, Dropbox or Google Drive folder (file locks, and private files must not sync).

**No `.env` file is needed.** The test lab and the Docker test copy generate their own settings and passwords on your
computer (`%LOCALAPPDATA%\ConferenceCMS\test-lab`, `...\scalable\scalable.env`). Never copy anyone else's `.env`, and
never put real keys into the project folder. Only someone running their own XAMPP-style setup needs
`backend-php\.env`, made from `backend-php\.env.example`.

## 4. The database structure (in Git)

`database-schema/current_schema.sql` (71 tables, 14 triggers) and `database-schema/reference/*.csv` (roles, permissions,
email templates, deadline types) are in Git. They contain no personal data. The setup scripts use them automatically;
nothing to copy by hand. Never put a real database dump in the project folder or in Git.

**Verified on 2026-12-06:** a fresh clone in an empty folder, after the commands of section 3, built the test-lab database
from these files with every synthetic account, and the main browser test file passed (19 of 19).

## 5. Run it

**A. Test lab (recommended first; no Docker):** a throwaway MySQL on port 3399 with synthetic accounts.

```bash
bash scripts/test-lab/lab.sh up       # creates the throwaway databases from database-schema/ (about 2 minutes the first time)
bash scripts/test-lab/lab.sh build    # builds the frontend the tests use
bash scripts/test-lab/lab.sh e2e main.spec.ts   # one browser test file
bash scripts/test-lab/lab.sh down
```

**B. Docker test copy (the full scalable setup):** `start-scalable.bat` (the first start builds the images and the
synthetic database: about 10 minutes), then http://localhost:8090; every email it sends is caught at
http://localhost:8026. Stop with `stop-scalable.bat` (data kept), restart with `restart-scalable.bat`.

Synthetic accounts (password `Str0ng!Pass1`, test data only):

| Account | Role | Sign in at |
|---|---|---|
| `e2e-admin@example.com` | Super Admin | http://localhost:8090/super-admin/login |
| `e2e-convenor@example.com` | convenor of "E2E Test Conference" | http://localhost:8090/c/e2e-conf/login |
| `e2e-manager@example.com`, `e2e-reviewer@example.com`, `e2e-chair@example.com`, `e2e-staff@example.com`, `e2e-author@example.com` | manager, reviewer, session chair, staff, author | the same conference page |
 Passwords for this copy are generated on your
computer in `%LOCALAPPDATA%\ConferenceCMS\scalable\scalable.env`.

**C. Frontend development with hot reload** (against the Docker test copy; verified 2026-12-06):

1. Once: add `CLIENT_ORIGINS=http://localhost:5173` to `%LOCALAPPDATA%\ConferenceCMS\scalable\scalable.env` (without
   it, saving anything from the dev server is refused with 403 by the origin check), then `restart-scalable.bat`.
2. Each time, in PowerShell: `$env:VITE_API_PROXY_TARGET = 'http://localhost:8090'; npm run dev`, then open
   http://localhost:5173. Edits to `src/` appear at once.
3. Backend (PHP) changes reach the test copy with `powershell -ExecutionPolicy Bypass -File scripts\scalable.ps1 update`.

**D. Backend (PHP) development loop:** change code in `backend-php/app` (one folder per feature module under
`app/Modules`), then:

1. `cd backend-php && php vendor/bin/phpunit` (seconds; no database);
2. `php scripts/check-route-inventory.php` when you add or change routes;
3. try it in a browser: `scripts\scalable.ps1 update` (rebuilds the test copy, 2–4 minutes), or run the browser tests that
   cover it in the lab (`lab.sh sync`, then `lab.sh e2e <file>.spec.ts`; the lab runs your working copy directly).

You do **not** need `start-live.bat`, `live.env`, XAMPP's `backend-php\.env` or Brevo: those belong to the owner's
operational copy.

## 6. Tests before every pull request

| What changed | Run |
|---|---|
| PHP | `cd backend-php && php vendor/bin/phpunit` (no database, no network) |
| Frontend | `npm run lint`, `npm test`, `npm run build` |
| A page or flow | `bash scripts/test-lab/lab.sh build` then `lab.sh e2e <file>.spec.ts` (one browser worker) |
| Email, invitations, queue | Docker test copy: `node scripts/email-verify.mjs` |
| Docker files, replicas, storage | Docker test copy: `node scripts/scalable-test.mjs` |
| Access control | Docker test copy: `node scripts/security-probe.mjs` |

Run one heavy suite at a time; the browser tests need about 2 GB of free memory.

## 7. Your environment is isolated

- You do not need the project owner's computer: everything above runs on yours, with its own databases.
- You cannot reach the owner's operational CMS: it listens only on the owner's computer (`127.0.0.1`), and its database
  and passwords are not in Git.
- You cannot send real email through the owner's Brevo account: the key exists only on the owner's computer. Your test
  copy and lab deliver only to synthetic `@example.com`-style addresses, caught locally; databases named `test`,
  `verify` or `restore` can never send real email, whatever the settings.

## 8. Safety rules that protect real data

- Every test script refuses to run unless it finds the synthetic test conference (`e2e-conf`), so it cannot touch the
  operational copy. Keep that check in any new script.
- Databases whose name contains `test`, `verify` or `restore` can never send real email; outside production only
  addresses on `EMAIL_ALLOWED_RECIPIENTS` can receive email at all.
- Test accounts use `@example.com`; never use a real person's address in tests or fixtures.
- Never commit `.env` files, keys, dumps, `reference-export/`, `logs/` or screenshots of real data (`.gitignore` covers
  them; check `git status` before committing).

## 9. Onboarding checklist (new team member)

Tick each line; ask the owner only for repository access — never for database files, `.env` files or Brevo keys.

- [ ] GitHub account added as a collaborator (owner), two-factor sign-in on
- [ ] Tools installed (section 2): Git, Node 22, PHP 8.3 + Composer, MySQL Server 8.0 (for the lab's throwaway server), Docker Desktop (WSL 2)
- [ ] `git clone …`, `git switch php-backend`, `npm ci`, `composer install` (backend-php), `npm ci` (server), `npx playwright install chromium` (section 3)
- [ ] Test lab works: `bash scripts/test-lab/lab.sh build` then `bash scripts/test-lab/lab.sh e2e main.spec.ts` → PASS
- [ ] Docker test copy works: `start-scalable.bat` → http://localhost:8090, sign in as `e2e-convenor@example.com` / `Str0ng!Pass1`
- [ ] UAT data: `node scripts/uat-setup.mjs` → "Ready"; accounts in UAT_GUIDE.md section 3; caught email at http://localhost:8026
- [ ] Frontend change with hot reload (section 5 C) shows up at http://localhost:5173
- [ ] Backend change: `bash scripts/test-lab/lab.sh sync`, then the affected tests (section 6)
- [ ] Database change: a reviewed SQL file in `database-schema/changes/` (CONTRIBUTING.md "Database changes")
- [ ] Branch → commit → push → pull request into `php-backend` (CONTRIBUTING.md); CI green; one review
- [ ] Merge conflict practice: `git fetch && git rebase origin/php-backend` on your branch (CONTRIBUTING.md "Merge conflicts")
- [ ] Read section 8 (safety rules). You never need, and must never ask for, the operational database, its files or credentials.
