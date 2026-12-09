# YSP rehearsal

Use an isolated Compose project and disposable data. From the repository root, create an ignored `.env` with a generated Laravel `APP_KEY`, unique `DB_PASSWORD`, `MYSQL_ROOT_PASSWORD`, `REVERB_APP_SECRET`, and a free loopback port such as `YSP_HTTP_PORT=18093`. Save this override as `.runtime/compose.rehearsal.yaml`. Use a unique Compose project and MySQL volume name for each concurrent rehearsal.

```yaml
volumes:
  mysql_data:
    name: ysp_demo_pr73_mysql
services:
  mysql:
    environment:
      MYSQL_DATABASE: ysp_rehearsal
    healthcheck:
      test: ["CMD-SHELL", "MYSQL_PWD=$$MYSQL_PASSWORD mysql --protocol=TCP -h 127.0.0.1 -u ysp $$MYSQL_DATABASE -Nse 'SELECT 1' >/dev/null"]
  backend:
    environment:
      DB_DATABASE: ysp_rehearsal
  reverb:
    environment:
      DB_DATABASE: ysp_rehearsal
  notification-worker:
    environment:
      DB_DATABASE: ysp_rehearsal
```

```powershell
$rehearsal = @('-p', 'ysp-demo-pr73', '-f', 'compose.yaml', '-f', '.runtime/compose.rehearsal.yaml')
docker compose @rehearsal up -d --build mysql backend
docker compose @rehearsal exec -T backend php artisan migrate --force
docker compose @rehearsal exec -T backend php artisan ysp:seed-rehearsal
docker compose @rehearsal up -d --build
```

The seed command replaces application rows in the dedicated `ysp_rehearsal` database. Open the configured loopback URL and use separate browser profiles for the officers. Add `--incomplete-opening` on a separate disposable fixture to rehearse missing prerequisites. Start the main walkthrough on a clean normal seed.

## Accounts

All logins end in `@ysp.rehearsal.test`. The local fixture values for passwords and authenticator enrollment are in [DemoRehearsalSeeder](../backend/app/Services/Demo/DemoRehearsalSeeder.php). Start the main walkthrough in **REH-CH-A · Chapter A (Primary Rehearsal)**.

| Login prefix | Use in the rehearsal | Authenticator |
| --- | --- | --- |
| leader | Chapter Head, opening count, reservations, operational approvals | Yes |
| glenn | Requester, Purchasing, Receiving, Sales, booth custodian and cashier | Password only |
| efren | Finance, independent review, RF approval, Receiving, Dispatch and sales review | Yes |
| inventory.only | Inventory-only visibility and opening counter eligibility | Password only |
| requester.only | Requester-only visibility and ineligible opening counter | Password only |
| reviewer.only | RF approval without requisition draft authority | Yes |
| finance2 | Separate Finance reviewer for refunds or closeout | Yes |
| chapterb.lead | Chapter B only, for Chapter A denial | Yes |

Prepare small synthetic signed PDF or image files. Label each with its role, record and date. Bring the signed IPC and Opening RM as separate files, plus the RF handover, supplier quote, delivery and return evidence, donation acknowledgment and receiving evidence, two customer cash proofs, customer DR, booth checkout and return acknowledgments, deposit proof, and a signed paper receipt. Use **Upload & Attach** where shown. Share the saved business reference at each handoff. Use Manila local time where the form labels it and UTC where explicitly requested. If the server throttles a session, wait for the indicated delay before retrying.

## 1. Count stock and issue 4 kits

1. **Leader — Opening Inventory.** Start an IPC, confirm the approved cutoff and prerequisite panel, and leave informal movements suspended. Check that approved policies populate. Choose Leader as regular custodian and Efren as independent counter. Glenn should be absent. Add **Stage 1 Demo Kit Standard** at **Cebu Main Stockroom** for each condition. The location supplies Leader as custodian. Enter PHP 25.00, **Synthetic acquisition cost**, and **Unrestricted**.
2. **Leader and Efren — same saved IPC.** Each records **12 usable, 2 damaged, 1 rejected**, selecting the saved lines by item, location and condition and entering their own count time. Leader attaches the signed IPC to the count and submits. Leader and Efren authorize as Chapter Head and Finance respectively on the same material version.
3. **Efren — Opening RM.** Select the authorized IPC, use its linked lines, record 12 accepted, 2 damaged and 1 rejected, and value only the accepted 12 at PHP 300.00. Save, record inspection and technical representative, then match the signed inspection scan to that Opening RM. Post with the saved acknowledgment. Stock should show **12 usable**, with damaged and rejected units unavailable. Repeat a posting retry only through the offered action and verify that the balance moves once.


