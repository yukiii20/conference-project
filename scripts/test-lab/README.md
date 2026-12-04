# Test lab

Runs the browser tests, the Node/PHP comparison and the load test on a throwaway MySQL server
(127.0.0.1:3399, data in `%LOCALAPPDATA%\ConferenceCMS\test-lab`). It never reads `backend-php\.env` and never
touches the working database. Email is caught locally.

Run from Git Bash; one thing at a time, because browsers use a lot of memory:

```bash
bash scripts/test-lab/lab.sh sync        # after changing PHP or server code
bash scripts/test-lab/lab.sh build       # after changing the frontend
bash scripts/test-lab/lab.sh e2e         # 118 browser tests; continues where it stopped
bash scripts/test-lab/lab.sh contract    # 88 comparison scenarios; continues where it stopped
bash scripts/test-lab/lab.sh load 1 10 25
node scripts/test-lab/check-mail.mjs "$LOCALAPPDATA/ConferenceCMS/test-lab/mail"
bash scripts/test-lab/lab.sh status      # or: reset-progress, reseed, down
```

Expected comparison result: 87 scenarios identical. Scenario 71 differs because the old Node service answers 500 (a
database deadlock) to one of two simultaneous uploads; the PHP application accepts both. `REFERENCE=http://127.0.0.1:4200`
runs a scenario's own assertions against PHP only.
