# Combined Stage 3 contract handoff

Candidate package for [specification #38](https://github.com/Kamunggay/YSP/issues/38). Implementation readiness requires combined approval from Efren, Glenn and Leader.

## Inventory

| Inventory | Count |
| --- | ---: |
| HTTP operations | 64 |
| Action duties | 28 |
| Controlled CLI procedures | 1 |
| Stage 3 CLI policies | 6 |
| Reused Stage 1 CLI policies | 3 |
| Additive evidence purposes | 4 |
| Internal participants | 7 |
| Stage 2 procurement compatibility extensions | 4 |
| Stage 3 committed event definitions | 5 |
| Inherited event definitions | 6 |
| HTTP worked cases | 138 |
| CLI worked cases | 7 |
| Participant worked cases | 21 |
| Compatibility worked cases | 6 |
| Event worked cases | 10 |
| Schema/example checks | 1817 |

[handoff.yaml](handoff.yaml) maps every HTTP operation to its method, path, owner, UI consumer, reviewers, action and notification disposition. It includes CLI policy and participant definitions, additive evidence and Stage 1/2 compatibility, committed and inherited events, and requirement IDs keyed to the rows in [agreement.md](agreement.md#12-requirement-traceability--downstream-acceptance-obligations).

Glenn owns Buyer and SO intake, demand, reservations and UI consumption. Efren owns invoicing, verified payments and ORs, coverage, Customer DR and the Track 1 Finance report. Efren and Glenn share deadline enforcement. Leader coordinates contract review and owns shared evidence, setup and outbox, derived alerts and the Stage 2 RepF/receiving integration.

Stage 4 booth operations, ADJ and returns, exchange execution and Finance refund execution are deferred. Stage 3 exposes the read-only `FinancialResolutionObligation` seam. Track 1 printing covers chapter Finance reconciliation. Booth reporting and binary PDF/CSV exports are deferred.

## Downstream acceptance

Contract validation checks the referenced worked cases. Implementation acceptance requires authenticated HTTP against real MySQL with controlled CLI policy setup and internal deadline catch-up through `evaluated_at`, plus a separate connected browser rehearsal. The HTTP surface has zero routes for those controlled seams.

| Downstream scenario | Required runtime verification |
| --- | --- |
| `covered-signed-release` | Reject SI-only, unverified screenshot-only and under-covered deposit releases with `409 insufficient_release_coverage`. Post a fully covered signed Customer DR. |
| `unpaid-available-expiry` | At 48 elapsed hours release only unpaid available SO units. Preserve RF, paid and funded reservations, use the exact variant-scale floor for partial credit, retain fractional credit, and reject drawing deposit coverage from another line. |
| `unfunded-backorder-lapse` | At 48 hours lapse unfunded accepted backorder quantities, write a linked SI adjustment, block SO-funded RepF/PO with `409 so_funding_gate_unmet`, and retain the partial payment as a pending Stage 4 obligation. |
| `deadline-races` | Exercise both MySQL row-lock winners. Verification committed before expiry protects covered stock or funded backorder. At or after the boundary, expiry still applies and verified credit follows the late-payment flow. |
| `late-payment` | Verify real late credit after stock was allocated elsewhere. Recheck availability for a fresh paid reservation with expiry history, new buyer backorder acceptance, or a pending `late_payment_no_stock` obligation. |
| `installments-and-duplicate-reference` | Reconcile a PHP 400 deposit plus PHP 600 later payment as exactly PHP 1,000. Consume coverage once across partial releases and reject a duplicate account/channel reference across chapters without disclosing the other record. |
| `sale-eligible-stock-and-returned-order` | Exclude restricted distribution-only and uninterpreted same-SKU stock. Preserve returned SO history and release unneeded reservations. Block deposit and procurement on cost exceedance until independent resolution. |
| `funded-procurement-and-receiving` | Allow chapter-funded RF/ROP without a buyer OR. Require approved cost and verified OR funding for SO shortages, isolate mixed demand, and atomically protect accepted PO-RM units for the funded SO. |
| `funded-cancellation` | Flag open linked RepFs/POs with `linked_demand_canceled: true`, preserve supplier commitments and buyer funds, and block SO closure without releasing paid stock or forfeiting credit. |
| `dual-mode-evidence-and-recovery` | Match canvas PNG and signed paper scans, invalidate the proof on material revision, and use Sales, Finance and Customer Release action receipts after uncertain responses without posting a second handover or OR. |
| `connected-ui` | On three laptops over the real HTTPS/WSS gateway, exercise authorized searchable pickers without manual UUID, version or evidence copying, both DR signature modes, and live refresh and reconnect without double posting or losing unsaved edits. |

## Combined human review

| Reviewer | Status |
| --- | --- |
| Efren | Pending actual combined review |
| Glenn | Pending actual combined review |
| Leader | Pending actual combined review |