4. **Glenn — Stock Requests (`/requisitions`).** Open the blank editor or click **New Draft** when viewing an existing RF. Choose **Internal Chapter Use (IS/AR)**, **Cebu Operations Unit**, **Stage 1 Demo Kit Standard**, and **Pieces**. Type quantity `112` and **Justification** `Kits for the chapter activity`. Use tomorrow’s full UTC timestamp in **Date & Time Needed**. Click **Create Draft → Submit**. **Efren** opens that RF and clicks **Approve**.
5. **Leader — Reservations & Holds (`/reservations-holds`).** Pick the approved RF line and the opening lot. Choose **1. Prepare Stock Reservation**, enter `12` for the eligible range, and click **Prepare reservation**. Choose **2. Confirm Prepared Reservation → Commit reservation**.
6. **Efren and Glenn — Issue Handover (`/actual-issues`).** Pick the approved RF, then choose **1. Prepare Issue Handover**. Select **Glenn (Rehearsal)** as **Recipient officer**, then select the reservation and its range and enter `4`. When Glenn signs, enter **Date & Time Handed Over (UTC)** and **Date & Time Acknowledged (UTC)** before clicking **Submit Issue Action**. For an existing draft, enter the times under **Update Prepared Issue**. Select the saved batch, choose **2. Confirm Signed Paper Handover**, upload the signed scan, and check **The signed paper matches the selected handover** before submitting. Choose **3. Complete & Deduct Stock → Submit Issue Action**.
   - **Check together:** **4 issued, 8 usable, 108 RF outstanding**. The other laptops should see the update without a reload.

## 2. Buy the shortage and receive it

Use visible record pickers in Stage 2. If a required reference has no picker, note the field and pause that branch.

1. **Glenn — Restock Requests (`/replenishment`).** Select **Uncovered shortage only**, search `S1KITV2`, then choose **Draft Request** on the shortage row. Choose **Chapter Funds** and **Internal Request Shortage**. Pick the RF from Stage 1 and its kit line. Enter **Requested Quantity** `100`, **Est. Unit Cost (PHP)** `25.00`, **Needed By (Date)** tomorrow, and justification `Cover the 100-kit RF shortage`. Click **Save Purchase Request Draft**. Open **Requests**, find the draft by justification, and click **Submit for Budget Review**.
2. **Leader — same RepF.** Choose **Approve Budget**. If asked for the amount, enter `2500.00`. Click **Record Budget Decision**.
3. **Glenn — Quotes & Orders (`/purchasing`).** Select the **Approved Purchase Request**.
   - Enter **Supplier Name** `Demo Kit Supply`, **Supplier Quote Reference** `DEMO-QUOTE-01`, **Contact Reference** `DEMO-SUPPLIER-01`, lead time `1` day, and tomorrow as the validity date. Enter **Availability Summary** `100 kits ready`, **Quality / Warranty Terms** `Replace any damaged units`, and **Payment & Delivery Terms** `Deliver to Cebu Main Stockroom`. Enter **Quoted Quantity** `100` and **Unit Price (PHP)** `25.00`. Attach the quotation scan and click **Save Quote**.
   - Select that **Winning Quotation**. Enter rationale `100 kits available at PHP 25 each`. Click **Record Supplier Selection**, then **Create Purchase Order**. Enter `Cebu Main Stockroom` as the **Delivery Location**, enter tomorrow for delivery date, and keep quantity `100` at `25.00`. Click **Create Draft Purchase Order**, then open **Purchase Orders** and click **Submit Order**.
4. **Leader — same PO.** Open **Purchase Orders** and click **Approve & Issue**. **Check:** 100 inbound, no new on-hand stock.
5. **Efren — Receive Deliveries (`/receiving`).** Choose the issued **Authorized Purchase Order** and **Cebu Main Stockroom**. Type **Delivery Receipt / Waybill Ref** `DEMO-DR-01`. Use today's delivery date. Enter **Delivered Qty** `42`, **Accepted Qty** `40`, **Damaged quantity** `0`, and **Rejected quantity** `2`. Enter the reason for the rejections under **Discrepancy Notes** (`Two demo kits rejected on arrival`). Click **Create Draft Receiving Report**, add inspection notes, and click **Complete Inspection**. Attach the matching signed scan, click **Verify Signed Receipt**, then **Post Receiving Report to Stock**.
   - **Check:** 40 usable received, 60 still open on the PO, 2 rejected and unavailable. In **Receiving Discrepancies**, select the discrepancy for DEMO-DR-01, enter review notes and click **Start Review**. Choose resolution **Returned to Supplier** and quarantine disposition **Returned to Supplier Physically**. Enter the reason, attach signed supplier-return evidence covering both rejected kits, click **Resolve Discrepancy**, and verify the disposition is closed while the kits stay outside usable stock. If the posting shows a different open amount, review the receiving line and discrepancy before continuing.
