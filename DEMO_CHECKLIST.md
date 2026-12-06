# University demonstration checklist

Step-by-step script: `SUPERVISOR_DEMO_GUIDE.md`. Likely questions: `VIVA_QUESTIONS.md`. Demonstrate on the **test copy**
(synthetic data, email caught locally), never on the operational CMS.

## The day before

- [ ] Restart Windows once and check that the CMS came back by itself (**CMS Status**: everything running, "Last backup: OK").
- [ ] `start-scalable.bat` → "Ready: http://localhost:8090"; sign in once as `e2e-admin@example.com` (password in
      `SUPERVISOR_DEMO_GUIDE.md`) to make sure the synthetic accounts work.
- [ ] Run the quick checks on the test copy (about 10 minutes, one at a time):
      `node scripts\scalable-invite-check.mjs` (6/6) and `node scripts\security-probe.mjs` (38/38).
- [ ] Optional: `start-scalable.bat -Monitoring` and open http://localhost:3001 to see the dashboards.
- [ ] Charge the laptop; plan for no internet (everything runs locally; only real email needs internet).
- [ ] Print or open `HANDOVER.md` (architecture table and test results) and `docs/images/diagrams/`.

## 30 minutes before

- [ ] Close other programs; at least 3 GB of free memory (Task Manager).
- [ ] Docker Desktop shows "Engine running".
- [ ] Browser windows ready: Super Admin (http://localhost:8090/super-admin/login), convenor in a private window
      (http://localhost:8090/c/e2e-conf/login), Mailpit (http://localhost:8026).
- [ ] A small PDF ready for the paper upload.
- [ ] If sign-in says "too many attempts": wait 15 minutes, or reset the **test copy's** limits
      (`SUPERVISOR_DEMO_GUIDE.md`, "If something goes wrong").

## During the demonstration (points to show)

- [ ] Public conference page; responsive layout on a narrow window.
- [ ] Super Admin creates a conference and invites a convenor; the email arrives in Mailpit; the link works once.
- [ ] Convenor invites a reviewer; author submits a PDF (private file); reviewer reviews; convenor decides (email).
- [ ] Programme, registration and payment receipt, QR ticket and check-in, certificate and its public verification.
- [ ] Email log: status tiles, Details with preview (links hidden), "Accepted by provider" versus "Delivered".
- [ ] Resilience: stop one application container (`docker stop cms-scalable-app-<n>`) and keep using the site.
- [ ] Security: an author opening a convenor page gets "not allowed" from the server.
- [ ] Architecture slide or `docs/ARCHITECTURE.md`; test results table from `HANDOVER.md` section 6.

## Be ready to explain

- [ ] Why a modular monolith; how copies share sessions, files and limits (`VIVA_QUESTIONS.md` 1–5).
- [ ] How email works and why "accepted" is not "delivered" (16–18).
- [ ] Security measures (9–15) and what is not production-ready yet (23).

## Afterwards

- [ ] `stop-scalable.bat` (the operational CMS keeps running).
