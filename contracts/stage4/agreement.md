# Stage 4 canonical operation agreement

Specification: [#51](https://github.com/Kamunggay/YSP/issues/51), Tickets 01 to 09. Candidate for Efren's consequential-boundary review, Glenn's UI/query consumer review, and Leader's coordination review; automated contract validation does not constitute human sign-off. Source PRD, TRD (including Appendices C and D), `APP-FLOW.md`, `MVP-DELIVERY-SCOPE.md`, `MVP-IMPLEMENTATION-PLAN.md`, ADR 0001, ADR 0002, ADR 0004, ADR 0005, `CONTEXT.md`, and `GLOSSARY.md` retain governing authority.

See the [notification agreement](notifications.md) for committed delivery and the [combined handoff](handoff.md) for the validation commands and reviewer checklist. The contract slices deliver the canonical Stage 4 OpenAPI 3.1.1 specification (`openapi.yaml`), worked examples (`examples.yaml`), standards-aware validator (`validate.py`), pinned dependency list (`validation-requirements.txt`), and this normative operation agreement. Zero Laravel runtime code, database migrations, React UI components, or CI workflow changes are included.

## 1. Shared Stage 1, Stage 2 & Stage 3 conventions inherited verbatim

All Stage 4 routes live under `/api/v1/chapters/{chapter_id}/...` and reuse Stage 1, Stage 2, and Stage 3 transport and authority rules verbatim:

| Concern | Verbatim rule carried into Stage 4 |
| --- | --- |
| Session & CSRF security | Same-origin `ysp_session` cookie + full MFA (`browserSession`) on all protected routes; exact configured `Origin` + URL-decoded `X-XSRF-TOKEN` (`csrfProof`) on all unsafe methods (`419 csrf_mismatch`, `415 unsupported_media_type`). Zero bearer tokens or client-selectable roles. |
| Caching & Print CSP | `Cache-Control: no-store` on every response, including errors, `204`, and `/print` HTML views (`PrintCsp` + `NoSniff`, omitting raw evidence URLs and signature images). |
| Idempotency & optimistic concurrency | Unsafe mutations require `X-Action-Key` UUID scoped to `chapter + immutable actor + operationId` with RFC 8785 canonical validated payload fingerprinting, emit `X-Action-Replayed: true\|false`, replay authorized identical repeats before version/state checks, and return `409 action_key_conflict` on changed payloads. Rejected/rolled-back writes leave keys unconsumed; `expected_version` / `expected_material_version` are checked under commit locks, and material edits invalidate prior acknowledgments. |
| Pagination | `limit` integer `1..100` (default `25`), opaque 5-minute snapshot-bound `cursor` (`page: {next_cursor, snapshot_version}`). Expired or mutated snapshot returns `409 snapshot_stale`; unknown, repeated, or malformed selectors return `400 invalid_selector`. |
| Scalars & closed objects | Lowercase `Uuid`, UTC `UtcInstant` (`YYYY-MM-DDTHH:MM:SS.ffffffZ`, displayed in `Asia/Manila`), nonnegative exact variant-scale `StockQuantity` (`0..6`, zero silent rounding), two-decimal `PhpAmount`, `PercentDecimal`, Stage 1 `BoundedRestriction` (ADR 0004), closed schemas (`additionalProperties: false`), anchor-free YAML. |
| Error & blocker envelopes | Closed `Error`, `ValidationError` (`code: invalid_input`, RFC 6901 pointers, `fields[*].code` in `{required, invalid_format, too_long, unexpected_field, invalid_type}`), `SetupBlocked` (`error.blockers: SetupBlocker[]`), and `Stage4Conflict` (`failed_intent_committed: false`, authorized `current` or `null`, `setup_blockers`). Uniform `404` (`chapter_not_found`, `resource_not_found`, `operation_not_found`) after current chapter admission. |
| Canonical 14-duty vocabulary | Reuses Stage 1's 14 `Duty` values verbatim (`COMMITTEE_REQUESTER`, `RF_APPROVER`, `SALES_OFFICER`, `SALES_REVIEWER`, `FINANCE`, `INVENTORY`, `PURCHASING`, `BUDGET_APPROVER`, `RECEIVING`, `DISPATCH`, `BOOTH_CUSTODIAN`, `BOOTH_CASHIER`, `INDEPENDENT_REVIEWER`, `CHAPTER_HEAD`). |

## 2. Explicit Stage 1–3 compatibility and out-of-scope boundaries

- **Stage 1, Stage 2 & Stage 3 preservation (`x-stage1-stage2-stage3-compatibility`):** All existing Stage 1, Stage 2, and Stage 3 operations remain intact unless extended strictly additively:
  - Ticket 01 extends Stage 1 `/evidence*` and Stage 2/3 `GET /candidates/evidence` additively with 12 Stage 4 `EvidencePurpose` values (`listEvidenceCandidates`), extends Stage 3 `/finance-operations/*` additively with Stage 4 `FinancialResolution` operations, and extends Stage 2 `/procurement-operations/*` additively with Stage 4 `SupplierFollowup` operations.
  - Ticket 02 extends Stage 1 `/internal-rfs*` (`purpose: booth_checkout`, `booth_id`) additively. Ticket 07 extends Stage 2/3 `GET /alerts`, Stage 3 `GET /reports/finance[/print]`, and Stage 2 `GET /reports/control[/print]` additively.
- **Forbidden scope (`x-stage4-deferred-reporting` and non-Stage-4 exclusions):** Stage 5 full regression, multi-laptop presentation rehearsal, acceptance dossier assembly, and host/tunnel/restart procedures are excluded. Binary PDF generation and CSV export streaming (`RPT-07`) remain deferred (`binary_pdf_export_permitted: false`, `csv_export_permitted: false`). Public HTTP policy-mutation routes, public readiness-token routes, source-free public inventory/finance/ADJ posting routes, and public HTTP test-clock bypasses are strictly forbidden.

## 3. Team ownership boundaries and non-negotiable Stage 4 rules

| Workstream / Slice | Backend owner | UI / caller consumer | Reviewers |
| --- | --- | --- | --- |
| CLI `recordPolicy` extensions (`BOOTH`, `ADJ`, `RFND`, `booth_policy`, `adj_operational_policy`, `adj_financial_policy`) | Leader | Efren, Glenn consume resulting `SetupBlocker`s only | Efren, Glenn |
| Additive `EvidencePurpose` (`listEvidenceCandidates`) & verbatim `checkEvidenceBinding` | Leader | Glenn dual-mode/paper uploader UI; Efren booth, ADJ, financial, and supplier consumers | Efren, Glenn |
| `/booth-operations/*` recovery & Booths, Checkouts, Live/Manual Sales, Float, Counts, Returns, Remittances, Closure | Efren | Glenn UI & scoped `GET /booths/{booth_id}/eligible-stock` | Glenn, Leader |
| `/adj-operations/*` recovery & Unified ADJ Register, Inspection/Recount, Approvals, Replacements, Quarantine | Efren | Glenn Stage 4 ADJ UI | Glenn, Leader |
| Extended `/finance-operations/*` recovery & Financial Resolutions / Refunds / Unequal-Exchange Extra Payments | Efren | Glenn Financial Resolution UI | Glenn, Leader |
| Extended `/procurement-operations/*` recovery & `/supplier-followups*` (`checkAndLinkSupplierCommitment`) | Leader | Glenn Supplier Follow-Up UI | Efren, Glenn |
| Extended `GET /alerts`, extended `GET /reports/control[/print]`, Reverb outbox & canonical contract coordination | Leader | Glenn Alerts/Control/Notifications UI | Efren, Glenn |
| `GET /reports/booths[/print]`, extended `GET /reports/finance[/print]`, candidate pickers (`booths`, `claim-sources`, `financial-obligations`) | Efren | Glenn Reports & Picker UI | Glenn, Leader |
| Additive Stage 1 `/internal-rfs*` (`booth_checkout`), `GET /booths/{booth_id}/eligible-stock`, Stage 4 primary UI | Glenn | Officer browser sessions | Efren, Leader |

**Non-negotiable Stage 4 business controls enforced across all tickets:**
- **Branch-specific ADJ vs. `GOV-06` dual approval:** Ordinary customer returns/exchanges do **not** require universal dual Chapter Head/Finance approval; count variances and booth damage **do** require `GOV-06` dual independent `CHAPTER_HEAD` + `FINANCE` approval (with distinct second-approver fallback on role overlap) blocking preparer and affected custodian in every slot (`403 independence_required`).
- **Track 1 vs. Track 2 claim evidence:** Track 1 claims (`OR + signed Customer DR`) and Track 2 booth claims (`booth OR`) remain strictly distinct; nondefective returns are never auto-treated as resalable (`resalable + unsalable_nondefective + defective == claimed`).
- **Single custody/stockroom accounting & float isolation:** Booth checkout transfers `STOCKROOM -> BOOTH` once; live and manual booth sales debit `BOOTH` custody once with zero second stockroom deduction; cash float movements are never revenue and are reconciled independently from sales cash and GCash.
- **Separate refund approval and execution:** `FINANCE` approval (`approved_pending_execution`) is strictly separated from actual execution (`executed`, once-only `RFND` reference, `refund_execution_proof`, `adjustPaymentCoverageForRefund`), and Stage 3 funded-cancellation obligations clear only when both money and Leader `SupplierFollowup` resolve.

## 4. Controlled CLI-only `recordPolicy` extensions and reused policies

Zero public HTTP routes exist for `recordPolicy`. Missing, unapproved, future-effective, or expired policies block affected operations with `409 setup_blocked` (`SetupBlocker[]`) and zero silent defaults.

| Policy setting (`setting_key`) | Scope & `ownership` | Required `approval_owner` | Schema & Ticket 01 contract |
| --- | --- | --- | --- |
| `reference_series` (`BOOTH`) | Chapter, `operational` | `CHAPTER_HEAD` | `BoothReferenceSeriesPolicyValue` (`document_kind: BOOTH`, `Asia/Manila` yearly series, `6..12` width). |
| `reference_series` (`ADJ`) | Chapter, `operational` | `CHAPTER_HEAD` | `AdjReferenceSeriesPolicyValue` (`document_kind: ADJ`, `Asia/Manila` yearly series, `6..12` width). |
| `reference_series` (`RFND`) | Chapter, `financial` | `FINANCE` | `RfndReferenceSeriesPolicyValue` (`document_kind: RFND`, `Asia/Manila` yearly series, `6..12` width). |
| `booth_policy` | Chapter, `financial` | `FINANCE` | `BoothPolicyValue`: `max_float_php`, `default_remittance_window_hours` (`1..168`), `allow_event_price_override`, `require_finance_approval_for_price_override: true`, `allow_manual_or_booklets`, `max_manual_or_booklet_size` (`1..5000`), `require_independent_closeout_review: true`. |
| `adj_operational_policy` | Chapter, `operational` | `CHAPTER_HEAD` | `AdjOperationalPolicyValue`: `return_window_days` (`1..365`), `ordinary_claim_approving_duties`, `variance_fallback_approving_duties` (must include at least one duty outside `{CHAPTER_HEAD, FINANCE}`), `require_inspection_before_claim_approval: true`, `require_recount_before_variance_approval: true`. |
| `adj_financial_policy` | Chapter, `financial` | `FINANCE` | `AdjFinancialPolicyValue`: `allow_booth_cash_refunds`, `max_booth_cash_refund_php`, `require_separate_refund_execution: true`, `require_refund_execution_proof: true`, `allowed_refund_disbursement_sources` (`chapter_treasury` / `booth_cash`; when `allow_booth_cash_refunds: false`, max must be `"0.00"` and `booth_cash` excluded). |
| `IS_AR`, `price`, `quantity_scale`, `valuation_rounding` | Reused Stage 1 | Stage 1 owner (`CHAPTER_HEAD` / `FINANCE`) | Reused verbatim (`IssueReferenceSeriesPolicyValue`, `CataloguePricePolicyValue`, `CatalogueQuantityPolicyValue`, `OpeningValuationPolicyValue`) for booth checkout/return `IS_AR`, approved event unit prices, exact variant scales, and PHP rounding. |
| `OR`, `payment_accounts` | Reused Stage 3 | `FINANCE` | Reused verbatim (`OrReferenceSeriesPolicyValue`, `PaymentAccountsPolicyValue`) for booth live sales, unequal-exchange extra payments, and approved cash/official-GCash channels. |

## 5. Additive `EvidencePurpose` and verbatim `checkEvidenceBinding`

Stage 4 extends `EvidencePurpose` additively on Stage 1 `/evidence*` and Stage 2/3 `GET /candidates/evidence` with 12 purposes (bringing the closed enum to 26 values total), while preserving all 14 Stage 1–3 purposes and Leader's internal `checkEvidenceBinding` participant with zero public readiness-token HTTP routes:

- **3 dual-mode handover acknowledgment purposes** (supporting `HandoverAcknowledgmentMode`: on-device `canvas_signature` PNG with non-empty `CanvasStrokeMetadata` OR `signed_paper_scan`):
  - `booth_checkout_acknowledgment` (`Efren`, `BOOTH_CUSTODIAN` receipt at booth checkout)
  - `booth_return_acknowledgment` (`Efren`, `INVENTORY` receipt at usable booth return)
  - `adj_replacement_acknowledgment` (`Efren`, recipient replacement handover receipt)
- **9 standard `PaperEvidence` purposes:**
  - `booth_manual_or`, `booth_count_sheet`, `booth_remittance_proof`, `adj_claim_evidence`, `adj_inspection_evidence`, `adj_variance_count_sheet`, `adj_quarantine_disposition`, `refund_execution_proof`, `supplier_followup_evidence`.

Every `GET /candidates/evidence` page and every consuming submission rechecks active chapter membership, current duty and subject-read authority, parent record ownership/eligibility, purpose match, exact evidence version/bytes (`version_id`, attachment `sha256`), and binding freshness; revoked, superseded, cross-chapter, foreign-parent, or unready evidence is excluded on read and rejected on submission.

## 6. Action-receipt recovery scaffolds

Safe `GET` recovery routes (`by-key` declared before `{operation_id}`) expose only committed immutable receipts (`BoothOperationResult`, `AdjOperationResult`, `FinanceOperationResult`, `ProcurementOperationResult`) strictly to the **original immutable actor** who still holds current chapter membership, the recovery read duty (`booth_operations.read`, `adj_operations.read`, `finance_operations.read`, or `repf.read`), and the originating mutation's current required duty:
- `/booth-operations/by-key` & `/booth-operations/{operation_id}` (`Efren`, `booth_operations.read`)
- `/adj-operations/by-key` & `/adj-operations/{operation_id}` (`Efren`, `adj_operations.read`)
- `/finance-operations/by-key` & `/finance-operations/{operation_id}` (`Efren`, `finance_operations.read` — extended with Stage 4 `FinancialResolution` ops)
- `/procurement-operations/by-key` & `/procurement-operations/{operation_id}` (`Leader`, `repf.read` — extended with Stage 4 `SupplierFollowup` ops)

Unknown, in-flight, foreign-chapter, or other-actor requests return uniform `404 operation_not_found`. Query strings containing `action_key` must never be logged.

## 7. Requirement traceability and downstream acceptance obligations

| Requirement | Baseline contract coverage and downstream acceptance obligation |
| --- | --- |
| `DOC-01`–`DOC-11`, `SEC-01`–`SEC-03` | `browserSession` + `csrfProof`, `Cache-Control: no-store`, `X-Action-Key` + strict `/booth-operations/*`, `/adj-operations/*`, `/finance-operations/*`, `/procurement-operations/*` recovery (zero `action_key` logging), additive `EvidencePurpose` + `checkEvidenceBinding`, closed Draft 2020-12 schemas, and uniform `404` anti-enumeration. |
| `GOV-05`–`GOV-07` | Canonical action-to-duty mapping `x-stage4-action-duties`, CLI-only `recordPolicy` (`BOOTH`/`ADJ`/`RFND`/`booth_policy`/`adj_operational_policy`/`adj_financial_policy`), `409 setup_blocked`, and `Stage4Conflict` (`failed_intent_committed: false`). |
| `BTH-01`–`BTH-14`, `ADJ-01`–`ADJ-10`, `PAY-09`–`PAY-12`, `RPT-01`/`03`/`05`/`06` | Governed by Ticket 01 baseline policies, evidence/acknowledgment primitives, and recovery endpoints; downstream HTTP/MySQL acceptance tests (`AC-05`, `AC-06`, `AC-13`, `AC-17`, `AC-18`, `AC-20`, `ADD-AC-07`, `ADD-AC-08`, `ADD-AC-10`) must provision setup solely via CLI `recordPolicy` and multi-laptop HTTPS/WSS UI verification must exercise zero raw UUID/version/hash copying. |

## 8. Booth setup, signed checkout and float

**BTH-01.** Efren owns the booth setup, checkout, float, picker and receipt routes. Glenn owns the additive Stage 1 RF projection and officer UI. Leader owns canonical contract coordination, controlled setup and the reused `checkEvidenceBinding` participant. The event, BOOTH location, assigned custodian and cashier, prices, float authorization and remittance schedule form the booth material version. Submission allocates the BOOTH reference once. An independently acting Chapter Head and a distinct Finance officer approve the current version in either order. Both slots exclude the preparer and use `403 independence_required`. Revision invalidates prior approvals and retains the original reference. Checkout and trading require both current approvals. Missing or ineffective price, reference series or booth policy uses `409 setup_blocked`.

**INV-02, INV-07, INV-08, RF-08 and Connector E.** Glenn's Stage 1 RF paths, methods, status codes, replay and existing general RF shapes are preserved. The Stage 4 projection adds `purpose: booth_checkout` and conditional `booth_id`. The approved booth must share the RF chapter and event. The Stage 1 approval and INV-09 allocation queue retain exact lot-interval reservations. Connector E routes booth RFs through signed booth checkout and blocks their use by ordinary Stage 1 Actual Issue. Shortfalls use chapter-funded `rf_shortage` RepFs under Module D. Buyer deposits cannot fund booth procurement.

**BTH-02 and AC-05.** Prepare allocates IS_AR once against eligible RF reservation intervals and hashes immutable actual lines, source ranges, reservation material versions and prices. The assigned custodian counts and signs through a canvas signature or signed paper scan. Matching pins the checkout target, material version, recipient and evidence bytes. Post rechecks current eligibility under lock and calls internal `prepareBoothCheckoutInventory` in the same transaction as RF issue progress, booth updates and receipt. The checkout debits usable stockroom once and credits usable custody for that chapter/event/booth. It enters opening quantities and price snapshots without revenue. The worked case moves 100 units and leaves the other event's 20 units intact. The sale is illustrated separately below; return and close follow in Ticket 04.

Finance verifies positive float issues and returns against outstanding custody, current authorization and policy ceiling. Each movement is counted once and separately from revenue. The worked case issues PHP 2,000.00 and returns the same amount. The searchable event-scoped picker returns IDs and versions with display labels and eligibility using five-minute snapshot-bound cursors. Both safe recovery routes return typed immutable results for the original actor's Booth, Checkout and Float mutations.

## 9. Track 2 booth sales and manual outage receipts

| Owner | Operations |
| --- | --- |
| Glenn | `listBoothEligibleStock` and the booth cart, payment review, outage-entry and recovery screens |
| Efren | `listBoothSales`, `recordBoothLiveSale`, `readBoothSale`, `printBoothSale`, `listBoothManualOrBooks`, `allocateBoothManualOrBook`, `voidBoothManualOrReceipt`, `reconcileBoothManualOrBook`, `recordBoothManualSale` and internal `postBoothSaleInventory` |

**BTH-03 to BTH-05, PAY-01 to PAY-04, PAY-07 and TR-12.** Sell actual eligible stock for the approved event price and hand over the posted items after confirmed payment. Verify actual cash or actual credit to the official chapter GCash account under `payment_accounts`. Retain payer, amount, channel, actual collection time, verifier, account reference and applicable proof. A buyer screenshot alone cannot establish credit. Return `409 booth_payment_unverified` for an unverified or mismatched payment. Enforce global uniqueness across chapter and payment workflows on the normalized `(payment_account_id, channel_transaction_reference)`; a collision returns `409 duplicate_payment_reference` with `current: null`. The successful live sale allocates one yearly OR using `reference_series`. Track 2 creates zero SO, SI and Customer DR records. `postBoothSaleInventory` locks the booth and eligible lots, checks the current stock, and debits BOOTH custody without a per-sale reservation or a second stockroom deduction. Verification, custody, collection, receipt, history and outbox commit together. Set `independent_reconciliation_required: true` for GOV-07. The AC-05 worked sale reduces booth custody from 100 to 70 and leaves stockroom unchanged. Section 10 carries the same quantity example through return and closure.

**ADD-05 and ADD-AC-07.** Show a server-scoped searchable picker of eligible `BOOTH` `USABLE` custody for the event, excluding held, damaged, quarantined and donor/use-restricted units. Use approved prices and exact variant scale for labeled increment/decrement controls and direct numeric entry. Pieces and kits use scale zero. Review payment and positive quantities before submitting. Confirm reset for a nonempty cart. Reset clears only unposted selections. For pending or uncertain submission, disable repeat posting and preserve the attempt for lookup only through `GET /booth-operations/by-key` with the original actor, key and operation name. An authorized receipt confirms the original sale and OR. A concurrent oversale returns `409 insufficient_booth_stock` with no committed effects. Refresh eligible stock for an amended cart. Route out-of-stock/custom requests to Stage 3 `POST /sales-orders`; booth backorders and credit sales are prohibited.

**BTH-11 to BTH-12 and AC-18.** Finance allocates non-overlapping paper ranges for a series prefix within the chapter and under the effective booklet policy. After service returns, the separate manual-entry screen uses the original paper OR and actual `original_sold_at` and records a server `entered_at`. Require ready `booth_manual_or` evidence bound to the booklet and exact slip number, plus the same payment verification and stock controls as live sales. For every slip binding, the server hashes compact, sorted-key UTF-8 JSON from immutable chapter, booth, book, prefix and slip identity at the booklet material version. The officer verifies the slip number and the exact evidence version is bound once to that snapshot. `checkEvidenceBinding` compares the target, version, digest and attachment bytes inside the book transaction and returns an immutable paper confirmation UUID. Issue zero electronic ORs for manual entry. Reject reused manual slips with `409 duplicate_manual_or_reference` and out-of-range slips with `409 manual_or_out_of_range`. Spoiled slips require the original number, a reason and bound evidence. Independent Finance or Independent Reviewer verifies the returned unused tail (`first_unused_number` or `all_used`), including absence of any used or voided slips in it. Missing numbers below the tail block booth closure until documented and independently resolved with Finance approval and evidence. The worked case records 101, voids 102, shows 103 missing with 104 and 105 returned unused, then resolves 103 with Finance approval.

Both safe recovery routes expose typed immutable `BoothOperationReceipt` results for live and manual sales and for booklet allocation, void and reconciliation. Receipts retain the committed HTTP status, resource ID and version from the original attempt. Reauthorize the actor before lookup or replay.

## 10. Independent booth count, usable returns and closure

Efren owns the close-out routes and `prepareBoothReturnInventory`. Glenn consumes the status, signed print and itemized blocker contracts in the officer UI and owns eligible-stock and ROP compatibility. Leader coordinates the contract and owns the shared `checkEvidenceBinding` participant and event infrastructure.

**BTH-07, BTH-09, BTH-10, GOV-05 and Connector G.** `listBoothCounts` shows immutable count sheets, the server-derived expected quantity and links to the ADJ drafts. `recordBoothClosingCount` derives expected custody per variant from checkout less committed sales and approved outbound movements, plus approved inbound corrections. The sheet records actual usable and damaged units and the absolute unexplained difference. The expected versus observed quantities retain the direction of that difference. Require one count line per affected variant and exact variant precision. Exclude every current or former booth custodian and cashier by immutable user ID. In the count transaction, hold damaged units from sale or issue, create linked `booth_damage` and `booth_count_variance` drafts as applicable, and retain booth custody and stockroom balances until authorized posting. The unified ADJ lifecycle governs downstream GOV-06 approval.

**BTH-08 and BTH-13.** `listBoothReturns` shows prepared, matched, posted and canceled records. `prepareBoothReturn` allocates one IS_AR reference for the exact verified usable booth lot ranges and intended stockroom receiver. Enforce positive quantities, exact variant scale, and disjoint ranges; reserve the remaining counted usable entitlement across concurrent preparations and release it on `cancelBoothReturn`. Cancellation needs a reason and is available before posting. `matchBoothReturnAcknowledgment` binds the recipient and signed paper scan or canvas PNG with nonempty stroke metadata to the immutable return snapshot. `printBoothReturn` serves protected IS_AR HTML. `postBoothReturn` rechecks the current count, exact unheld ranges and evidence inside its transaction. The internal `prepareBoothReturnInventory` locks booth, return, evidence, booth lots and stockroom lots in that order, moves verified stock from BOOTH to STOCKROOM USABLE once, refreshes ROP and commits movement, receipt and outbox atomically. The movement creates zero PO, DA or IPC receipts. Open damage, count variance and remittance discrepancies permit these verified returns.

**Paper evidence.** Upload `booth_count_sheet` and `booth_remittance_proof` against the visible booth ID using the inherited evidence flow. Before commit, assign the new count or remittance ID and hash compact, sorted-key UTF-8 JSON over chapter, booth, that record ID and the submitted business fields except the optimistic version and evidence bytes. Use the booth ID as the evidence target. In the same transaction, pass the exact snapshot and pinned bytes to `checkEvidenceBinding` with null acknowledgment, require ready, and persist the immutable paper confirmation. Reject reuse of the same evidence version for another count or remittance. Return acknowledgment targets the prepared return ID and hashes `BoothReturnEvidenceMaterial`; the matching timestamp and acknowledgment remain outside the hashed material. Recheck the bound bytes immediately before posting.

**BTH-06, GOV-07 and ADD-AC-10.** `recordBoothRemittance` pins proof to one uniquely verified sales cash deposit or one official-account GCash verification. A Finance officer or an Independent Reviewer verifies the remittance independently of everyone who served as booth custodian or cashier. A GCash verification confirms an existing account receipt and adds zero physical cash or additional buyer payments. Float returns go through `recordBoothFloatMovement` and are excluded from sales remittances. `listBoothRemittances` reports a live reconciliation on the list snapshot. Cash due equals float issued plus verified cash sales, less executed booth-cash refunds, prior verified sales remittances and prior verified float returns. Float still due equals float issued less verified float returns. Sales cash still due equals verified cash sales less executed booth-cash refunds and prior verified sales remittances. Actual counted cash comes from an independent count; cash difference equals actual minus due. The official-account GCash difference equals verified minus expected GCash. A cash discrepancy requires investigation and an audited, approved resolution before closure. Calculated balances and differences can use signed two-decimal strings when prior deposits and subsequent authorized refunds produce a negative balance. The ADD-AC-10 example yields cash sales still due PHP 3,000.00 and float still due PHP 0.00, with PHP 3,000.00 account GCash reconciled separately.

**BTH-14 and GOV-05/GOV-07.** `recordBoothCloseoutReview` records an independent Finance, Independent Reviewer or Chapter Head actor and the current reconciliation revision. Anyone who served as custodian or cashier receives `403 independence_required` even if they now hold one of those duties. Relevant stock, booklet, ADJ or money changes invalidate the sign-off. `closeBooth` locks the booth and checks current facts before committing closure. The `409 booth_closure_blocked` response identifies each positive custody balance, unreconciled or missing-number booklet, unresolved linked damage or count variance ADJ, float/cash/GCash exception and absent or stale independent review. Successful closure retains the RF, IS_AR, OR, count, ADJ and remittance links and applies RF-08 to the associated RF. AC-05 returns 70 from a checkout of 100 and sales of 30, leaving booth custody zero and stockroom net -30 before clean closure. AC-06 posts 60 usable units while damage, missing stock, missing manual OR and unremitted sales cash still block closure. Recovery returns the committed typed snapshots for all eight mutations by action key and operation ID.

## 11. Unified Stock Adjustment / Return Slip

Efren owns the chapter ADJ register, claim-source picker, typed action recovery and
the internal `prepareAdjInventory` participant. Glenn owns the officer screens
and consumes the fresh Stockroom, ROP and Connector A views. Leader owns the
existing evidence binding and CLI policy contracts, coordinates the canonical
contract, and owns the supplier follow-up seam. Ticket 06 defines the financial
and supplier follow-up operations.

- **ADJ-01–03, INV-13–14, Connectors F and G.** Use the picker for genuine
  Track 1 OR + signed Customer DR or Track 2 booth OR, including approved outage
  entries. Recheck source/line eligibility, policy return window and cumulative
  non-rejected/non-canceled quantities under write locks against actual handover
  or sale. Bind claim intake evidence to the original OR or booth sale before the draft exists.
  Submission allocates one yearly ADJ reference. Claims require explicit
  Inventory line splits and bound inspection evidence. Variances and booth damage
  require an independent second count with signed evidence. Later-found stock
  uses the locked opening IPC and a linked count, without editing the balance.
  Use the existing count-linked drafts from Connector G and one ADJ per count
  and exception kind.
- **ADJ-04, ADJ-07, GOV-05–06, ADD-06.** Ordinary claims need an independent
  policy-duty approval. Refunds and unequal exchanges add a separate Finance
  approval. For variances and booth damage, Chapter Head and Finance are required
  slots. If the same eligible person fills both, a distinct authorized alternate
  or policy-duty co-approver must fill the fallback slot. The preparer and affected
  custodians are excluded from every GOV-06 slot. The ADJ exposes recorded approvals
  with actor, duty, material version, reason and time, required and remaining slots,
  applicable duties, approved alternate authority, actor eligibility, and blocking reasons. Return, rejection, and cancellation
  retain reasons and history. Revision retains the reference and invalidates
  inspection, recount and approval decisions for the previous material version.
- **ADJ-05–10, Connector A.** Post once for each approved source action. Resalable
  quantities retain original provenance as Stockroom usable stock. Unsalable
  nondefective and defective quantities enter quarantine. Variances append approved
  signed corrections against the affected location and custody. In the same
  transaction, update stock, ROP and availability and commit the action receipt and
  outbox. Prepare and match replacement handover evidence before stock deduction.
  Bind the buyer or authorized recipient and exact range selections to the approved
  replacement entitlement. Eligibility excludes held stock, uninterpreted basis and bounded basis ineligible
  for sale under ADR 0004. Verified additional payment is required when the buyer
  owes an unequal-exchange balance. Signed independent disposition moves only the
  authorized quarantine quantity. Pending replacement, quarantine, financial or
  supplier work keeps the ADJ in `posted_pending_followup`.
- **AC-13, AC-17, ADD-AC-08.** Worked examples exercise a booth OR even exchange,
  a Track 1 OR + signed Customer DR defect journey with quarantine and supplier
  follow-up, the later-found stock correction, and the Chapter Head/Finance
  overlap and fallback. Recovery returns the exact committed snapshot. Negative
  probes cover independence in every variance slot, incomplete overlap, nondefective
  inspection bypass, Track 1 without signed DR, cumulative overclaim, and a
  source-free posting route.

### Financial resolutions and supplier follow-ups

- **PAY-09, PAY-10 and ADJ-06 to ADJ-07.** Efren owns the financial resolution register, open obligation picker, approval, execution, unequal-exchange collection and financial recovery. A resolution links to an approved ADJ or an open Stage 3 obligation. An independent Finance officer approves or rejects the pending version. Approval records `approved_pending_execution`. Committed disbursement, eligible credit reapplication or verified collection records `executed`. Rejection retains the reason and source balance. Silent forfeiture is forbidden.
- **PAY-10 and ADD-AC-10.** Refund execution binds signed `refund_execution_proof` to the exact resolution, amount, ledger source, cash or GCash channel, booth and disbursement time via `checkEvidenceBinding`. Use the approved `adj_financial_policy`. Booth cash requires the linked booth to be open, policy permission, an amount within the approved ceiling and available booth cash. Allocate one `RFND`, debit the relevant cash ledger and append the coverage correction through the private `adjustPaymentCoverageForRefund` participant in one transaction. Preserve all original OR history. Excess over unconsumed coverage returns `409 refund_exceeds_unconsumed_credit`. An approved refund affects reconciliation only after execution. The worked PHP 500 booth cash refund leaves PHP 3,000.00 sales cash due and PHP 0.00 float due.
- **ADJ-07.** Collect the exact unequal-exchange balance in actual cash or verified credit in an approved official GCash account. The account and channel reference pair is unique across chapters. The same commit creates the verified payment, allocates one OR and makes the linked ADJ eligible for replacement preparation and posting, subject to the existing stock and evidence gates.
- **ADJ-08 to ADJ-10, PAY-11 and AC-20.** Leader owns supplier follow-ups, procurement recovery and the private `checkAndLinkSupplierCommitment` participant. Link a defective claim to its quarantine lot or a funded cancellation to its obligation and open RepF or PO. At resolution, verify live Stage 2 RepF, PO and RM records for the disposition and bind signed `supplier_followup_evidence` to the immutable material. Open procurement commitments remain visible after money executes.
- **PAY-12 and AC-20.** Under the source lock, both the money and supplier operations recompute closure. The Stage 3 obligation retains its provenance and blocks the SO until settlement is executed and all required supplier follow-ups are resolved. Any untracked open commitment also blocks closure. An ADJ retains its pending follow-up status while applicable money or supplier work remains, alongside its replacement and quarantine gates. The funded cancellation example retains its blocker in either one-sided completion order and clears it after both legs complete.
- Glenn owns the officer UI for the pickers, approval versus execution display, refund and collection actions, and supplier follow-up. Render closure blockers from current server state. For uncertain mutation responses, recover through the appropriate finance or procurement action receipt. Both selectors return the originating actor's immutable typed mutation snapshot, including its original status, after checking current chapter and duty.

## Derived officer alerts and Stage 4 reporting (Ticket 07)

- **Leader, RPT-01.** Extend GET /alerts with the nine committed-state rules in
  x-stage4-officer-alerts. Recheck the current full session, chapter and subject
  read scope, active matching duty, and any pending slot independence. Return at
  most one row per stable alert key using the first matching duty in the rule
  order after selectors. The caller_matched_duties list reflects active alert
  duties. A resolution clears the row on the next live read. No acknowledgment
  or dismissal record, write API, or alert-only event is produced.
- **Efren, RPT-05.** Own the Finance and Booths JSON and print pairs.
  Preserve the Track 1 report cohort, verified OR collection clocks and account
  and channel totals. Extend with committed refunds, exchange settlements,
  Stage 3 obligations, and chapter-wide Track 2 totals. Keep pending approval
  and execution states distinct, and only clear an obligation under Ticket 06
  settlement rules. Booths reconcile posted checkouts and signed usable
  returns, live and manual sales, voided and missing manual OR numbers,
  unresolved damage and count variances, cash float issue and return, verified
  cash and GCash remittances, and current closure blockers. Count verified sale
  gross by original_sold_at in Asia/Manila and label entered_at separately as
  server entry/posting time. Float, custody movements and remittances contribute
  zero sales revenue. Refunds are reported separately from gross.
- **Leader, RPT-06.** Extend Control while retaining inherited donation,
  restriction, procurement and receiving data and existing selectors. Include
  the ADJ claim and variance register, booth and stockroom IPC count history, quarantine dispositions
  and supplier follow-ups. Show the GOV-06 approval slot, independent actor,
  approval time and material version for each historical decision, including
  authorized fallback. Inventory and Procurement keep their existing contracts.
- **Glenn, reports and alerts UI.** Consume the existing safe GET transports and
  render only server-authorized alerts. Use the same business filters for JSON
  and print, preserving Control cursor/navigation behavior. All report pairs use
  inclusive required dates covering at most 366 Asia/Manila calendar days.
  Invalid selectors return 400 invalid_selector; inaccessible and unknown
  chapter-owned selector IDs return uniform 404 resource_not_found. Label stock
  units, PHP amounts, date basis and server generated_at. All responses send
  Cache-Control no-store. Printable HTML is escaped, carries PrintCsp and
  NoSniff, and omits raw evidence URLs and signature images. RPT-07 binary PDF
  and CSV exports remain deferred.

## Combined requirement trace

| Requirements | Contracts | Coverage |
| --- | --- | --- |
| BTH-01 | createBooth, approveBoothOperational, approveBoothFinancial, createInternalRf | Approved event terms and independent approvals before chapter-funded booth RF checkout. |
| BTH-02, S2-10, S2-11, S2-12, S2-18, Connector E, A-05, A-11 | postBoothCheckout, prepareBoothCheckoutInventory | Signed actual issue immediately shifts exact reserved ranges into booth custody. Normal RF issue remains inherited. |
| BTH-03, BTH-04, BTH-05, ADD-05, ADD-AC-07, A-04, S2-13 | listBoothEligibleStock, recordBoothLiveSale, postBoothSaleInventory | Verify eligible approved-price sales and issue an OR, debit booth custody once and route uncovered demand to inherited Track 1 SO. |
| BTH-06, PAY-09, ADD-AC-10 | recordBoothFloatMovement, recordBoothRemittance, readFinanceReport | Reconcile float, sales, refunds, remittance and official GCash once and separately. |
| BTH-07, S2-14, S2-15 | recordBoothClosingCount | Independently verify expected, usable, damaged and unexplained quantities against signed evidence. |
| BTH-08, S2-16, AC-05 | postBoothReturn, prepareBoothReturnInventory | Signed usable returns restore stockroom custody once. Checkout 100, sell 30, return 70 leaves booth zero and stockroom down 30. |
| BTH-09, BTH-10, AC-06, S2-17, S4-02, Connector G, A-19 | recordBoothClosingCount, postBoothReturn, closeBooth | Hold damage unavailable and link variance and damage ADJs while verified usable returns can post. |
| BTH-11, BTH-12, AC-18 | allocateBoothManualOrBook, recordBoothManualSale, voidBoothManualOrReceipt, reconcileBoothManualOrBook | Retain original receipt and sale time plus entry time. Reconcile spoiled, unused and missing numbers and reject duplicate receipts or payments. |
| BTH-13, S2-19, S2-20, S2-21, S2-22, Connector C | prepareBoothReturnInventory, prepareAdjInventory, readControlReport | Refresh balances and ROP after actual movement. Inherited procurement receives only uncovered net need under chapter budget rules. |
| BTH-14, S2-23, GOV-07, A-21 | recordBoothCloseoutReview, closeBooth, listBoothRelatedRecords | Independent review and reconciled custody, damage and collections gate closure with linked history. |
| ADJ-01, S2-08, S2-09, S4-01, Connector F, A-09 | listClaimSourceCandidates, createAdj | Track 1 requires OR and signed Customer DR. Track 2 uses booth OR. Preserve count and claim sources. |
| ADJ-02 | listClaimSourceCandidates, submitAdj, adj_operational_policy | Apply approved return windows and cumulative limits against genuine source lines. |
| ADJ-03, INV-14, S4-03, S4-04, A-16, A-17 | recordAdjInspection, recordAdjRecount | Inspect before approval, recount independently, and distinguish resalable, unsalable nondefective and defective quantities. |
| ADJ-04, ADD-06, GOV-05, GOV-06, AC-17, ADD-AC-08, S4-05, S4-06, S4-11, S4-12, S4-14, A-20 | approveAdj, returnAdjForRevision, rejectAdj, reviseAdj | Configured ordinary authority and dual independent variance authority with eligible overlap fallback. Block preparer and custodian in every variance slot. Expose required people and duties, fallback and blocking reasons. Preserve declined claims and unresolved variance investigations without changing the ledger. |
| ADJ-05, ADJ-06, AC-13, S4-07, S4-08, S4-09, S4-10 | postAdj, prepareAdjInventory, postAdjReplacementHandover | Restore inspected usable returns or quarantine defective goods. Deduct only eligible replacements at signed handover. |
| ADJ-07, PAY-10, A-14 | approveFinancialResolution, executeFinancialResolution, adjustPaymentCoverageForRefund, collectUnequalExchangePayment | Separate refund authorization from actual execution, preserve OR history and verify extra payment before release. |
| ADJ-08, INV-13, S4-13, A-15, A-18 | createAdj, recordAdjRecount, postAdj, prepareAdjInventory | Post approved source-linked variances once at the affected location, including later findings against a locked opening baseline. |
| ADJ-09 | recordAdjQuarantineDisposition, supplier_followup_evidence | Require signed disposition for quarantine clearance, supplier return or disposal. |
| ADJ-10, S4-15, S4-16, Connector A | prepareAdjInventory, readControlReport, resolveSupplierFollowup | Refresh ROP, reports and eligible allocation after one movement. Preserve pending stock, money and supplier work. |
| PAY-11, PAY-12, AC-20 | listFinancialObligationCandidates, executeFinancialResolution, checkAndLinkSupplierCommitment, resolveSupplierFollowup | Settle funded cancellation by refund or credit reapplication and clear the obligation only after authoritative supplier disposition. |
| DOC-01, DOC-02 | recordPolicy, listBoothRelatedRecords, listAdjRelatedRecords, listFinancialResolutionRelatedRecords | Controlled references and related-record drill-down retain originals and source links. |
| DOC-03, DOC-04, DOC-05 | createBooth, submitBooth, reviseBooth, readAdjVersion | Validate fields and pointer errors, retain draft/history and obtain fresh approval for material revisions. |
| DOC-06, DOC-07, DOC-08, TR-15 | printBoothCheckout, printBoothSale, recordBoothManualSale, matchBoothCheckoutAcknowledgment, checkEvidenceBinding | Use protected print, preserve original external receipts and bind canvas or paper signatures to immutable exact material. |
| DOC-09, DOC-10 | listBoothHistory, listAdjHistory, listFinancialResolutionHistory | Retain actors, reasons, archived versions and evidence under current authority. |
| DOC-11, TR-10, TR-11, TR-12 | findBoothOperationByKey, findAdjOperationByKey, findFinanceOperationByKey, postBoothSaleInventory | Recheck eligibility and authority under source locks, commit atomically and replay only the authorized receipt. |
| SEC-01, SEC-02, SEC-03, TR-17 | listEvidenceCandidates, readAdj, readControlReport, stage4.adj.changed.v1 | Inherit Stage 1 individual session, MFA and revocation controls and apply current chapter and duty to reads, writes, attachments and refresh. |
| RPT-01, RPT-05, RPT-06 | listOfficerAlerts, readFinanceReport, printFinanceReport, readBoothsReport, printBoothsReport, readControlReport, printControlReport | Use current authorized alerts and source-linked, filtered query and print snapshots. |
| RPT-03 | x-stage1-stage2-stage3-compatibility, prepareAdjInventory, prepareBoothReturnInventory | Carry Inventory reports forward unchanged and refresh category-correct custody and availability after committed movement. |