6. **Glenn, then Leader and Efren — In-Kind Donations (`/donations`).** Open **New Donation** and type **Donor / Sponsor Name** `Demo Donor`. Add two lines for the same kit, each **Pledged Quantity** `2` at `25.00`. Pick **Unrestricted** on the first. On the second pick **Bounded Restriction**, check **Internal Use / Distribution**, and select **Cebu Operations Unit** in **Scoped Requesting Unit**. Enter **Valuation Basis** `Synthetic donor quote` on both lines and record the unit restriction (`Demo donor limits this line to Cebu Operations Unit internal use.`) under **Donor Condition Clause / Note**. Click **Save Draft Donation → Submit Donation**. Leader attaches the signed paper, checks that it matches, and clicks **Sign & Acknowledge**. Efren opens **Receive Deliveries**, selects the authorized donation, receives `2` on each line, and inspects, matches, and posts the RM. **Check:** The restricted lot is eligible for its internal use and excluded from **Sale** in Stock.
7. **Leader, then Efren — issue 3 more kits.** In **Reservations & Holds**, reserve `3` from the accepted PO lot against the same RF. In **Issue Handover**, Efren prepares, signs with Glenn, matches, and posts `3` using the same steps as Stage 1. **Check:** Total RF issued is **7**.
8. **Efren, then Leader and Glenn — free stock for the booth.** Receive the remaining PO `60` using supplier reference `DEMO-DR-02` with all `60` accepted. Leader releases the unused opening reservation through **Release Reserved Stock → Return Reserved Quantity → Run Action**. Glenn opens the RF, enters reason `Remaining kits no longer needed for this activity`, then clicks **Cancel Remainder**.

## 3. Sell 4 kits and release only 2

1. **Glenn — Buyers & Orders (`/sales-orders`).** Open **Buyers → New Buyer Form**. Choose **External**, enter **Display Name** `Demo Buyer`, then click **Save New Buyer**. In **Sales Orders**, click **New Sales Order**. Pick **Demo Buyer**, choose **Standard**, and add **Stage 1 Demo Kit Standard** with quantity `4`. The catalogue price is PHP 25.00. Click **Create Sales Order Draft → Submit Sales Order**, then confirm the issued reference starts with `CHASO-`.
2. **Efren, then Glenn — same SO.** Efren opens it and chooses **Approve → Commit Review Decision**. Glenn chooses **Automatic (Oldest & Expiring First) → Reserve & Split Shortage**, then **Full Acceptance** and **In Person → Record Buyer Acceptance**.
3. **Efren — Invoices & Payments (`/sales-finance`).** Pick the SO and click **Issue Sales Invoice** for **PHP 100.00**. Open **Releases & Report (`/customer-releases`)** and attempt to prepare a DR for `2`. **Check:** The invoice alone provides no paid coverage and leaves preparation unavailable.
4. **Glenn, then Efren — record two payments.** In **Payments & Receipts**, Glenn picks **YSP Cebu Cash Treasury**, enters **Amount Paid (PHP)** `25.00` and **Reference (optional)** `DEMO-CASH-01`, attaches the synthetic cash proof, clicks **Upload & Attach**, and clicks **Submit Payment Proof**. Efren selects it, chooses **YSP Cebu Cash Treasury**, enters verified amount `25.00`, and clicks **Verify & Issue Official Receipt**. Enter `25.00` as **Release Coverage** and click **Save Credit Allocation**. **Check:** Coverage is one kit. Repeat with `DEMO-CASH-02` and allocate the second payment to the same SO line.
5. **Efren — Releases & Report (`/customer-releases`).** Pick the SO, choose **Buyer Self**, enter recipient `Demo Buyer`, and select the eligible lot or location rows and enter quantities totaling **2** within the paid coverage shown. Confirm the actual quantity handed over and check **Recipient accepts partial handover** and click **Prepare Delivery Receipt**. Open the saved receipt. Capture the **On-Screen Signature** or attach the signed paper (`Upload & Attach`). Enter the handover and acknowledgment times, confirm that the signature matches, and click **Save Recipient Acknowledgment → Post Customer Release**.
   - **Check together:** **2 released, PHP 50.00 used, 2 still outstanding**.

## 4. Check out 100, sell 30, and return 70

