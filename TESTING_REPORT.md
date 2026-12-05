# Testing report, 2026-12-04

How to repeat: `scripts/test-lab/README.md` and `INFRASTRUCTURE_SETUP.md`. All tests used synthetic data, never the real
database.

| Test | Result |
|---|---|
| Browser tests on the PHP server | 118 of 118, no retries |
| Browser tests on the Docker environment (2 copies), final build | 118 of 118, no retries (2026-12-05, 5 batches) |
| Node and PHP comparison | 87 of 88 scenarios identical; 1,630 of 1,632 steps |
| Scalable environment checks (`scalable-test.mjs`) | 22 of 22 |
| Database integration | 63 of 63 |
| PHP / frontend unit tests | 87 of 87 / 144 of 144 |
| API routes present | 368 of 368 |
| Emails created by the browser tests (caught locally) | 50 checked, 0 problems |
| Types, lint, builds | clean |

**The one difference:** for two uploads at the same moment, the old Node service answers 500 to one (a database deadlock). PHP
accepts both. Run against PHP alone, that scenario passes 22 of 22; one wrong expected version number in it was corrected.

Evidence for load balancing, shared limits, files, email and failure handling: `docs/evidence/2026-12-05-scalable-checks.txt`.

Not tested: a public server, real email to many providers, phones and other browsers than Chromium, every permission of every
role by hand.
