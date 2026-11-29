# Stage 3 canonical operation agreement

Specification: [#38](https://github.com/Kamunggay/YSP/issues/38), Tickets `01`–`02` (`stage3-contracts-01` baseline + `stage3-contracts-02` Sales Order lifecycle). Candidate for Efren's consequential-boundary review, Glenn's SO/UI consumer review, and Leader's coordination review; automated contract validation does not constitute human sign-off. Source PRD, TRD, ADR 0001, ADR 0004, ADR 0005, `CONTEXT.md`, and `GLOSSARY.md` retain governing authority.

This slice delivers only the canonical Stage 3 OpenAPI 3.1.1 specification (`openapi.yaml`), worked examples (`examples.yaml`), standards-aware validator (`validate.py`), pinned dependency list (`validation-requirements.txt`), and this normative operation agreement. Zero Laravel runtime code, database migrations, React UI components, or CI workflow changes are included.

## 1. Shared Stage 1 & Stage 2 conventions inherited verbatim

All Stage 3 routes live under `/api/v1/chapters/{chapter_id}/...` and reuse Stage 1 and Stage 2 transport and authority rules verbatim:

| Concern | Verbatim rule carried into Stage 3 |
| --- | --- |
| Session & CSRF security | Same-origin `ysp_session` cookie + full MFA (`browserSession`) on all protected routes; exact configured `Origin` + URL-decoded `X-XSRF-TOKEN` (`csrfProof`) on all unsafe methods. Zero bearer tokens or client-selectable roles. |
| Caching | `Cache-Control: no-store` on every response, including errors, `204`, and future `/print` HTML views. |
| Idempotency & replay | Unsafe mutations require `X-Action-Key` UUID scoped to `chapter + immutable actor + operationId` with RFC 8785 canonical validated payload fingerprinting, emit `X-Action-Replayed: true\|false`, replay authorized identical repeats before version/state checks, and return `409 action_key_conflict` on changed payloads. Rejected/rolled-back writes leave keys unconsumed. |
| Pagination | `limit` integer `1..100` (default `25`), opaque 5-minute snapshot-bound `cursor` (`page: {next_cursor, snapshot_version}`). Expired or mutated snapshot returns `409 snapshot_stale`; unknown, repeated, or malformed selectors return `400 invalid_selector`. |
| Scalars & closed objects | Lowercase `Uuid`, UTC `UtcInstant` (`YYYY-MM-DDTHH:MM:SS.ffffffZ`, displayed in `Asia/Manila`), nonnegative exact variant-scale `StockQuantity` (`0..6`), two-decimal `PhpAmount`, Stage 1 `BoundedRestriction`, closed schemas (`additionalProperties: false`), anchor-free YAML. |
| Error & blocker envelopes | Closed `Error`, `ValidationError` (`code: invalid_input`, RFC 6901 pointers, `fields[*].code` in `{required, invalid_format, too_long, unexpected_field, invalid_type}`), `SetupBlocked` (`error.blockers: SetupBlocker[]`), and `Stage3Conflict` (`failed_intent_committed: false`, authorized `current` or `null`, `setup_blockers`). Uniform `404` (`chapter_not_found`, `resource_not_found`, `operation_not_found`) after current chapter admission. |

## 2. Explicit legacy supersession and Stage 1/2 compatibility

- **Full supersession (`x-stage3-supersession`):** Canonical Stage 3 routes completely supersede all legacy non-canonical placeholder routes in `backend/routes/api.php` for buyers (`/buyers`), sales orders (`/sales-orders*`), and handovers (`/handovers*`, `/operations/by-idempotency-key/{key}`, global `/api/v1/handovers*`, `/api/v1/operations/by-idempotency-key/{key}`).
- **Stage 1 & Stage 2 preservation (`x-stage1-stage2-compatibility`):** Existing Stage 1 and Stage 2 operations remain intact unless explicitly extended additively (in Ticket 01: `EvidencePurpose` on Stage 1 `/evidence*` and Stage 2 `GET /candidates/evidence`).

## 3. Ownership and UI consumer obligations (Ticket 01)

| Canonical ID | Kind | Backend owner | UI / caller consumer | Reviewers |
| --- | --- | --- | --- | --- |
| `recordPolicy` (`x-controlled-procedures`) | Controlled CLI-only procedure (zero public HTTP routes) | Leader | Glenn consumes resulting `SetupBlocker`s only | Efren, Glenn |
| `checkEvidenceBinding` (`x-stage3-evidence-participants`) | Internal synchronous participant (reused verbatim from Stage 1/2) | Leader | Glenn (`so_buyer_acceptance_evidence`), Efren (`payment_*_proof`, `customer_dr_acknowledgment`) | Efren, Glenn |
| `listBuyers`, `createBuyer`, `readBuyer`, `replaceBuyer` (`/buyers*`) | Public HTTP (`buyers.read` / `buyers.manage`) | Glenn | Glenn Stage 3 Buyer & SO UI | Efren, Leader |
| `findSalesOperationByKey`, `readSalesOperation` (`/sales-operations/*`) | Public safe HTTP `GET` recovery (`sales_operations.read` + original actor + origin duty) | Glenn | Glenn uncertain-retry recovery UI | Efren, Leader |
| `listSalesOrders`, `createSalesOrder`, `readSalesOrder`, `replaceSalesOrder`, `submitSalesOrder`, `reviewSalesOrder`, `reviseSalesOrder`, `reserveSalesOrderStock`, `recordSalesOrderAcceptance`, `recordSalesOrderCommunication`, `listSalesOrderCommunications`, `cancelSalesOrder`, `listSalesOrderHistory`, `readSalesOrderVersion`, `listSalesOrderRelatedRecords`, `printSalesOrder` (`/sales-orders*`) | Public HTTP (`sales_orders.read` / `sales_orders.manage` / `sales_orders.review` / `sales_orders.reserve` / `sales_orders.cancel`) | Glenn | Glenn Stage 3 Sales Order intake, review, split, acceptance, contact, print UI | Efren, Leader |
| `reserveSoStock`, `consumeSoReservation` (`x-stage3-reservation-participants`) | Internal synchronous participants (zero public HTTP routes) | Glenn | Glenn (`reserveSalesOrderStock`), Leader (`postReceivingReport`), Efren (`postCustomerRelease`) | Efren, Leader |
| `listBuyerCandidates` (`GET /candidates/buyers`) | Public safe HTTP `GET` searchable picker | Glenn | Glenn SO/Payment/Customer-DR officer pickers | Efren, Leader |
| `listPaymentAccountCandidates` (`GET /candidates/payment-accounts`) | Public safe HTTP `GET` searchable picker | Efren | Glenn SO payment submission/verification pickers | Glenn, Leader |
| `listEvidenceCandidates` (`GET /candidates/evidence`) | Public safe HTTP `GET` (additive Stage 3 `EvidencePurpose` extension) | Leader | Glenn Stage 3 evidence upload/match UI | Efren, Glenn |

**UI consumer rules (Glenn):**
- Officers must select buyers, approved payment accounts, and ready evidence manifests exclusively via searchable server-filtered pickers (`q`, `buyer_type`, `channel`, `purpose`/`record_id`)—never by manually typing raw internal UUIDs, versions, or evidence hashes.
- Pickers supply convenience metadata only; every write endpoint revalidates chapter membership, current duties, effective CLI policies, buyer eligibility, and optimistic versions inside the commit MySQL transaction.

## 4. Controlled CLI-only policies and fixed 48-hour clock invariants

Zero public HTTP policy-mutation routes exist in Stage 3. Every Stage 3 policy uses Stage 1's controlled CLI `recordPolicy` procedure with `CHAPTER_HEAD` (`operational`) or `FINANCE` (`financial`) approvals and optimistic `expected_version`. Missing, unapproved, not-yet-effective, or expired policies block affected operations with `409 setup_blocked` (`SetupBlocker[]`), never silent defaults.

| Setting key / family | Scope & approval owner | Value schema | Enforcement & consumers |
| --- | --- | --- | --- |
| `reference_series` (`SO`) | Chapter, `operational` (`CHAPTER_HEAD`) | `SoReferenceSeriesPolicyValue` | `Asia/Manila` yearly `SO` counter (`width: 6..12`), allocated once-only on `submitSalesOrder` (Ticket 02). |
| `reference_series` (`DR`) | Chapter, `operational` (`CHAPTER_HEAD`) | `DrReferenceSeriesPolicyValue` | `Asia/Manila` yearly `DR` counter (`width: 6..12`), allocated once-only on `prepareCustomerRelease` (Ticket 05). |
| `reference_series` (`SI`) | Chapter, `financial` (`FINANCE`) | `SiReferenceSeriesPolicyValue` | `Asia/Manila` yearly `SI` counter (`width: 6..12`), allocated once-only on `issueSalesInvoice` (Ticket 03). |
| `reference_series` (`OR`) | Chapter, `financial` (`FINANCE`) | `OrReferenceSeriesPolicyValue` | `Asia/Manila` yearly `OR` counter (`width: 6..12`), allocated once-only on `verifyPaymentAndIssueOr` (Ticket 03). |
| `payment_accounts` | Chapter, `financial` (`FINANCE`) | `PaymentAccountsPolicyValue` | Approved chapter `cash` treasuries (`masked_account_number: null`) and official chapter `gcash` accounts (`masked_account_number` required). Enforced by `listPaymentAccountCandidates` and payment verification (`PAY-01`). |
| `so_sales_policy` | Chapter, `financial` (`FINANCE`) | `SoSalesPolicyValue` | Discount limits (`max_preparer_discount_percent <= max_reviewer_discount_percent`), `require_reason_above_discount_percent`, `default_pickup_window_days` (`1..90`), `allow_custom_pickup_deadline`, `require_independent_so_review: true`, `allow_unapproved_price_override: false`. |
| `price` *(reused Stage 1)* | Variant, `financial` (`FINANCE`) | `CataloguePricePolicyValue` | Reused verbatim from Stage 1 for approved SO unit selling prices (Ticket 02). |
| `quantity_scale` & `valuation_rounding` *(reused Stage 1)* | Variant / Chapter | `CatalogueQuantityPolicyValue`, `OpeningValuationPolicyValue` | Reused verbatim for exact decimal quantities (`0..6`) and two-decimal PHP valuation. |

**Fixed 48-hour clock invariants (`x-stage3-clock-invariants`):** `RSV-01` (48 elapsed UTC hours on unpaid available-stock SO reservations) and `RSV-04` (48 elapsed UTC hours on accepted backorder funding) strictly evaluate `now >= expires_at` with zero policy overrides and zero public HTTP clock-bypass routes.

## 5. Additive `EvidencePurpose` and `checkEvidenceBinding`

Stage 3 extends `EvidencePurpose` additively on Stage 1 `/evidence*` and Stage 2 `GET /candidates/evidence` with:
- `payment_submission_proof` (optional unverified buyer screenshot/deposit slip)
- `payment_verification_proof` (Finance verification artifact)
- `customer_dr_acknowledgment` (dual-mode on-device `canvas_signature` PNG or `signed_paper_scan`)
- `so_buyer_acceptance_evidence` (optional written backorder/partial acceptance proof)

Leader's `checkEvidenceBinding` internal participant is reused verbatim with zero public readiness-token HTTP routes.

## 6. Chapter-scoped Buyers, Candidate Pickers & Action-Receipt Recovery

- **Buyers (`/buyers`, `/buyers/{buyer_id}`, `Glenn`):** Buyers are chapter-scoped records (`member | external`, `active | archived`) with `login_account_supported: false` (zero buyer login accounts). Mutations enforce `buyers.manage`, `Origin` + `X-XSRF-TOKEN`, `X-Action-Key`, and optimistic `expected_version`/`expected_material_version` (`409 version_conflict` returns authorized `current: Buyer | null`). `BuyerSnapshot` guarantees immutable buyer metadata on downstream SO, SI, OR, and Customer DR records even when the Buyer profile is later updated or archived.
- **Buyer picker (`GET /candidates/buyers`, `Glenn`):** Requires `buyers.read`; returns only `active` same-chapter buyers ordered by `display_name` ascending then `buyer_id` ascending, filtered server-side by `q` and `buyer_type`, under a 5-minute snapshot-bound cursor (`409 snapshot_stale`).
- **Payment account picker (`GET /candidates/payment-accounts`, `Efren`):** Requires `payment_accounts.read`; returns only `active: true` accounts from the chapter's effective `FINANCE`-approved `payment_accounts` policy ordered by `account_code` ascending then `payment_account_id` ascending, filtered by `q` and `channel` (`all | cash | gcash`). Returns `409 setup_blocked` (`approval_owner: FINANCE`) when `payment_accounts` is missing, unapproved, not yet effective, or expired.
- **Recovery (`/sales-operations/by-key`, `/sales-operations/{operation_id}`, `Glenn`):** Restricted to the original immutable actor who still holds current chapter membership, `buyers.read` (plus `sales_orders.read` in Ticket 02), and the originating mutation's current duty; unknown, in-flight, foreign-chapter, or other-actor lookups return uniform `404 operation_not_found`. Query strings containing `action_key` must never be logged.

## 7. Sales Order Lifecycle, Lot-Interval Reservations, Acceptance, Cancel & Stage 4 Seam (Ticket 02)

- **Independent SO axes (`x-stage3-so-transitions`, `TR-09`):** Top-level SO status (`draft | pending_review | returned_for_revision | approved | partially_fulfilled | fulfilled | canceled | closed`) and per-line `demand_state` (`unsplit | reserved_unpaid | reserved_paid_protected | payment_hold_reservation_expired | backorder_pending_cost | backorder_cost_review_required | backorder_awaiting_acceptance | backorder_awaiting_deposit | backorder_funded | backorder_replenished_protected | backorder_unfunded_lapsed | fulfilled | canceled`) evolve independently. `submitSalesOrder` allocates a once-only yearly `SO` reference from `CHAPTER_HEAD`-approved `reference_series` and enforces Stage 1 `FINANCE`-approved `price` + `so_sales_policy` (`409 setup_blocked` when missing/unapproved/expired). `reviewSalesOrder` enforces `GOV-07` preparer independence (`403 independence_required` on self-review) and requires a non-blank `reason` on `return` (`AC-14`), preserving `so_reference` and audit history across `reviseSalesOrder` and `readSalesOrderVersion`.
- **Lot-interval SO reservations & ADR 0004 (`reserveSalesOrderStock` / `reserveSoStock`, `AC-12`):** Explicit post-approval split locks sale-eligible `usable` `stockroom` lots—strictly excluding active `StockHold` intervals, existing RF/SO reservation intervals, ADR 0004 `uninterpreted` lots, and `bounded` lots not permitting `sale`—and persists exact `(lot_id, basis_segment_id, offset_quantity, quantity)` intervals (`SoStockReservation`), recording unmet shortage quantities and starting the fixed 48-elapsed-hour `RSV-01` unpaid clock. `consumeSoReservation` executes synchronously inside Efren's Ticket 05 `postCustomerRelease` transaction with zero public HTTP routes.
- **Buyer acceptance & communication logging (`SO-05`, `RSV-04`):** `recordSalesOrderAcceptance` (`full | partial | backorder | decline`) records acceptance timestamp, channel, and optional `so_buyer_acceptance_evidence` bound via `checkEvidenceBinding`, starts the separate 48-elapsed-hour `RSV-04` funding clock on accepted backorders, and automatically cancels declined portions while releasing unneeded unpaid reservations. `recordSalesOrderCommunication` / `listSalesOrderCommunications` log customer contact attempts with channel, timestamp, officer, and outcome.
- **Formal cancellation & read-only Stage 4 seam (`AC-14`, `AC-20`, `PAY-12`):** `cancelSalesOrder` requires a non-blank `reason`, releases unused unpaid reservations, and preserves fulfilled batches, payment history, and audit history. When verified buyer funds or open RepF/PO supplier commitments remain, `FinancialResolutionObligation` (`status: pending_stage4_resolution`, `kind: partial_deposit_unfunded_lapse | late_payment_no_stock | funded_so_cancellation | excess_credit_balance`, `amount_php`, `or_ids`, `repf_id`, `po_id`, `linked_demand_canceled`, `blocks_so_closure: true`, `read_only_in_stage3: true`) prevents `closed` SO status until Stage 4 resolution while keeping Stage 4 ADJ and refund-execution endpoints out of scope.
- **Printable view & recovery:** `printSalesOrder` renders escaped non-executable HTML with `Cache-Control: no-store`, `PrintCsp`, and `NoSniff` without transitioning state. All unsafe SO and communication mutations are recoverable via `/sales-operations/*` (`sales_operations.read`).

## 8. Requirement Traceability & Downstream Acceptance Obligations

| Requirement | Contract coverage and downstream runtime acceptance obligation |
| --- | --- |
| `SO-01` | Chapter-scoped `Buyer` + `BuyerSnapshot` + `listBuyerCandidates` with `login_account_supported: false`; downstream HTTP/MySQL tests verify buyer CRUD, snapshotting onto SO/SI/OR/DR, and zero buyer-login routes. |
| `SO-02`–`SO-05`, `SO-11`, `SO-12` | Independent `SalesOrderStatus` + `SalesOrderLineDemandState` (`x-stage3-so-transitions`), `submitSalesOrder` once-only `SO` reference + Stage 1 `price`/`so_sales_policy` gates, `GOV-07` `reviewSalesOrder` (`403 independence_required`), `recordSalesOrderAcceptance` (`decline` release), `recordSalesOrderCommunication`, `cancelSalesOrder`, history/versions/related/print, and `/sales-operations/*` recovery. |
| `RSV-01`, `RSV-04`, `AC-12`, `AC-14`, `AC-20` | `reserveSalesOrderStock` + internal `reserveSoStock`/`consumeSoReservation` enforcing `usable` `stockroom` sale-eligible lot intervals (excluding `uninterpreted`/non-saleable `bounded` donation lots) and exact 48-hour `RSV-01`/`RSV-04` clocks; `AC-14` return/revise/cancel history preservation; `AC-20` `linked_demand_canceled: true` + `FinancialResolutionObligation` without forfeiting funds. |
| `PAY-01`, `PAY-12` | `PaymentAccountsPolicyValue` (`cash` + official chapter `gcash`) + `listPaymentAccountCandidates` with `409 setup_blocked` when missing/expired; `FinancialResolutionObligation` (`blocks_so_closure: true`) preventing `closed` SO status while pending Stage 4 resolution. |
| `DOC-01`–`DOC-11` | Yearly `SO`/`DR` (`CHAPTER_HEAD`) and `SI`/`OR` (`FINANCE`) `reference_series`, `X-Action-Key` + `/sales-operations/*` recovery, additive `EvidencePurpose` on `/evidence*` and `/candidates/evidence`, and `checkEvidenceBinding` reuse. |
| `GOV-01`–`GOV-09` | Strict `x-stage3-action-duties` (14-duty Stage 1 vocabulary), CLI-only `recordPolicy` with `CHAPTER_HEAD`/`FINANCE` separation, `GOV-07` preparer independence on `reviewSalesOrder`, optimistic `expected_version`/`expected_material_version`, and `409 setup_blocked` without silent defaults. |
| `SEC-01`–`SEC-03` | `browserSession` + `csrfProof`, `Cache-Control: no-store`, `PrintCsp` + `NoSniff` on `/print`, closed Draft 2020-12 schemas, uniform `404` anti-enumeration, and zero action-key query-string logging. |