1. **Glenn — Booth Setup (`/booths/setup`).** Click **+ New Booth Draft**. Enter **Booth Name** `Demo Fair Booth`. Pick **YSP Cebu Annual Fair 2026**, **Cebu Event Booth 1**, and **Glenn (Rehearsal)** as both custodian and cashier. Set float ceiling `0.00` for this run. Pick an opening time at or just before the demo, a closing time later the same day, and a remittance time after close. Click **+ Add Variant Price**, select **S1KITV2**, set `25.00` and `catalogue_price`, then **Create Booth Draft → Submit**.
2. **Leader, Efren, then Glenn — approve the booth and request 100.** Leader clicks **Approve Operational**. Efren clicks **Approve Financial**. Glenn clicks **New Booth RF**, chooses **Event Booth Custody Checkout**, picks **Demo Fair Booth**, and requests `100` kits for **Cebu Operations Unit**. Create and submit the RF. Efren approves it. Leader reserves `100` from eligible stockroom ranges.
3. **Efren, then Glenn — check out stock.** Open **Custody Checkouts**, select the approved booth RF and eligible ranges totaling `100`, then click **Prepare Signed Checkout**. Glenn signs using **On-Device Signature Pad**. Glenn clicks **Match Custodian Acknowledgment**. Efren clicks **Post Checkout to Booth Custody**. **Check:** Booth has **100**.
4. **Glenn — Booth Counter (`/booths/pos`).** Select **Demo Fair Booth → Live Sale Cart**. Add the kit and set quantity `30`. Choose **Cash in Booth Drawer**, enter **Payer Name** `Demo Walk-in Buyer`, record the synthetic tender `750.00`, and click **Confirm Payment & Issue Receipt (₱750.00)**. **Check:** Booth has **70**.
5. **Efren and Leader — Closeout & Refunds (`/booths/closeout-adj`).** Open **Closeout**, select **Demo Fair Booth**, and click **Record Independent Closing Count** with `70` usable. Select that count and **Leader (Rehearsal)** as the stockroom receiver. Select the available ranges across all three lots totaling `70` and prepare the return, have Leader sign, then click **Match Return Acknowledgment → Post Return**. Open **Booth Reports (`/stage4-reports`)** and confirm the reconciliation detail includes the posted 100-kit checkout line. Try **Close Booth Event** before verifying remittance. **Check:** Booth has **0**, stockroom is **30 lower** than before checkout, and closure reports missing remittance and independent review. Efren selects **Cash Deposit (Sales)**, enters **750.00**, deposit reference **DEMO-DEP-01**, and the actual **Verified At (Asia/Manila)** time. Upload the signed deposit proof and click **Verify Sales Remittance**. Use the closeout review action with an eligible officer who did not serve as this booth’s custodian or cashier. Record **0.00** in **Independent Actual Counted Cash (PHP)** after the verified deposit and complete the closure once each prerequisite shows ready.

## Role handoff checklist

- **Leader** hands the saved IPC to Efren for count and Finance authorization. Share the RF and reserved ranges with Efren, the issued PO with Receiving, and the booth approval with Efren for Finance approval.
- **Glenn** hands each submitted RF, RepF, SO and payment proof to the next approver by its business reference. Acknowledge checkout, tell Finance which receipt booklet is needed, and share the sold and returned quantities for closeout.
- **Efren** hands back posted receipts and issues with quantities and remaining balances. Share the two covered customer units before release, and share the booth deposit reference and closeout requirements with the independent reviewer.
- **Second Finance** reviews the recorded remittance or refund when an independent Finance decision is required. Send the completed decision back to the executing officer.

## Extra checks

| Check | Starting records and expected outcome |
| --- | --- |
| Opening read deduplication | Open the Chapter A workspace with DevTools Network active. Equivalent initial reads occur once. Select another IPC and check the detail loads without repeating unaffected lists. |
| Reconnect | Leave an unsaved justification in Glenn’s RF, disconnect until the WebSocket closes, then reconnect. Verify the text survives and a fresh eligible committed notice appears under **My Work → Live Updates**. |
| Donation | Repeat Stage 2’s Demo Donor receipt with one unrestricted and one bounded-use line. Verify each signed handoff and that the bounded-use lot is unavailable to Sales. |
| Duty and chapter boundaries | Open an existing Chapter A RF as RF Approver Only and confirm draft editing is denied while the RF remains readable. Check Inventory Only retains authorized alerts and lacks unreadable tabs. Chapter B Lead requesting a Chapter A record should get chapter not found. |
| Variance | On a separate eligible booth, create a variance from a differing independent closing count. Open the linked ADJ and try to approve it as its preparer. Verify rejection, then use an eligible independent approver. |
| Claim and refund | Start from a posted booth sale. Record a returned unit and synthetic evidence. Efren proposes the refund and attempts approval. Verify rejection, then have Second Finance approve independently and Efren record the separate disbursement. |
| Duplicate paper receipt | Prepare and approve **Manual OR Guard Booth** at a second approved booth location. Check out two kits to Glenn. In **Booth Counter → Paper Receipt Books**, Efren allocates `MAN` **1–2** to Glenn. Glenn records receipt **MAN-1** for one kit at PHP 25.00 with a signed slip. Make another submission with the same number and verify rejection. Check one sale at PHP 25.00 and one kit left in booth custody. |
