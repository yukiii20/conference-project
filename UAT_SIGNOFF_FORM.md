# User acceptance sign-off form

For the release candidate **533e289** (images `conference-cms:candidate` sha256:2af64ffe6e19…,
`conference-cms-gateway:candidate` sha256:fbed2144ed0a…). Filled in **by hand by the testers and the owner after the
tests**. An empty box means "not done". Nothing on this form is pre-filled as passed.

## 1. Testers

| Name | Roles tested | Devices / browsers used | Tracker returned (file name) | Date | Signature |
|---|---|---|---|---|---|
| | | | | | |
| | | | | | |
| | | | | | |
| | | | | | |

At least one tester for each role did **not** build the system: ☐ yes

## 2. Results (from the trackers' Summary sheets)

| Area | Scenarios | Run | Passed | Failed | Blocked | Notes |
|---|---:|---:|---:|---:|---:|---|
| Conference lifecycle (E, R, S, V, D, P, G, C, T, Q, K, L, O, N, A) | 94 | | | | | |
| QR camera (QC-1…9; UAT_QR_CAMERA_CHECKLIST.md) | 9 | | | | | |
| Physical devices (DV-1…9 × devices; PHYSICAL_DEVICE_TEST_PLAN.md) | 9 per device | | | | | |
| Certificate acceptance (CA-1…8; UAT_CERTIFICATE_CHECKLIST.md) | 8 | | | | | |

Device classes **not** tested (list them; they are not counted as passed): ______________________________

## 3. Defects

| | Critical | High | Medium | Low |
|---|---:|---:|---:|---:|
| Reported | | | | |
| Fixed and verified | | | | |
| Still open | | | | |
| Open and accepted by the owner in writing (list the numbers) | — | — | | |

## 4. Criteria (UAT_GUIDE.md §8)

- ☐ Every scenario run by at least one tester; every role used by someone who did not build the system
- ☐ Camera checks on at least one Android phone and one iPhone
- ☐ Device checks on every starred device class the team has
- ☐ Certificate checks in Acrobat Reader and one other reader, and on paper
- ☐ No open Critical or High defect
- ☐ Every open Medium/Low defect accepted in writing below

Accepted open defects and reasons: ______________________________________________

## 5. Owner decision

☐ **UAT passed** for release candidate 533e289  ☐ **UAT not passed** (re-test after fixes; a fix makes a new candidate)

Owner: ____________________  Date: ____________  Signature: ____________________

Passing UAT approves nothing else: each release step still needs its own approval (FINAL_DEPLOYMENT_HANDOVER.md §12).
