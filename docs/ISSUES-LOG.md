# Demo issue dispositions

Scope is the Chapter A rehearsal in [specification #72](https://github.com/Kamunggay/YSP/issues/72). The [PR #73 rehearsal](https://github.com/Kamunggay/YSP/pull/73) reports the original Stage 1–4 walkthrough and extra checks at `2cd560d`. The guide gives the starting records and steps for repeating those checks.

| ID | Disposition | Evidence |
| --- | --- | --- |
| ISS-01 | Legacy fixture superseded | The fixture names Glenn and Efren and assigns their actual rehearsal duties. Chapter membership and duty grants remain distinct from record-specific authority. |
| ISS-02 | Legacy fixture superseded | Efren is the independent reviewer and Glenn is the booth custodian and cashier. The rehearsal includes separate approval checks. |
| ISS-03 | Resolved by fixture and eligibility rules | The opening setup feature test verifies Leader, Efren and Inventory Only are eligible and excludes Glenn and Requester Only. |
| ISS-04 | Does not reproduce with the supported fixture | The rehearsal stockroom and booth location have assigned custodians. |
| ISS-05 | Fixed | The shared access tests and PR duty check cover read-only requisitions and deny unauthorized draft actions. |
| ISS-06 | Fixed | Unreadable reports are hidden and eligible officers retain shared alerts under Alerts & Reports. Covered by the shared access tests. |
| ISS-07 | Fixed | The opening setup feature test checks effective duties and the approved count authorization. |
| ISS-08 | Fixed | Shared access tests and the PR permission check cover the visible tabs and chapter boundaries. |
| ISS-09 | Fixed | Opening browser and feature tests check custody derived from the selected location and reject ineligible counters. |
| ISS-10 | Fixed | Opening browser and feature tests cover selected record references, automatic policies, and incomplete setup. |
| ISS-11 | Fixed | Shared banner tests cover setup blockers, and the incomplete-opening fixture exercises the submission denial. |
| ISS-12 | Disregarded | Out of scope in #72. |
| ISS-13 | Fixed | The opening browser workflow enters counts on saved lines, matches the signed IPC and links the Opening RM. |
| ISS-14 | Fixed | The opening workflow verifies the signed RM and replays the original post after evidence refresh. |
| ISS-15 | Fixed | Stage 2 contract checks and the remediation feature test accept the funded SO shortage filter. |
| ISS-16 | Verified at the first receipt | PR walkthrough reports 40 accepted, 60 open and 2 rejected. The guide includes the separate supplier return and unavailable stock check. |
| ISS-17 | Fixed | The PR walkthrough reports two kits released against verified coverage. The release form names eligible lot locations and clears confirmation when the selected quantity or receipt changes. |
| ISS-18 | Fixed | The PR walkthrough reports 100 checked out, 30 sold, 70 returned and PHP 750.00 remitted. The guide records zero drawer cash after the verified deposit. |
| ISS-19 | Guide delivered | The guide contains fixture preflight, synthetic evidence, actor handoffs, business references and quantities. |
| ISS-20 | Guide delivered | The guide covers reconnect, chapter isolation, variance, refunds and duplicate paper receipts. The PR reports its first six extra checks passed. |
| ISS-21 | Fixed | The PR reports equivalent opening reads coalesced and draft text survived disconnect and reconnect. Read queue and Reverb tests cover relevant client behavior. |
